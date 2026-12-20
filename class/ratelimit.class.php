<?php
/* Copyright (C) 2026		Kevin Bataille		<kevin.bataille@cyanet.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

require_once __DIR__.'/settings.class.php';
require_once __DIR__.'/pepper.class.php';

use Luracast\Restler\RestException;

/**
 * Per user token bucket rate limiting for the bridge write endpoints.
 *
 * The bucket state lives in the database because several PHP processes
 * serve concurrent requests and no in process counter can see the others.
 * The bucket identity derives from the authenticated user id and the current
 * entity, never from a request parameter, so a forged key cannot buy a fresh
 * bucket. Only
 * the hash of that identity reaches the table, so a database leak
 * exposes no usable credential material. The static methods carry the
 * bucket math so they run under PHPUnit without a database. The instance
 * methods only persist what those rules decide. The class name carries
 * the module prefix because Dolibarr loads module code in the shared
 * global namespace, where a generic name could collide.
 */
class RestplusRateLimit
{
	/**
	 * @var DoliDB Database handler
	 */
	private $db;

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Hash a raw API key for storage.
	 *
	 * The HMAC pepper lives outside the database, so a database leak
	 * exposes no crackable hash of a usable credential.
	 *
	 * @param string $apiKey Bucket identity, the authenticated user reference
	 * @return string 64 lowercase hex characters
	 */
	public static function hashKey(string $apiKey): string
	{
		return hash_hmac('sha256', $apiKey, RestplusPepper::get());
	}

	/**
	 * The limit in effect, read from the module constant.
	 *
	 * @return int Allowed requests per minute, code default when unset or out of range
	 */
	public static function limitPerMinute(): int
	{
		return RestplusSettings::sanitizeRateLimitPerMinute(
			RestplusSettings::globalInt(RestplusSettings::RATE_LIMIT_PER_MINUTE, 0)
		);
	}

	/**
	 * Decide a request from the stored bucket row.
	 *
	 * Tokens accrue continuously at limit per minute, so a burst never
	 * waits for a window boundary. A missing row starts with a full
	 * bucket. The returned token count is the state to persist, already
	 * consumed when the request is allowed. A blocked request keeps its
	 * accrued tokens so the fractional refill survives the rejection.
	 *
	 * @param array{tokens: float, last_refill: int}|null $row   Stored bucket row, null when unseen
	 * @param int                                          $now   Current epoch
	 * @param int                                          $limit Allowed requests per minute
	 * @return array{allowed: bool, tokens: float, remaining: int, retry_after: int}
	 */
	public static function decide(?array $row, int $now, int $limit): array
	{
		// A hand-edited constant below 1 must not divide by zero, the bucket degrades to one request per minute.
		$limit = max(1, $limit);
		$capacity = (float) $limit;
		$tokens = $capacity;
		$lastRefill = $now;
		if ($row !== null) {
			$tokens = (float) $row['tokens'];
			$lastRefill = (int) $row['last_refill'];
		}

		// Clock skew between nodes must never mint free tokens.
		$elapsed = max(0, $now - $lastRefill);
		$tokens = min($capacity, $tokens + $elapsed * $limit / 60);

		if ($tokens >= 1.0) {
			$tokens -= 1.0;
			return array(
				'allowed' => true,
				'tokens' => $tokens,
				'remaining' => (int) floor($tokens),
				'retry_after' => 0,
			);
		}

		// Rounded up so a retry never arrives before one full token accrued.
		$retryAfter = max(1, (int) ceil((1.0 - $tokens) * 60 / $limit));
		return array(
			'allowed' => false,
			'tokens' => $tokens,
			'remaining' => 0,
			'retry_after' => $retryAfter,
		);
	}

	/**
	 * Check a key, consume one token when allowed, persist the bucket.
	 *
	 * The primary key makes the first claim atomic, so a concurrent
	 * insert loses and re-reads the winner row instead. Two concurrent
	 * updates can lose one consume, the bucket errs on the lenient side
	 * under a race, which rate limiting tolerates.
	 *
	 * @param string $apiKey Bucket identity, the authenticated user reference
	 * @return array{allowed: bool, tokens: float, remaining: int, retry_after: int, limit: int}
	 * @throws RestException 500 When a database query fails
	 */
	public function check(string $apiKey): array
	{
		global $conf;

		$entity = (int) $conf->entity;
		$keyHash = self::hashKey($apiKey);
		$now = dol_now();
		$limit = self::limitPerMinute();

		$row = $this->fetchRow($entity, $keyHash);
		if ($row === null) {
			$decision = self::decide(null, $now, $limit);
			if ($this->insertRow($entity, $keyHash, $decision['tokens'], $now) < 0) {
				// A concurrent request claimed the bucket first, re-read its row.
				$row = $this->fetchRow($entity, $keyHash);
				if ($row === null) {
					throw new RestException(500, 'Rate limit claim failed: '.$this->db->lasterror());
				}
			}
		}
		if ($row !== null) {
			$decision = self::decide($row, $now, $limit);
			if ($this->updateRow($entity, $keyHash, $decision['tokens'], $now) < 0) {
				throw new RestException(500, 'Rate limit update failed: '.$this->db->lasterror());
			}
		}

		$decision['limit'] = $limit;
		return $decision;
	}

	/**
	 * Read the stored bucket row for a key hash.
	 *
	 * @param int    $entity  Entity owning the bucket
	 * @param string $keyHash Hashed API key
	 * @return array{tokens: float, last_refill: int}|null The row, null when the key was never seen
	 * @throws RestException 500 When the query fails
	 */
	private function fetchRow(int $entity, string $keyHash): ?array
	{
		$sql = 'SELECT tokens, last_refill';
		$sql .= ' FROM '.$this->db->prefix().'restplus_ratelimit';
		$sql .= ' WHERE entity = '.((int) $entity);
		$sql .= " AND api_key_hash = '".$this->db->escape($keyHash)."'";

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(500, 'Rate limit lookup failed: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		if (!$obj) {
			return null;
		}

		return array('tokens' => (float) $obj->tokens, 'last_refill' => (int) $obj->last_refill);
	}

	/**
	 * Insert the first bucket row for a key hash.
	 *
	 * @param int    $entity  Entity owning the bucket
	 * @param string $keyHash Hashed API key
	 * @param float  $tokens  Token count after the first consume
	 * @param int    $now     Current epoch
	 * @return int 1 on success, negative when the primary key rejected the claim
	 */
	private function insertRow(int $entity, string $keyHash, float $tokens, int $now): int
	{
		$sql = 'INSERT INTO '.$this->db->prefix().'restplus_ratelimit';
		$sql .= ' (entity, api_key_hash, tokens, last_refill)';
		$sql .= ' VALUES ('.((int) $entity).", '".$this->db->escape($keyHash)."', ".((float) $tokens).', '.((int) $now).')';

		return $this->db->query($sql) ? 1 : -1;
	}

	/**
	 * Persist the bucket state after a decision.
	 *
	 * @param int    $entity  Entity owning the bucket
	 * @param string $keyHash Hashed API key
	 * @param float  $tokens  Token count after the decision
	 * @param int    $now     Current epoch
	 * @return int 1 on success, negative on failure
	 */
	private function updateRow(int $entity, string $keyHash, float $tokens, int $now): int
	{
		$sql = 'UPDATE '.$this->db->prefix().'restplus_ratelimit SET';
		$sql .= ' tokens = '.((float) $tokens).',';
		// Clock skew between nodes must never push the stored refill backwards and mint free tokens.
		$sql .= ' last_refill = GREATEST(last_refill, '.((int) $now).')';
		$sql .= ' WHERE entity = '.((int) $entity);
		$sql .= " AND api_key_hash = '".$this->db->escape($keyHash)."'";

		return $this->db->query($sql) ? 1 : -1;
	}
}
