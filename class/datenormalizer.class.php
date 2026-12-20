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
 * Date normalization for the Restplus API boundary.
 *
 * The class name carries the module prefix because Dolibarr loads module code
 * in the shared global namespace, where a generic name could collide.
 */
class RestplusDateNormalizer
{
	/**
	 * Convert any accepted input to an ISO 8601 UTC string.
	 *
	 * @param mixed $value Epoch int, numeric string, Y-m-d H:i:s, or ISO 8601
	 * @return string|null ISO 8601 UTC like 2026-12-20T14:30:00Z, null when unparseable
	 */
	public static function toIso8601(mixed $value): ?string
	{
		$epoch = self::fromInput($value);
		if ($epoch === null) {
			return null;
		}
		return gmdate('Y-m-d\TH:i:s\Z', $epoch);
	}

	/**
	 * Convert any accepted input to its calendar day in Y-m-d form.
	 *
	 * Date-only database columns carry no instant. Taking a UTC day from a
	 * zoned value shifts the day for consumers in other offsets, so the
	 * calendar day written in the input wins when one is present.
	 *
	 * @param mixed $value Epoch, numeric string, Y-m-d, datetime or ISO 8601
	 * @return string|null Y-m-d day, null when unparseable or empty
	 */
	public static function toDateOnly(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}
		if (is_string($value)) {
			$trimmed = trim($value);
			if ($trimmed === '') {
				return null;
			}
			$epoch = self::fromInput($trimmed);
			if ($epoch === null) {
				return null;
			}
			if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:$|[ T])/', $trimmed, $matches) === 1) {
				return $matches[1];
			}
			return gmdate('Y-m-d', $epoch);
		}
		$epoch = self::fromInput($value);
		if ($epoch === null) {
			return null;
		}
		return gmdate('Y-m-d', $epoch);
	}

	/**
	 * Convert any accepted input to a Unix epoch.
	 *
	 * Naive datetimes are read as UTC. Dolibarr stores naive datetimes while
	 * servers sit in different timezones, so the server zone must not shift the instant.
	 *
	 * @param mixed $value Epoch int, numeric string, Y-m-d H:i:s, or ISO 8601
	 * @return int|null Unix epoch, null when the value is empty or unparseable
	 */
	public static function fromInput(mixed $value): ?int
	{
		if ($value === null) {
			return null;
		}
		if (is_int($value)) {
			return $value;
		}
		if (is_float($value)) {
			// The (int) cast truncates the fraction silently, so only integral floats pass.
			return floor($value) === $value ? (int) $value : null;
		}
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		if ($value === '') {
			return null;
		}
		// An 8 digit string reads as a Ymd date first: as an epoch it would land in 1970.
		if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $matches) === 1) {
			if (!checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
				return null;
			}
			return gmmktime(0, 0, 0, (int) $matches[2], (int) $matches[3], (int) $matches[1]);
		}
		if (preg_match('/^-?\d+$/', $value) === 1) {
			return (int) $value;
		}
		$epoch = self::parseNaive($value);
		if ($epoch !== null) {
			return $epoch;
		}
		return self::parseIso8601Zoned($value);
	}

	/**
	 * Parse a naive datetime as UTC.
	 *
	 * @param string $value Datetime without zone designator
	 * @return int|null Unix epoch, null when no format matches cleanly
	 */
	private static function parseNaive(string $value): ?int
	{
		// createFromFormat accepts single digit months, days and hours, so the
		// shape is guarded before the format loop runs.
		if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?$/', $value) !== 1) {
			return null;
		}
		foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d'] as $format) {
			$date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
			if ($date === false) {
				continue;
			}
			// Warnings signal overflow like February 30. PHP rolls over silently otherwise.
			$errors = DateTimeImmutable::getLastErrors();
			if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
				return $date->getTimestamp();
			}
		}
		return null;
	}

	/**
	 * Parse an ISO 8601 string carrying an explicit zone designator.
	 *
	 * The date constructor rolls invalid dates over silently, so the
	 * components are validated before the string is parsed.
	 *
	 * @param string $value ISO 8601 datetime with Z or a numeric offset
	 * @return int|null Unix epoch, null when the string is invalid
	 */
	private static function parseIso8601Zoned(string $value): ?int
	{
		$pattern = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/';
		if (preg_match($pattern, $value, $matches) !== 1) {
			return null;
		}
		if (!checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
			return null;
		}
		if ((int) $matches[4] > 23 || (int) $matches[5] > 59) {
			return null;
		}
		if (isset($matches[6]) && $matches[6] !== '' && (int) $matches[6] > 59) {
			return null;
		}
		try {
			return (new DateTimeImmutable($value))->getTimestamp();
		} catch (Exception) {
			return null;
		}
	}
}
