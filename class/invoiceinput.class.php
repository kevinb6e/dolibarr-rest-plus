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

require_once __DIR__.'/datenormalizer.class.php';

/**
 * Boundary validation and normalization for the invoice create endpoint.
 *
 * Core accepts any field name and silently ignores typos, which corrupts
 * integrations without any error. This class reverses that: an explicit
 * whitelist decides what enters, and every violation is collected so the
 * consumer fixes the payload in one iteration. Money enters as integer
 * minor units and leaves as major units, the single conversion boundary.
 * The whitelists are module owned, like the serializer one, so a core
 * rename never changes the contract by itself.
 * The type checking helpers are protected so sibling input classes reuse
 * them instead of duplicating the boundary rules.
 */
class RestplusInvoiceInput
{
	public const TYPE_INT = 'int';
	public const TYPE_MONEY = 'money';
	public const TYPE_NUMBER = 'number';
	public const TYPE_DATE = 'date';
	public const TYPE_STRING = 'string';
	public const TYPE_ARRAY = 'array';

	/**
	 * @var array<string,string> Accepted header fields, mapped to their boundary type
	 */
	private const HEADER_FIELD_TYPES = [
		'socid' => self::TYPE_INT,
		'date' => self::TYPE_DATE,
		'date_lim_reglement' => self::TYPE_DATE,
		'date_pointoftax' => self::TYPE_DATE,
		'type' => self::TYPE_INT,
		'ref_client' => self::TYPE_STRING,
		'ref_ext' => self::TYPE_STRING,
		'fk_projet' => self::TYPE_INT,
		'fk_cond_reglement' => self::TYPE_INT,
		'fk_mode_reglement' => self::TYPE_INT,
		'fk_account' => self::TYPE_INT,
		'fk_incoterms' => self::TYPE_INT,
		'fk_facture_source' => self::TYPE_INT,
		'note_private' => self::TYPE_STRING,
		'note_public' => self::TYPE_STRING,
		'model_pdf' => self::TYPE_STRING,
		'location_incoterms' => self::TYPE_STRING,
		'multicurrency_code' => self::TYPE_STRING,
		'multicurrency_tx' => self::TYPE_NUMBER,
		'import_key' => self::TYPE_STRING,
		'total_ht' => self::TYPE_MONEY,
		'total_tva' => self::TYPE_MONEY,
		'total_ttc' => self::TYPE_MONEY,
		'localtax1' => self::TYPE_MONEY,
		'localtax2' => self::TYPE_MONEY,
		'revenuestamp' => self::TYPE_MONEY,
		'retained_warranty' => self::TYPE_MONEY,
		'multicurrency_total_ht' => self::TYPE_MONEY,
		'multicurrency_total_tva' => self::TYPE_MONEY,
		'multicurrency_total_ttc' => self::TYPE_MONEY,
		'entity' => self::TYPE_INT,
		'caller' => self::TYPE_STRING,
		'lines' => self::TYPE_ARRAY,
	];

	/**
	 * @var array<string,string> Accepted line fields, mapped to their boundary type
	 */
	private const LINE_FIELD_TYPES = [
		'desc' => self::TYPE_STRING,
		'label' => self::TYPE_STRING,
		'subprice' => self::TYPE_MONEY,
		'qty' => self::TYPE_NUMBER,
		'tva_tx' => self::TYPE_NUMBER,
		'localtax1_tx' => self::TYPE_NUMBER,
		'localtax2_tx' => self::TYPE_NUMBER,
		'fk_product' => self::TYPE_INT,
		'remise_percent' => self::TYPE_NUMBER,
		'date_start' => self::TYPE_DATE,
		'date_end' => self::TYPE_DATE,
		'fk_code_ventilation' => self::TYPE_INT,
		'info_bits' => self::TYPE_INT,
		'fk_remise_except' => self::TYPE_INT,
		'price_base_type' => self::TYPE_STRING,
		'product_type' => self::TYPE_INT,
		'rang' => self::TYPE_INT,
		'special_code' => self::TYPE_INT,
		'origin' => self::TYPE_STRING,
		'origin_id' => self::TYPE_INT,
		'fk_parent_line' => self::TYPE_INT,
		'fk_fournprice' => self::TYPE_INT,
		'pa_ht' => self::TYPE_MONEY,
		'array_options' => self::TYPE_ARRAY,
		'situation_percent' => self::TYPE_NUMBER,
		'fk_prev_id' => self::TYPE_INT,
		'fk_unit' => self::TYPE_INT,
		'ref_ext' => self::TYPE_STRING,
	];

	/**
	 * Return the boundary type of an accepted header field.
	 *
	 * @param string $field Field name
	 * @return string One of the TYPE_* constants, TYPE_STRING when the field is unknown
	 */
	public function headerType(string $field): string
	{
		return self::HEADER_FIELD_TYPES[$field] ?? self::TYPE_STRING;
	}

	/**
	 * Collect every validation error of a create payload.
	 *
	 * @param mixed $data Raw decoded request body
	 * @return array<int,string> Error messages, empty when the payload is valid
	 */
	public function collectErrors(mixed $data): array
	{
		if (!is_array($data)) {
			return ['Request body must be a JSON object'];
		}

		$errors = [];
		foreach ($data as $field => $value) {
			if ($field === 'id') {
				// Core refuses this too. A client generated primary key would collide with the sequence.
				$errors[] = "Creating with id field is forbidden";
				continue;
			}
			if ($field === 'lines') {
				continue; // Checked separately below.
			}
			if (!isset(self::HEADER_FIELD_TYPES[$field])) {
				$errors[] = "Unknown field '".$field."'";
				continue;
			}
			foreach ($this->checkType("Field '".$field."'", $value, self::HEADER_FIELD_TYPES[$field]) as $error) {
				$errors[] = $error;
			}
		}

		if (!isset($data['socid'])) {
			// Core requires socid as well. An invoice without a thirdparty is rejected upstream anyway.
			$errors[] = "Field 'socid' is mandatory";
		} elseif (is_numeric($data['socid']) && ((int) $data['socid']) <= 0) {
			$errors[] = "Field 'socid' must be a positive integer";
		}

		if (array_key_exists('lines', $data)) {
			foreach ($this->checkLines($data['lines']) as $error) {
				$errors[] = $error;
			}
		}

		return $errors;
	}

	/**
	 * Normalize accepted header values for the business object.
	 *
	 * @param array<string,mixed> $data Validated request body
	 * @return array<string,mixed> Values ready for assignment, money in major units, dates as epoch
	 */
	public function normalizeHeader(array $data): array
	{
		$header = [];
		foreach ($data as $field => $value) {
			if ($field === 'lines' || $value === null || !isset(self::HEADER_FIELD_TYPES[$field])) {
				continue;
			}
			$header[$field] = $this->convert($value, self::HEADER_FIELD_TYPES[$field]);
		}
		return $header;
	}

	/**
	 * Normalize one accepted line for the addline call.
	 *
	 * @param array<string,mixed> $line Validated line data
	 * @return array<string,mixed> Values ready for the business method, money in major units
	 */
	public function normalizeLine(array $line): array
	{
		$normalized = [];
		foreach ($line as $field => $value) {
			if ($value === null || !isset(self::LINE_FIELD_TYPES[$field])) {
				continue;
			}
			$normalized[$field] = $this->convert($value, self::LINE_FIELD_TYPES[$field]);
		}
		return $normalized;
	}

	/**
	 * Validate every line entry and collect its errors.
	 *
	 * @param mixed $lines Raw lines value from the request body
	 * @return array<int,string> Error messages
	 */
	private function checkLines(mixed $lines): array
	{
		if (!is_array($lines)) {
			return ["Field 'lines' must be an array"];
		}
		$errors = [];
		foreach ($lines as $index => $line) {
			if (!is_array($line)) {
				$errors[] = 'Line '.$index.' must be an object';
				continue;
			}
			foreach ($line as $field => $value) {
				if (!isset(self::LINE_FIELD_TYPES[$field])) {
					$errors[] = "Unknown field '".$field."' on line ".$index;
					continue;
				}
				$label = "Field '".$field."' on line ".$index;
				foreach ($this->checkType($label, $value, self::LINE_FIELD_TYPES[$field]) as $error) {
					$errors[] = $error;
				}
			}
		}
		return $errors;
	}

	/**
	 * Check one value against its boundary type.
	 *
	 * Null means the consumer omitted the field, so it passes every type.
	 * Empty strings fail non string types because they usually hide a typo.
	 *
	 * @param string $label Human readable field label for the message
	 * @param mixed $value Raw value
	 * @param string $type One of the TYPE_* constants
	 * @return array<int,string> Error messages, empty when the value is valid
	 */
	protected function checkType(string $label, mixed $value, string $type): array
	{
		if ($value === null) {
			return [];
		}
		switch ($type) {
			case self::TYPE_INT:
				if (!$this->isIntegerValue($value)) {
					return [$label.' must be an integer'];
				}
				break;
			case self::TYPE_MONEY:
				if (!$this->isIntegerValue($value)) {
					// Floats at the boundary would reintroduce the rounding errors the invariant kills.
					return [$label.' must be an integer number of minor units'];
				}
				break;
			case self::TYPE_NUMBER:
				if (!is_numeric($value)) {
					return [$label.' must be a number'];
				}
				break;
			case self::TYPE_DATE:
				// A float epoch truncates on the cast, so the boundary refuses floats outright.
				if (is_float($value) || RestplusDateNormalizer::fromInput($value) === null) {
					return [$label.' must be a date (epoch, Y-m-d H:i:s, or ISO 8601)'];
				}
				break;
			case self::TYPE_STRING:
				if (!is_string($value)) {
					return [$label.' must be a string'];
				}
				break;
			case self::TYPE_ARRAY:
				if (!is_array($value)) {
					return [$label.' must be an array'];
				}
				break;
		}
		return [];
	}

	/**
	 * Convert one validated value to its business object representation.
	 *
	 * @param mixed $value Raw value
	 * @param string $type One of the TYPE_* constants
	 * @return mixed Converted value
	 */
	protected function convert(mixed $value, string $type): mixed
	{
		switch ($type) {
			case self::TYPE_INT:
				return (int) $value;
			case self::TYPE_MONEY:
				// The single money conversion of the module. Everything inside stays major units.
				// The float divisor keeps round amounts as floats, since int division would return an int.
				return ((int) $value) / 100.0;
			case self::TYPE_NUMBER:
				return (float) $value;
			case self::TYPE_DATE:
				return RestplusDateNormalizer::fromInput($value);
			case self::TYPE_STRING:
				return (string) $value;
			default:
				return $value;
		}
	}

	/**
	 * Tell whether a raw value carries an integer.
	 *
	 * JSON decoders and form encoders disagree on int typing, so numeric strings count.
	 *
	 * @param mixed $value Raw value
	 * @return bool True when the value is an integer or an integer string
	 */
	protected function isIntegerValue(mixed $value): bool
	{
		if (is_int($value)) {
			return true;
		}
		if (!is_string($value) || preg_match('/^-?\d+$/', $value) !== 1) {
			return false;
		}
		// A numeric string beyond the int range would clamp silently on the (int) cast.
		$negative = str_starts_with($value, '-');
		$digits = ltrim($value, '-0');
		$limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
		if (strlen($digits) !== strlen($limit)) {
			return strlen($digits) < strlen($limit);
		}
		return strcmp($digits, $limit) <= 0;
	}
}
