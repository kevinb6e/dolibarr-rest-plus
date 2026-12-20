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
 * Idempotency key decisions and storage for the bridge POST endpoints.
 *
 * The database decides through a unique index on (entity, user_id, endpoint,
 * key_hash), because an in process check cannot see the other PHP processes
 * that serve concurrent requests. The static methods carry the hashing, TTL,
 * and decision rules so they run under PHPUnit without a database. The
 * instance methods only persist what those rules decide. The class name
 * carries the module prefix because Dolibarr loads module code in the shared
 * global namespace, where a generic name could collide.
 */
class RestplusIdempotency
{
	/** @var int Seconds a key stays valid before it is treated as new */
	public const TTL_SECONDS = 86400;

	/**
	 * @var int Seconds a claimed key without response stays blocking.
	 * A dead process leaves no release call, so a longer wait would turn
	 * one SIGKILL into a day of 409 answers for every retry.
	 */
	public const CLAIM_TTL_SECONDS = 300;

	public const STATUS_NEW = 'new';
	public const STATUS_REPLAY = 'replay';
	public const STATUS_CONCURRENT = 'concurrent';
	public const STATUS_MISMATCH = 'mismatch';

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
	 * Hash a raw idempotency key for storage.
	 *
	 * Only the hash reaches the table, so a database leak exposes no raw
	 * client keys and no usable credential material. The HMAC pepper lives
	 * outside the database, so the leaked hash is not crackable either.
	 *
	 * @param string $key Raw Idempotency-Key header value
	 * @return string 64 lowercase hex characters
	 */
	public static function hashKey(string $key): string
	{
		return hash_hmac('sha256', $key, RestplusPepper::get());
	}

	/**
	 * Hash the request payload for comparison between retries.
	 *
	 * The hash covers the decoded payload rather than the raw body, so a
	 * retry that reencodes the same data still matches the stored hash.
	 * Array keys are sorted recursively first, because two clients can
	 * send the same payload with a different key order.
	 *
	 * @param mixed $requestData Decoded request payload
	 * @return string 64 lowercase hex characters
	 * @throws RestException 400 When the payload cannot be encoded as JSON
	 */
	public static function hashRequest(mixed $requestData): string
	{
		$json = json_encode(self::ksortRecursive($requestData));
		if ($json === false) {
			// Hashing the empty string would alias every unencodable payload together.
			throw new RestException(400, 'Request payload cannot be encoded as JSON');
		}

		return hash('sha256', $json);
	}

	/**
	 * Sort array keys recursively so the JSON encoding is canonical.
	 *
	 * @param mixed $data Decoded payload part
	 * @return mixed The same data with sorted array keys
	 */
	private static function ksortRecursive(mixed $data): mixed
	{
		if (!is_array($data)) {
			return $data;
		}
		foreach ($data as $key => $value) {
			$data[$key] = self::ksortRecursive($value);
		}
		ksort($data);

		return $data;
	}

	/**
	 * The TTL in effect, read from the module constant.
	 *
	 * @return int Seconds a key stays valid, code default when unset or out of range
	 */
	public static function ttlSeconds(): int
	{
		return RestplusSettings::sanitizeIdempotencyTtl(
			RestplusSettings::globalInt(RestplusSettings::IDEMPOTENCY_TTL, 0)
		);
	}

	/**
	 * Tell whether a stored row is older than the TTL.
	 *
	 * @param int $dateCreation Row creation epoch
	 * @param int $now          Current epoch
	 * @param int|null $ttl     TTL in seconds, resolved from the constant when null
	 * @return bool True when the row must be treated as new
	 */
	public static function isExpired(int $dateCreation, int $now, ?int $ttl = null): bool
	{
		return ($now - $dateCreation) >= ($ttl ?? self::ttlSeconds());
	}

	/**
	 * Decide the fate of a request from its stored row.
	 *
	 * Expiry is evaluated first so a stale row never blocks or replays.
	 * A placeholder older than the claim TTL is reaped next, because the
	 * process that owned it can no longer store a response.
	 * A hash mismatch is evaluated before the response check, because a
	 * different payload is a client bug and not a retry of a running request.
	 *
	 * @param array<string,mixed>|null $row          Stored row with epoch date_creation, null when unseen
	 * @param string                   $requestHash Hash of the incoming payload
	 * @param int                      $now         Current epoch
	 * @param int|null                 $ttl         TTL in seconds, resolved from the constant when null
	 * @return string One of the STATUS_* constants
	 */
	public static function decide(?array $row, string $requestHash, int $now, ?int $ttl = null): string
	{
		if ($row === null || self::isExpired((int) $row['date_creation'], $now, $ttl)) {
			return self::STATUS_NEW;
		}
		if ($row['response_code'] === null && ($now - (int) $row['date_creation']) >= self::CLAIM_TTL_SECONDS) {
			// A placeholder this old belongs to a process that died without releasing.
			return self::STATUS_NEW;
		}
		if (!hash_equals((string) $row['request_hash'], $requestHash)) {
			return self::STATUS_MISMATCH;
		}
		if ($row['response_code'] === null) {
			return self::STATUS_CONCURRENT;
		}
		return self::STATUS_REPLAY;
	}

	/**
	 * Check a key and claim it when the decision is new.
	 *
	 * A new key is claimed at once with a placeholder row that carries no
	 * response yet. The unique index makes the claim atomic, so two
	 * concurrent requests cannot both proceed. A lost race re-reads the
	 * winner row, without sniffing driver specific error codes.
	 *
	 * @param string $key         Raw Idempotency-Key header value
	 * @param string $endpoint    Route identifier like 'v1/invoices'
	 * @param int    $userId      API user id
	 * @param string $requestHash Hash of the request payload
	 * @return array{status: string, response_code: int|null, response_body: string|null}
	 * @throws RestException 500 When a database query fails
	 */
	public function check(string $key, string $endpoint, int $userId, string $requestHash): array
	{
		global $conf;

		$entity = (int) $conf->entity;
		$keyHash = self::hashKey($key);
		$now = dol_now();

		// A lost race can re-read nothing while the winner row is still
		// invisible, so the claim retries once before giving up.
		for ($attempt = 0; $attempt < 2; $attempt++) {
			$row = $this->fetchRow($entity, $userId, $endpoint, $keyHash);
			$status = self::decide($row, $requestHash, $now);
			if ($status !== self::STATUS_NEW) {
				return $this->result($status, $row);
			}

			// An expired row must leave before the claim, or the unique index blocks it.
			if ($row !== null) {
				$this->deleteRow((int) $row['rowid']);
			}
			if ($this->insertPlaceholder($entity, $userId, $endpoint, $keyHash, $requestHash, $now) > 0) {
				return $this->result(self::STATUS_NEW, null);
			}
			// The unique index rejected the claim, so a concurrent request won the race. Loop re-reads its row.
		}

		throw new RestException(500, 'Idempotency claim failed: '.$this->db->lasterror());
	}

	/**
	 * Store the response on a claimed key.
	 *
	 * The update only touches rows still waiting for a response and
	 * carrying the same request hash, so a late store can never overwrite
	 * an answer another request already saved.
	 *
	 * @param string $key          Raw Idempotency-Key header value
	 * @param string $endpoint     Route identifier like 'v1/invoices'
	 * @param int    $userId       API user id
	 * @param string $requestHash  Hash of the request payload
	 * @param int    $responseCode HTTP status of the produced response
	 * @param string $responseBody Serialized response body
	 * @return int 1 when the response was stored, negative otherwise
	 */
	public function store(string $key, string $endpoint, int $userId, string $requestHash, int $responseCode, string $responseBody): int
	{
		global $conf;

		$sql = 'UPDATE '.$this->db->prefix().'restplus_idempotencykey SET';
		$sql .= ' response_code = '.((int) $responseCode).',';
		$sql .= " response_body = '".$this->db->escape($responseBody)."'";
		$sql .= ' WHERE entity = '.((int) $conf->entity);
		$sql .= ' AND user_id = '.((int) $userId);
		$sql .= " AND endpoint = '".$this->db->escape($endpoint)."'";
		$sql .= " AND key_hash = '".$this->db->escape(self::hashKey($key))."'";
		// Compare-and-swap on the request hash, so a store never lands on a claim another payload owns.
		$sql .= " AND request_hash = '".$this->db->escape($requestHash)."'";
		$sql .= ' AND response_code IS NULL';

		$resql = $this->db->query($sql);
		if (!$resql) {
			return -1;
		}

		return $this->db->affected_rows($resql) > 0 ? 1 : -1;
	}

	/**
	 * Release a claimed key after a failed processing.
	 *
	 * Only rows without a response and carrying the same request hash are
	 * deleted, so a release never erases a stored answer or the claim of
	 * a request carrying another payload. Without this release, one
	 * failed request would answer 409 to every retry until the TTL expires.
	 *
	 * @param string $key         Raw Idempotency-Key header value
	 * @param string $endpoint    Route identifier like 'v1/invoices'
	 * @param int    $userId      API user id
	 * @param string $requestHash Hash of the request payload
	 * @return bool True when the delete ran
	 */
	public function release(string $key, string $endpoint, int $userId, string $requestHash): bool
	{
		global $conf;

		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_idempotencykey';
		$sql .= ' WHERE entity = '.((int) $conf->entity);
		$sql .= ' AND user_id = '.((int) $userId);
		$sql .= " AND endpoint = '".$this->db->escape($endpoint)."'";
		$sql .= " AND key_hash = '".$this->db->escape(self::hashKey($key))."'";
		$sql .= " AND request_hash = '".$this->db->escape($requestHash)."'";
		$sql .= ' AND response_code IS NULL';

		return (bool) $this->db->query($sql);
	}

	/**
	 * Read the stored row for a key, with date_creation converted to epoch.
	 *
	 * @param int    $entity   Entity id
	 * @param int    $userId   API user id
	 * @param string $endpoint Route identifier
	 * @param string $keyHash  Hashed key
	 * @return array<string,mixed>|null The row, null when the key was never seen
	 * @throws RestException 500 When the query fails
	 */
	private function fetchRow(int $entity, int $userId, string $endpoint, string $keyHash): ?array
	{
		$sql = 'SELECT rowid, request_hash, response_code, response_body, date_creation';
		$sql .= ' FROM '.$this->db->prefix().'restplus_idempotencykey';
		$sql .= ' WHERE entity = '.((int) $entity);
		$sql .= ' AND user_id = '.((int) $userId);
		$sql .= " AND endpoint = '".$this->db->escape($endpoint)."'";
		$sql .= " AND key_hash = '".$this->db->escape($keyHash)."'";

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(500, 'Idempotency lookup failed: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		if (!$obj) {
			return null;
		}

		$row = get_object_vars($obj);
		// The decision rules compare epochs, so the datetime column is converted on read.
		$row['date_creation'] = $this->db->jdate($obj->date_creation);

		return $row;
	}

	/**
	 * Insert the placeholder row that claims a key.
	 *
	 * @param int    $entity      Entity id
	 * @param int    $userId      API user id
	 * @param string $endpoint    Route identifier
	 * @param string $keyHash     Hashed key
	 * @param string $requestHash Hash of the request payload
	 * @param int    $now         Current epoch
	 * @return int 1 on success, negative when the unique index rejected the claim
	 */
	private function insertPlaceholder(int $entity, int $userId, string $endpoint, string $keyHash, string $requestHash, int $now): int
	{
		$sql = 'INSERT INTO '.$this->db->prefix().'restplus_idempotencykey';
		$sql .= ' (entity, user_id, endpoint, key_hash, request_hash, response_code, response_body, date_creation)';
		$sql .= ' VALUES ('.((int) $entity).', '.((int) $userId).',';
		$sql .= " '".$this->db->escape($endpoint)."',";
		$sql .= " '".$this->db->escape($keyHash)."',";
		$sql .= " '".$this->db->escape($requestHash)."',";
		$sql .= ' NULL, NULL,';
		$sql .= " '".$this->db->idate($now)."')";

		return $this->db->query($sql) ? 1 : -1;
	}

	/**
	 * Delete one row by rowid.
	 *
	 * @param int $rowid Row identifier
	 * @return void
	 * @throws RestException 500 When the delete fails, because the row would block the claim on the unique index
	 */
	private function deleteRow(int $rowid): void
	{
		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_idempotencykey';
		$sql .= ' WHERE rowid = '.((int) $rowid);

		if (!$this->db->query($sql)) {
			throw new RestException(500, 'Idempotency cleanup failed: '.$this->db->lasterror());
		}
	}

	/**
	 * Shape a decision into the array the API layer consumes.
	 *
	 * @param string                 $status One of the STATUS_* constants
	 * @param array<string,mixed>|null $row  Stored row, null when there is nothing to replay
	 * @return array{status: string, response_code: int|null, response_body: string|null}
	 */
	private function result(string $status, ?array $row): array
	{
		$replay = ($status === self::STATUS_REPLAY && $row !== null);

		return array(
			'status' => $status,
			'response_code' => $replay ? (int) $row['response_code'] : null,
			'response_body' => $replay ? (string) $row['response_body'] : null,
		);
	}
}
