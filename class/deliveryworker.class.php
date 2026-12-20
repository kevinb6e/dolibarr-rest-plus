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
require_once __DIR__.'/compat.class.php';

/**
 * Delivery worker for the Restplus module.
 *
 * The cron job runs processDeliveries outside any database transaction,
 * because provider IO must never happen inside one. Pure decision methods
 * stay free of Dolibarr dependencies so the unit suite runs without an
 * install. Status values mirror the enum of llx_restplus_delivery.
 * Timeout, retry schedule and max attempts are read from the module
 * constants at runtime, so admin changes apply without reactivation.
 */
class RestplusDeliveryWorker
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_SENDING = 'sending';
	public const STATUS_SENT = 'sent';
	public const STATUS_FAILED = 'failed';

	/**
	 * @var int Max deliveries sent in one cron run
	 */
	public const BATCH_SIZE = 100;

	/**
	 * @var int Connect timeout in seconds, a slow connect must not eat the response budget
	 */
	public const CONNECT_TIMEOUT = 5;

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
	 * Compute the X-Restplus-Signature header value.
	 *
	 * The timestamp signs the payload, so a captured request stops verifying
	 * once the receiver tolerance window passes. The scheme mirrors Stripe.
	 *
	 * @param string $secret Per-target secret
	 * @param int $timestamp Unix seconds of the attempt
	 * @param string $payload Raw request body, exactly as sent
	 * @return string Header value like 't=<timestamp>,v1=<64 hex>'
	 */
	public function computeSignatureHeader(string $secret, int $timestamp, string $payload): string
	{
		$signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
		return 't='.$timestamp.',v1='.$signature;
	}

	/**
	 * The retry schedule in effect, read from the module constant.
	 *
	 * @return array<int> Delays in seconds, code default when unset or corrupt
	 */
	public function retrySchedule(): array
	{
		return RestplusSettings::parseRetrySchedule(
			RestplusSettings::globalString(RestplusSettings::RETRY_SCHEDULE, RestplusSettings::DEFAULT_RETRY_SCHEDULE)
		);
	}

	/**
	 * Seconds to wait before the given attempt number.
	 *
	 * The schedule is fixed instead of exponential so the total retry window
	 * stays predictable for receivers planning their own outage windows.
	 *
	 * @param int $attempt Attempt number, 1 based
	 * @param array<int>|null $schedule Delays in seconds, resolved from the constant when null
	 * @return int Delay in seconds, 0 for the first attempt
	 */
	public function delayBeforeAttempt(int $attempt, ?array $schedule = null): int
	{
		return RestplusSettings::delayFromSchedule($schedule ?? $this->retrySchedule(), $attempt);
	}

	/**
	 * Max attempts in effect, derived from the retry schedule.
	 *
	 * @param array<int>|null $schedule Delays in seconds, resolved from the constant when null
	 * @return int One initial attempt plus one retry per scheduled delay
	 */
	public function maxAttempts(?array $schedule = null): int
	{
		return RestplusSettings::maxAttemptsForSchedule($schedule ?? $this->retrySchedule());
	}

	/**
	 * Status of a delivery after one attempt resolved.
	 *
	 * @param bool $success True when the receiver answered 2xx without transport error
	 * @param int $attempts Attempt count including the attempt that just ran
	 * @param int|null $maxAttempts Attempt limit, derived from the schedule when null
	 * @return string One of the STATUS_* constants
	 */
	public function nextStatusForAttempt(bool $success, int $attempts, ?int $maxAttempts = null): string
	{
		if ($success) {
			return self::STATUS_SENT;
		}
		if ($attempts >= ($maxAttempts ?? $this->maxAttempts())) {
			return self::STATUS_FAILED;
		}
		return self::STATUS_PENDING;
	}

	/**
	 * Seconds allowed per HTTP request, read from the module constant.
	 *
	 * @return int Timeout in seconds, code default when unset or out of range
	 */
	public function timeout(): int
	{
		return RestplusSettings::sanitizeTimeout(
			RestplusSettings::globalInt(RestplusSettings::TIMEOUT, 0)
		);
	}

	/**
	 * Tell whether an HTTP result counts as a delivered webhook.
	 *
	 * @param int $httpCode HTTP status code, 0 when the transport failed
	 * @param int $curlErrorNo Transport error number, 0 when none
	 * @return bool True for a 2xx answer without transport error
	 */
	public function isSuccessCode(int $httpCode, int $curlErrorNo): bool
	{
		return $curlErrorNo === 0 && $httpCode >= 200 && $httpCode < 300;
	}

	/**
	 * Deliver every pending delivery whose next attempt is due.
	 *
	 * Called by the module cron job. Returns 0 on success so the cron runner
	 * records a clean run, -1 when any database write failed.
	 *
	 * @return int 0 when the run completed, -1 on error
	 */
	public function processDeliveries(): int
	{
		if (!function_exists('getURLContent')) {
			// The library is not auto loaded, each consumer requires it like core does.
			require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		}

		$now = dol_now();
		$this->reclaimStaleClaims($now);
		$this->expireInactiveTargetDeliveries($now);

		$deliveries = $this->findDueDeliveries($now);
		if ($deliveries === null) {
			return -1;
		}

		$failures = 0;
		foreach ($deliveries as $delivery) {
			if (!$this->claimDelivery((int) $delivery->rowid, $now)) {
				// Another worker claimed the row first, or the claim query
				// failed and set $this->error, counted at the return below.
				continue;
			}
			if (!$this->deliverOne($delivery, $now)) {
				$failures++;
			}
		}

		return ($failures > 0 || $this->error !== '') ? -1 : 0;
	}

	/**
	 * Hand back the rows a dead worker left in sending status.
	 *
	 * A claim older than the longest possible request plus a margin means
	 * the worker died mid-delivery. At-least-once delivery tolerates the
	 * rare duplicate when the margin was too tight.
	 *
	 * @param int $now Epoch of the run
	 * @return void
	 */
	private function reclaimStaleClaims(int $now): void
	{
		$staleBefore = $now - (self::CONNECT_TIMEOUT + $this->timeout() + 60);

		$sql = 'UPDATE '.$this->db->prefix().'restplus_delivery';
		$sql .= " SET status = '".$this->db->escape(self::STATUS_PENDING)."'";
		$sql .= " WHERE status = '".$this->db->escape(self::STATUS_SENDING)."'";
		$sql .= " AND last_attempt_at < '".$this->db->idate($staleBefore)."'";

		if (!$this->db->query($sql)) {
			$this->error = 'Failed to reclaim stale deliveries: '.$this->db->lasterror();
		}
	}

	/**
	 * Fail the pending deliveries whose target was deactivated.
	 *
	 * The due query skips inactive targets, so without this sweep their
	 * rows would stay pending forever and hide the loss from the admin.
	 * A failed row can be replayed once the target is active again.
	 *
	 * @param int $now Epoch of the run
	 * @return void
	 */
	private function expireInactiveTargetDeliveries(int $now): void
	{
		global $conf;

		$sql = 'UPDATE '.$this->db->prefix().'restplus_delivery d';
		$sql .= ' INNER JOIN '.$this->db->prefix().'restplus_target t ON t.rowid = d.fk_target';
		$sql .= " SET d.status = '".$this->db->escape(self::STATUS_FAILED)."'";
		$sql .= ", d.last_error = 'Target deactivated'";
		$sql .= ", d.last_attempt_at = '".$this->db->idate($now)."'";
		$sql .= " WHERE d.status = '".$this->db->escape(self::STATUS_PENDING)."'";
		$sql .= ' AND t.active = 0 AND t.entity = '.((int) $conf->entity);

		if (!$this->db->query($sql)) {
			$this->error = 'Failed to expire deliveries of inactive targets: '.$this->db->lasterror();
		}
	}

	/**
	 * Claim one pending row for this worker.
	 *
	 * The status compare-and-swap is the lock between concurrent cron runs.
	 * Only the worker that moved the row to sending may deliver it.
	 *
	 * @param int $rowid Delivery row id
	 * @param int $now Epoch of the claim, recorded for the stale reclaim
	 * @return bool True when the row is claimed, false when lost or on error
	 */
	private function claimDelivery(int $rowid, int $now): bool
	{
		$sql = 'UPDATE '.$this->db->prefix().'restplus_delivery';
		$sql .= " SET status = '".$this->db->escape(self::STATUS_SENDING)."'";
		$sql .= ", last_attempt_at = '".$this->db->idate($now)."'";
		$sql .= ' WHERE rowid = '.((int) $rowid);
		$sql .= " AND status = '".$this->db->escape(self::STATUS_PENDING)."'";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = 'Failed to claim delivery '.((int) $rowid).': '.$this->db->lasterror();
			return false;
		}
		return $this->db->affected_rows($resql) === 1;
	}

	/**
	 * Read pending deliveries due for an attempt, with their event and target.
	 *
	 * @param int $now Epoch of the run
	 * @return array<object>|null List of rows, null on database error
	 */
	private function findDueDeliveries(int $now): ?array
	{
		global $conf;

		$sql = $this->deliverySelectSql();
		$sql .= " WHERE d.status = '".$this->db->escape(self::STATUS_PENDING)."'";
		$sql .= " AND (d.next_attempt_at IS NULL OR d.next_attempt_at <= '".$this->db->idate($now)."')";
		$sql .= ' AND t.active = 1 AND t.entity = '.((int) $conf->entity);
		$sql .= ' ORDER BY d.rowid ASC';
		// A backlog must not monopolize the cron run, the next run picks the rest up.
		$sql .= ' LIMIT '.self::BATCH_SIZE;

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = 'Failed to read pending deliveries: '.$this->db->lasterror();
			return null;
		}

		$deliveries = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$deliveries[] = $obj;
		}
		return $deliveries;
	}

	/**
	 * Send one delivery row right now and return its outcome.
	 *
	 * The admin test ping uses this so the result shows inline, while the
	 * attempt is recorded exactly like a cron delivery. The row is sent
	 * whatever its status, because the admin explicitly asked for it.
	 *
	 * @param int $deliveryRowid Delivery row id
	 * @return array{status: string, attempts: int, http_code: int|null, error: string|null} Outcome read back from the row
	 * @throws RuntimeException When the delivery row does not exist
	 */
	public function sendNow(int $deliveryRowid): array
	{
		if (!function_exists('getURLContent')) {
			// The library is not auto loaded, each consumer requires it like core does.
			require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		}

		$delivery = $this->fetchDeliveryRow($deliveryRowid);
		if ($delivery === null) {
			throw new RuntimeException('Delivery row not found: '.$deliveryRowid);
		}

		$this->deliverOne($delivery, dol_now());

		return $this->readOutcome($deliveryRowid);
	}

	/**
	 * The shared SELECT of a delivery row with its event and target.
	 *
	 * @return string SQL up to the WHERE keyword
	 */
	private function deliverySelectSql(): string
	{
		$sql = 'SELECT d.rowid, d.fk_event, d.fk_target, d.attempts, e.payload, t.url, t.secret';
		$sql .= ' FROM '.$this->db->prefix().'restplus_delivery d';
		$sql .= ' INNER JOIN '.$this->db->prefix().'restplus_event e ON e.event_id = d.fk_event';
		$sql .= ' INNER JOIN '.$this->db->prefix().'restplus_target t ON t.rowid = d.fk_target';
		return $sql;
	}

	/**
	 * Fetch one delivery row scoped to the current entity.
	 *
	 * No status or active filter applies here, an explicit admin send must
	 * not be silently dropped because the target is paused.
	 *
	 * @param int $rowid Delivery row id
	 * @return object|null The row, null when not found in this entity
	 * @throws RuntimeException When the read fails, a database error must not read as a missing row
	 */
	private function fetchDeliveryRow(int $rowid): ?object
	{
		global $conf;

		$sql = $this->deliverySelectSql();
		$sql .= ' WHERE d.rowid = '.((int) $rowid);
		$sql .= ' AND e.entity = '.((int) $conf->entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to read delivery: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		return $obj ?: null;
	}

	/**
	 * Read back the recorded outcome of a delivery row.
	 *
	 * @param int $rowid Delivery row id
	 * @return array{status: string, attempts: int, http_code: int|null, error: string|null} Outcome fields
	 */
	private function readOutcome(int $rowid): array
	{
		$sql = 'SELECT status, attempts, last_http_code, last_error';
		$sql .= ' FROM '.$this->db->prefix().'restplus_delivery';
		$sql .= ' WHERE rowid = '.((int) $rowid);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to read delivery outcome: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			throw new RuntimeException('Delivery row not found: '.$rowid);
		}

		return array(
			'status' => (string) $obj->status,
			'attempts' => (int) $obj->attempts,
			'http_code' => $obj->last_http_code !== null ? (int) $obj->last_http_code : null,
			'error' => $obj->last_error !== null ? (string) $obj->last_error : null,
		);
	}

	/**
	 * Send one delivery and record the attempt outcome on its row.
	 *
	 * @param object $delivery Row from findDueDeliveries
	 * @param int $now Epoch of the run, shared by the whole batch
	 * @return bool True when the outcome was recorded, false on database error
	 */
	private function deliverOne(object $delivery, int $now): bool
	{
		// The signature timestamp is per attempt, a batch timestamp can be
		// hours old on a slow run and every receiver would reject it.
		$timestamp = dol_now();
		$payload = (string) $delivery->payload;
		$signature = $this->computeSignatureHeader((string) $delivery->secret, $timestamp, $payload);

		$headers = array(
			'Content-Type: application/json',
			'X-Restplus-Signature: '.$signature,
			// Receivers deduplicate on this id, stable across every retry.
			'X-Restplus-Event-Id: '.(string) $delivery->fk_event,
		);

		// Local receivers are refused unless the admin opts in, same flag as core webhooks.
		global $dolibarr_allow_localurl_for_webhooks;
		$localurl = empty($dolibarr_allow_localurl_for_webhooks) ? 0 : 2;

		$args = array(
			(string) $delivery->url,
			'POSTALREADYFORMATED',
			$payload,
			// A redirect answers the wrong endpoint, the 3xx stays a retryable failure.
			0,
			$headers,
			array('http', 'https'),
			$localurl,
			-1,
		);
		if (RestplusCompat::getUrlContentSupportsTimeouts()) {
			// Connect stays short, the configured timeout bounds the response only.
			$args[] = self::CONNECT_TIMEOUT;
			$args[] = $this->timeout();
		}
		// Dolibarr 20 and 21 have no per-call timeout arguments, the core
		// globals apply there and the extra arguments would be ignored.
		$response = getURLContent(...$args);

		$httpCode = isset($response['http_code']) ? (int) $response['http_code'] : 0;
		$curlErrorNo = isset($response['curl_error_no']) ? (int) $response['curl_error_no'] : 0;
		$success = $this->isSuccessCode($httpCode, $curlErrorNo);

		$attempts = ((int) $delivery->attempts) + 1;
		$status = $this->nextStatusForAttempt($success, $attempts);

		$nextAttemptAt = null;
		if ($status === self::STATUS_PENDING) {
			$nextAttemptAt = $now + $this->delayBeforeAttempt($attempts + 1);
		}

		return $this->recordAttempt($delivery, $status, $attempts, $httpCode, $success, $response, $now, $nextAttemptAt);
	}

	/**
	 * Persist the outcome of one attempt on the delivery row.
	 *
	 * @param object $delivery Row from findDueDeliveries
	 * @param string $status New status
	 * @param int $attempts New attempt count
	 * @param int $httpCode HTTP status code of the attempt
	 * @param bool $success True when the attempt succeeded
	 * @param array<string,mixed> $response Raw getURLContent result
	 * @param int $now Epoch of the attempt
	 * @param int|null $nextAttemptAt Epoch of the next attempt, null when none
	 * @return bool True when the outcome was recorded, false on database error
	 */
	private function recordAttempt(object $delivery, string $status, int $attempts, int $httpCode, bool $success, array $response, int $now, ?int $nextAttemptAt): bool
	{
		$lastError = null;
		if (!$success) {
			// The admin reads this column to diagnose a failed delivery without SQL.
			if ($curlErrorNo = (int) ($response['curl_error_no'] ?? 0)) {
				$lastError = 'curl '.$curlErrorNo.': '.((string) ($response['curl_error_msg'] ?? ''));
			} else {
				$lastError = 'HTTP '.$httpCode;
			}
			$lastError = dol_trunc($lastError, 255);
		}

		$sql = 'UPDATE '.$this->db->prefix().'restplus_delivery SET';
		$sql .= " status = '".$this->db->escape($status)."'";
		$sql .= ', attempts = '.((int) $attempts);
		$sql .= ', last_http_code = '.($httpCode > 0 ? $httpCode : 'NULL');
		$sql .= ', last_error = '.($lastError === null ? 'NULL' : "'".$this->db->escape($lastError)."'");
		$sql .= ", last_attempt_at = '".$this->db->idate($now)."'";
		$sql .= ', next_attempt_at = '.($nextAttemptAt === null ? 'NULL' : "'".$this->db->idate($nextAttemptAt)."'");
		$sql .= ' WHERE rowid = '.((int) $delivery->rowid);

		if (!$this->db->query($sql)) {
			// A lost update would retry a delivered webhook, so fail loud in the cron log.
			$this->error = 'Failed to update delivery '.((int) $delivery->rowid).': '.$this->db->lasterror();
			dol_syslog('RestplusDeliveryWorker::recordAttempt '.$this->error, LOG_ERR);
			return false;
		}
		return true;
	}
}
