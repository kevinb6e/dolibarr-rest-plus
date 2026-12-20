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

use Luracast\Restler\RestException;

require_once __DIR__.'/datenormalizer.class.php';

/**
 * Pure rules for manual journal entry (bookkeeping piece) creation.
 *
 * Every rule that does not need the database lives here so the unit suite
 * covers the invariants that protect fiscal data: balanced piece, one-sided
 * lines, fiscal period membership. The database checks (accounts, journal,
 * fiscal year rows) and the insert live in RestplusAccounting.
 *
 * Amounts cross the boundary as integer minor units and stay integers through
 * every comparison; the conversion to major units happens at the insert.
 */
class RestplusJournalEntry
{
	/** @var string Default doc_type of an API-created manual piece */
	public const TYPE_MANUAL = 'manual';

	/** @var array<int,string> Accepted header fields */
	private const HEADER_FIELDS = array('doc_date', 'doc_ref', 'doc_type', 'code_journal', 'journal_label', 'piece_num', 'ref', 'lines');

	/** @var array<int,string> Accepted line fields */
	private const LINE_FIELDS = array('account_number', 'label', 'debit', 'credit', 'subledger_account', 'subledger_label');

	/**
	 * Refuse external portal users: ledger rows span every thirdparty.
	 *
	 * @param int $socid Caller thirdparty id, 0 for internal users
	 * @return void
	 * @throws RestException 403 When the caller is external
	 */
	public static function assertInternalUser(int $socid): void
	{
		if ($socid > 0) {
			throw new RestException(403, 'Journal entries are not accessible to external users');
		}
	}

	/**
	 * Validate and normalize a create payload.
	 *
	 * All errors are collected in one pass and answered as one 400, like the
	 * other resource inputs of the module.
	 *
	 * @param mixed $data Raw request body
	 * @return array{doc_date: string, doc_ref: string, doc_type: string, code_journal: string, journal_label: string|null, piece_num: int|null, ref: string|null, lines: array<int,array{account_number: string, label: string, debit: int, credit: int, subledger_account: string|null, subledger_label: string|null}>}
	 * @throws RestException 400 When the payload breaks a rule
	 */
	public static function parse(mixed $data): array
	{
		if (!is_array($data)) {
			throw new RestException(400, 'Request body must be a JSON object');
		}

		$errors = array();
		foreach ($data as $field => $value) {
			if (!in_array($field, self::HEADER_FIELDS, true)) {
				$errors[] = "Unknown field '".$field."'";
			}
		}

		$day = null;
		if (!array_key_exists('doc_date', $data) || $data['doc_date'] === null) {
			$errors[] = "Field 'doc_date' is mandatory";
		} elseif (is_float($data['doc_date']) || ($day = RestplusDateNormalizer::toDateOnly($data['doc_date'])) === null) {
			$errors[] = "Field 'doc_date' must be a date (epoch, Y-m-d H:i:s, or ISO 8601)";
		}

		$docRef = self::requiredString($data, 'doc_ref', $errors, 300);
		$codeJournal = self::requiredString($data, 'code_journal', $errors, 32);

		$docType = self::TYPE_MANUAL;
		if (isset($data['doc_type'])) {
			if (!is_string($data['doc_type']) || trim($data['doc_type']) === '') {
				$errors[] = "Field 'doc_type' must be a non-empty string";
			} else {
				$docType = trim($data['doc_type']);
			}
		}

		$journalLabel = self::optionalString($data, 'journal_label', $errors, 128);
		$ref = self::optionalString($data, 'ref', $errors, 30);

		$pieceNum = null;
		if (isset($data['piece_num'])) {
			if (!self::isIntegerValue($data['piece_num']) || (int) $data['piece_num'] <= 0) {
				$errors[] = "Field 'piece_num' must be a positive integer";
			} else {
				$pieceNum = (int) $data['piece_num'];
			}
		}

		$lines = array();
		if (!isset($data['lines']) || !is_array($data['lines'])) {
			$errors[] = "Field 'lines' must be an array";
		} elseif (count($data['lines']) < 2) {
			$errors[] = "Field 'lines' must contain at least 2 lines (a piece balances debit against credit)";
		} else {
			$totalDebit = 0;
			$totalCredit = 0;
			foreach ($data['lines'] as $index => $line) {
				$parsed = self::parseLine($line, $index, $errors);
				if ($parsed !== null) {
					$lines[] = $parsed;
					$totalDebit += $parsed['debit'];
					$totalCredit += $parsed['credit'];
				}
			}
			if (count($lines) >= 2 && $totalDebit !== $totalCredit) {
				$errors[] = 'The piece is not balanced: total debit '.$totalDebit.' != total credit '.$totalCredit.' (minor units)';
			}
		}

		if ($errors !== array()) {
			throw new RestException(400, implode('; ', $errors));
		}

		return array(
			'doc_date' => $day,
			'doc_ref' => $docRef,
			'doc_type' => $docType,
			'code_journal' => $codeJournal,
			'journal_label' => $journalLabel,
			'piece_num' => $pieceNum,
			'ref' => $ref,
			'lines' => $lines,
		);
	}

	/**
	 * Enforce the fiscal period rule, mirroring core validBookkeepingDate().
	 *
	 * With ACCOUNTANCY_FISCAL_PERIOD_MODE=blockedonclosed a day inside a
	 * closed fiscal year (statut 1) is refused; otherwise the day must fall
	 * inside an open fiscal year (statut 0). An empty date_end means the
	 * period is open-ended. Comparisons run on calendar day strings.
	 *
	 * @param string               $day     Y-m-d day of the piece
	 * @param array<int,array{date_start: string, date_end: string|null, statut: int}> $periods Fiscal years of the entity
	 * @param string               $mode    Value of ACCOUNTANCY_FISCAL_PERIOD_MODE
	 * @return void
	 * @throws RestException 400 When the day is on a closed or no active period
	 */
	public static function assertDateOnOpenPeriod(string $day, array $periods, string $mode): void
	{
		if ($mode === 'blockedonclosed') {
			foreach ($periods as $period) {
				if ((int) $period['statut'] === 1
					&& self::dayWithin($day, $period['date_start'], $period['date_end'])) {
					throw new RestException(400, 'doc_date '.$day.' is on a closed fiscal period');
				}
			}
			return;
		}

		foreach ($periods as $period) {
			if ((int) $period['statut'] === 0
				&& self::dayWithin($day, $period['date_start'], $period['date_end'])) {
				return;
			}
		}
		throw new RestException(400, 'doc_date '.$day.' is not on an active fiscal period');
	}

	/**
	 * Tell whether a day falls inside a period, end inclusive, empty end open.
	 *
	 * @param string      $day       Y-m-d day
	 * @param string      $dateStart Period start (Y-m-d or datetime, day kept)
	 * @param string|null $dateEnd   Period end, null or empty when open-ended
	 * @return bool
	 */
	private static function dayWithin(string $day, string $dateStart, ?string $dateEnd): bool
	{
		$start = substr($dateStart, 0, 10);
		if ($day < $start) {
			return false;
		}
		if ($dateEnd === null || trim($dateEnd) === '') {
			return true;
		}
		return $day <= substr($dateEnd, 0, 10);
	}

	/**
	 * Validate and normalize one line.
	 *
	 * @param mixed  $line   Raw line
	 * @param int    $index  Line position for error messages
	 * @param array<int,string> $errors Collected errors, appended to
	 * @return array{account_number: string, label: string, debit: int, credit: int, subledger_account: string|null, subledger_label: string|null}|null Null when the line is broken
	 */
	private static function parseLine(mixed $line, int $index, array &$errors): ?array
	{
		if (!is_array($line)) {
			$errors[] = 'Line '.$index.' must be an object';
			return null;
		}
		foreach ($line as $field => $value) {
			if (!in_array($field, self::LINE_FIELDS, true)) {
				$errors[] = "Unknown field '".$field."' on line ".$index;
			}
		}

		$account = null;
		if (!isset($line['account_number']) || !is_string($line['account_number']) || trim($line['account_number']) === '') {
			$errors[] = "Field 'account_number' on line ".$index.' is mandatory';
		} else {
			$account = trim($line['account_number']);
		}

		$label = '';
		if (isset($line['label'])) {
			if (!is_string($line['label'])) {
				$errors[] = "Field 'label' on line ".$index.' must be a string';
			} else {
				$label = $line['label'];
			}
		}

		$amounts = array();
		foreach (array('debit', 'credit') as $side) {
			$amounts[$side] = 0;
			if (isset($line[$side])) {
				if (!self::isIntegerValue($line[$side]) || (int) $line[$side] < 0) {
					$errors[] = "Field '".$side."' on line ".$index.' must be a non-negative integer number of minor units';
				} else {
					$amounts[$side] = (int) $line[$side];
				}
			}
		}
		if ($amounts['debit'] > 0 && $amounts['credit'] > 0) {
			$errors[] = 'Line '.$index.' carries both a debit and a credit amount; a line is one-sided';
		}
		if ($amounts['debit'] === 0 && $amounts['credit'] === 0) {
			$errors[] = 'Line '.$index.' carries no amount; exactly one of debit or credit must be non-zero';
		}

		$subledgerAccount = self::optionalLineString($line, 'subledger_account', $index, $errors);
		$subledgerLabel = self::optionalLineString($line, 'subledger_label', $index, $errors);

		if ($account === null || ($amounts['debit'] === 0 && $amounts['credit'] === 0) || ($amounts['debit'] > 0 && $amounts['credit'] > 0)) {
			return null;
		}

		return array(
			'account_number' => $account,
			'label' => $label,
			'debit' => $amounts['debit'],
			'credit' => $amounts['credit'],
			'subledger_account' => $subledgerAccount,
			'subledger_label' => $subledgerLabel,
		);
	}

	/**
	 * Read a required trimmed string header field.
	 *
	 * @param array<string,mixed> $data   Raw payload
	 * @param string              $field  Field name
	 * @param array<int,string>   $errors Collected errors, appended to
	 * @param int                 $max    Maximum length in characters
	 * @return string Trimmed value, empty string when broken
	 */
	private static function requiredString(array $data, string $field, array &$errors, int $max): string
	{
		if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '') {
			$errors[] = "Field '".$field."' is mandatory";
			return '';
		}
		$value = trim($data[$field]);
		if (strlen($value) > $max) {
			$errors[] = "Field '".$field."' exceeds ".$max.' characters';
			return '';
		}
		return $value;
	}

	/**
	 * Read an optional string header field.
	 *
	 * @param array<string,mixed> $data   Raw payload
	 * @param string              $field  Field name
	 * @param array<int,string>   $errors Collected errors, appended to
	 * @param int                 $max    Maximum length in characters
	 * @return string|null Trimmed value, null when absent
	 */
	private static function optionalString(array $data, string $field, array &$errors, int $max): ?string
	{
		if (!isset($data[$field])) {
			return null;
		}
		if (!is_string($data[$field])) {
			$errors[] = "Field '".$field."' must be a string";
			return null;
		}
		$value = trim($data[$field]);
		if (strlen($value) > $max) {
			$errors[] = "Field '".$field."' exceeds ".$max.' characters';
			return null;
		}
		return $value === '' ? null : $value;
	}

	/**
	 * Read an optional string line field.
	 *
	 * @param array<string,mixed> $line   Raw line
	 * @param string              $field  Field name
	 * @param int                 $index  Line position for error messages
	 * @param array<int,string>   $errors Collected errors, appended to
	 * @return string|null Trimmed value, null when absent
	 */
	private static function optionalLineString(array $line, string $field, int $index, array &$errors): ?string
	{
		if (!isset($line[$field])) {
			return null;
		}
		if (!is_string($line[$field])) {
			$errors[] = "Field '".$field."' on line ".$index.' must be a string';
			return null;
		}
		$value = trim($line[$field]);
		return $value === '' ? null : $value;
	}

	/**
	 * Tell whether a raw value carries an integer, range-checked.
	 *
	 * JSON decoders and form encoders disagree on int typing, so numeric
	 * strings count. A numeric string beyond the int range would clamp
	 * silently on the (int) cast, so it is refused.
	 *
	 * @param mixed $value Raw value
	 * @return bool True when the value is an integer or an integer string in range
	 */
	private static function isIntegerValue(mixed $value): bool
	{
		if (is_int($value)) {
			return true;
		}
		if (!is_string($value) || preg_match('/^-?\d+$/', $value) !== 1) {
			return false;
		}
		$negative = str_starts_with($value, '-');
		$digits = ltrim($value, '-0');
		$limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
		if (strlen($digits) !== strlen($limit)) {
			return strlen($digits) < strlen($limit);
		}
		return strcmp($digits, $limit) <= 0;
	}
}
