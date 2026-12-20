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

require_once __DIR__.'/idempotency.class.php';

/**
 * Purge cron for the Restplus module.
 *
 * Removes the rows that age out of the module tables, so a long running
 * install stays bounded. Runs outside any transaction, each delete is
 * independent and a failure is reported through the cron return code
 * like the delivery worker does.
 */
class RestplusPurge
{
	/**
	 * @var int Seconds an event stays in the queue table, 30 days
	 */
	public const EVENT_TTL_SECONDS = 2592000;

	/**
	 * @var int Seconds a rate limit bucket stays after its last refill, 30 days
	 */
	public const RATELIMIT_TTL_SECONDS = 2592000;

	/**
	 * @var DoliDB|null Database handler, null in the unit suite
	 */
	protected $db;

	/**
	 * @var string Last error message, read by the cron runner
	 */
	public $error = '';

	/**
	 * Constructor.
	 *
	 * @param DoliDB|null $db Database handler, null when only pure methods are used
	 */
	public function __construct($db = null)
	{
		$this->db = $db;
	}

	/**
	 * Delete every aged out row.
	 *
	 * @return int 0 when the run completed, -1 on error
	 */
	public function run(): int
	{
		$now = dol_now();
		$failures = 0;

		if (!$this->purgeEvents($now)) {
			$failures++;
		}
		if (!$this->purgeIdempotencyKeys($now)) {
			$failures++;
		}
		if (!$this->purgeRatelimitBuckets($now)) {
			$failures++;
		}

		return $failures > 0 ? -1 : 0;
	}

	/**
	 * Delete the events older than the event TTL.
	 *
	 * Delivery rows are kept on purpose, they are the admin log and read
	 * left joined once their event is gone.
	 *
	 * @param int $now Epoch of the run
	 * @return bool True when the delete ran
	 */
	private function purgeEvents(int $now): bool
	{
		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_event';
		$sql .= " WHERE date_creation < '".$this->db->idate($now - self::EVENT_TTL_SECONDS)."'";

		return $this->execute($sql, 'Failed to purge old events: ');
	}

	/**
	 * Delete the idempotency keys past the TTL the API enforces.
	 *
	 * @param int $now Epoch of the run
	 * @return bool True when the delete ran
	 */
	private function purgeIdempotencyKeys(int $now): bool
	{
		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_idempotencykey';
		$sql .= " WHERE date_creation < '".$this->db->idate($now - RestplusIdempotency::ttlSeconds())."'";

		return $this->execute($sql, 'Failed to purge expired idempotency keys: ');
	}

	/**
	 * Delete the rate limit buckets idle since the bucket TTL.
	 *
	 * @param int $now Epoch of the run
	 * @return bool True when the delete ran
	 */
	private function purgeRatelimitBuckets(int $now): bool
	{
		// A bucket untouched for 30 days belongs to a key that is gone.
		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_ratelimit';
		$sql .= ' WHERE last_refill < '.((int) ($now - self::RATELIMIT_TTL_SECONDS));

		return $this->execute($sql, 'Failed to purge old rate limit buckets: ');
	}

	/**
	 * Run one delete and record the error on failure.
	 *
	 * @param string $sql DELETE statement
	 * @param string $errorPrefix Message prefix before the database error
	 * @return bool True when the query ran
	 */
	private function execute(string $sql, string $errorPrefix): bool
	{
		if (!$this->db->query($sql)) {
			$this->error = $errorPrefix.$this->db->lasterror();
			return false;
		}
		return true;
	}
}
