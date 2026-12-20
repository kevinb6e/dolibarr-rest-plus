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

/**
 * Settings helper for the Restplus module.
 *
 * Delivery behavior is tunable from the setup page without code changes.
 * Each setting lives in a Dolibarr constant, read at runtime so a change
 * takes effect without module reactivation. Every read falls back to a
 * code default, so a missing or hand-edited constant never stops
 * deliveries. Pure methods stay free of Dolibarr dependencies so the
 * unit suite runs without an install.
 */
class RestplusSettings
{
	public const CRON_FREQUENCY = 'RESTPLUS_CRON_FREQUENCY';
	public const RETRY_SCHEDULE = 'RESTPLUS_RETRY_SCHEDULE';
	public const TIMEOUT = 'RESTPLUS_TIMEOUT';
	public const IDEMPOTENCY_TTL = 'RESTPLUS_IDEMPOTENCY_TTL';
	public const SIGNATURE_TOLERANCE = 'RESTPLUS_SIGNATURE_TOLERANCE';
	public const RATE_LIMIT_PER_MINUTE = 'RESTPLUS_RATELIMIT_PER_MINUTE';

	public const DEFAULT_CRON_FREQUENCY = 5;
	public const DEFAULT_RETRY_SCHEDULE = '300,1800,7200,28800,86400';
	public const DEFAULT_TIMEOUT = 10;
	public const DEFAULT_IDEMPOTENCY_TTL = 86400;
	public const DEFAULT_SIGNATURE_TOLERANCE = 300;
	public const DEFAULT_RATE_LIMIT_PER_MINUTE = 100;

	/** @var int Maximum delay of one retry schedule step, 30 days in seconds */
	public const MAX_RETRY_DELAY = 2592000;

	/**
	 * @var DoliDB|null Database handler, null in the unit suite
	 */
	protected $db;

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
	 * The code default retry schedule, in seconds before each retry.
	 *
	 * @return array<int> Delays like [300, 1800, 7200, 28800, 86400]
	 */
	public static function defaultRetrySchedule(): array
	{
		// Spec schedule: +5min, +30min, +2h, +8h, +24h over roughly 24 hours.
		return array(300, 1800, 7200, 28800, 86400);
	}

	/**
	 * Parse a stored schedule string into delays.
	 *
	 * Invalid parts are skipped. An empty result falls back to the code
	 * default, because a corrupt constant must not stop deliveries.
	 *
	 * @param string $raw Stored constant value like '300,1800'
	 * @return array<int> Positive delays in seconds
	 */
	public static function parseRetrySchedule(string $raw): array
	{
		$schedule = self::collectSchedule($raw);
		if (empty($schedule)) {
			return self::defaultRetrySchedule();
		}
		return $schedule;
	}

	/**
	 * Normalize admin input into a storable schedule string.
	 *
	 * Admin input gets feedback instead of a silent fallback, so an
	 * unparseable value is rejected rather than replaced by the default.
	 *
	 * @param string $raw Posted field value
	 * @return string|null Normalized comma separated delays, null when invalid
	 */
	public static function sanitizeRetryScheduleInput(string $raw): ?string
	{
		$schedule = self::collectSchedule($raw);
		if (empty($schedule)) {
			return null;
		}
		return implode(',', $schedule);
	}

	/**
	 * Collect the positive integer parts of a schedule string.
	 *
	 * @param string $raw Raw comma separated value
	 * @return array<int> Positive delays in seconds, clamped to MAX_RETRY_DELAY, possibly empty
	 */
	private static function collectSchedule(string $raw): array
	{
		$schedule = array();
		foreach (explode(',', $raw) as $part) {
			$part = trim($part);
			if ($part === '' || !ctype_digit($part)) {
				continue;
			}
			$seconds = (int) $part;
			if ($seconds <= 0) {
				continue;
			}
			// An unbounded delay would park a delivery for years.
			$schedule[] = min($seconds, self::MAX_RETRY_DELAY);
		}
		return $schedule;
	}

	/**
	 * Seconds to wait before the given attempt number.
	 *
	 * @param array<int> $schedule Delays in seconds, one per retry
	 * @param int $attempt Attempt number, 1 based
	 * @return int Delay in seconds, 0 for the first attempt
	 */
	public static function delayFromSchedule(array $schedule, int $attempt): int
	{
		if ($attempt <= 1 || empty($schedule)) {
			return 0;
		}
		// The last delay repeats, so a long outage keeps retrying at the same pace.
		$index = min($attempt - 2, count($schedule) - 1);
		return (int) $schedule[$index];
	}

	/**
	 * Max attempts implied by a schedule.
	 *
	 * @param array<int> $schedule Delays in seconds, one per retry
	 * @return int One initial attempt plus one retry per scheduled delay
	 */
	public static function maxAttemptsForSchedule(array $schedule): int
	{
		return 1 + count($schedule);
	}

	/**
	 * Clamp an integer setting into its accepted range.
	 *
	 * A value below the minimum falls back to the code default, because
	 * an unset constant reads as 0 and must not disable the behavior.
	 *
	 * @param int $value Candidate value
	 * @param int $default Code default
	 * @param int $min Minimum accepted value
	 * @param int|null $max Maximum accepted value, null when unbounded
	 * @return int Sanitized value
	 */
	public static function sanitizeInt(int $value, int $default, int $min, ?int $max = null): int
	{
		if ($value < $min) {
			return $default;
		}
		if ($max !== null && $value > $max) {
			return $max;
		}
		return $value;
	}

	/**
	 * Sanitize the cron frequency in minutes.
	 *
	 * @param int $value Candidate value
	 * @return int Minutes, between 1 and 1440
	 */
	public static function sanitizeCronFrequency(int $value): int
	{
		return self::sanitizeInt($value, self::DEFAULT_CRON_FREQUENCY, 1, 1440);
	}

	/**
	 * Sanitize the attempt timeout in seconds.
	 *
	 * @param int $value Candidate value
	 * @return int Seconds, between 1 and 300
	 */
	public static function sanitizeTimeout(int $value): int
	{
		return self::sanitizeInt($value, self::DEFAULT_TIMEOUT, 1, 300);
	}

	/**
	 * Sanitize the idempotency TTL in seconds.
	 *
	 * @param int $value Candidate value
	 * @return int Seconds, 60 minimum
	 */
	public static function sanitizeIdempotencyTtl(int $value): int
	{
		return self::sanitizeInt($value, self::DEFAULT_IDEMPOTENCY_TTL, 60);
	}

	/**
	 * Sanitize the signature tolerance window in seconds.
	 *
	 * @param int $value Candidate value
	 * @return int Seconds, between 0 and 86400
	 */
	public static function sanitizeSignatureTolerance(int $value): int
	{
		return self::sanitizeInt($value, self::DEFAULT_SIGNATURE_TOLERANCE, 0, 86400);
	}

	/**
	 * Sanitize the rate limit in requests per minute.
	 *
	 * @param int $value Candidate value
	 * @return int Requests per minute, 1 minimum
	 */
	public static function sanitizeRateLimitPerMinute(int $value): int
	{
		return self::sanitizeInt($value, self::DEFAULT_RATE_LIMIT_PER_MINUTE, 1);
	}

	/**
	 * Read an integer global constant with a code default.
	 *
	 * @param string $name Constant name
	 * @param int $default Value when the constant is absent
	 * @return int The constant value, or the default
	 */
	public static function globalInt(string $name, int $default): int
	{
		global $conf;
		if (!isset($conf) || !is_object($conf) || !isset($conf->global) || !isset($conf->global->$name)) {
			// The unit suite runs without $conf, code defaults apply there.
			return $default;
		}
		return (int) $conf->global->$name;
	}

	/**
	 * Read a string global constant with a code default.
	 *
	 * @param string $name Constant name
	 * @param string $default Value when the constant is absent
	 * @return string The constant value, or the default
	 */
	public static function globalString(string $name, string $default): string
	{
		global $conf;
		if (!isset($conf) || !is_object($conf) || !isset($conf->global) || !isset($conf->global->$name)) {
			return $default;
		}
		return (string) $conf->global->$name;
	}

	/**
	 * Apply a new cron frequency to the module delivery cron row.
	 *
	 * The descriptor only reads its frequency at activation, so the cron
	 * row is updated directly for the change to take effect without
	 * module reactivation. Only the module own cron row is touched.
	 *
	 * @param int $minutes Frequency in minutes
	 * @param int $entity Entity owning the cron row
	 * @return void
	 */
	public function applyCronFrequency(int $minutes, int $entity): void
	{
		if ($this->db === null) {
			throw new RuntimeException('Cannot update the delivery cron frequency without a database handler');
		}
		$minutes = self::sanitizeCronFrequency($minutes);

		$sql = 'UPDATE '.$this->db->prefix().'cronjob SET';
		$sql .= ' frequency = '.((int) $minutes).', unitfrequency = 60';
		$sql .= " WHERE classname LIKE '%restplus%deliveryworker%'";
		$sql .= ' AND entity = '.((int) $entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to update delivery cron frequency: '.$this->db->lasterror());
		}
		if ($this->db->affected_rows($resql) !== 1) {
			// Zero rows means the cron row is missing, more than one means the match is too broad.
			throw new RuntimeException('Delivery cron frequency update matched '.$this->db->affected_rows($resql).' rows instead of one');
		}
	}
}
