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

require_once __DIR__.'/invoiceinput.class.php';

/**
 * Boundary validation and normalization for the recurring invoice endpoints.
 *
 * Core only exposes recurring invoices through GET templates, so no core
 * input contract exists to mirror. The whitelist follows the FactureRec
 * property names and the core card-rec form fields. The type checking
 * machinery is inherited from RestplusInvoiceInput, so both boundaries
 * reject the same malformed values. Money enters as integer minor units
 * and leaves as major units, the single conversion boundary.
 */
class RestplusRecurringInvoiceInput extends RestplusInvoiceInput
{
	/**
	 * @var array<int,string> Units the core recurring invoice form offers
	 */
	private const UNIT_FREQUENCY_VALUES = ['d', 'm', 'y'];

	/**
	 * @var array<string,string> Accepted header fields, mapped to their boundary type
	 */
	private const RECURRING_HEADER_FIELD_TYPES = [
		'socid' => self::TYPE_INT,
		'title' => self::TYPE_STRING,
		'frequency' => self::TYPE_INT,
		'unit_frequency' => self::TYPE_STRING,
		'date_when' => self::TYPE_DATE,
		'nb_gen_max' => self::TYPE_INT,
		'auto_validate' => self::TYPE_INT,
		'generate_pdf' => self::TYPE_INT,
		'suspended' => self::TYPE_INT,
		'usenewprice' => self::TYPE_INT,
		'subtype' => self::TYPE_INT,
		'note_public' => self::TYPE_STRING,
		'model_pdf' => self::TYPE_STRING,
		'fk_projet' => self::TYPE_INT,
		'fk_account' => self::TYPE_INT,
		'fk_cond_reglement' => self::TYPE_INT,
		'fk_mode_reglement' => self::TYPE_INT,
		'fk_societe_rib' => self::TYPE_INT,
		'date_lim_reglement' => self::TYPE_DATE,
		'rule_for_lines_dates' => self::TYPE_STRING,
		'entity' => self::TYPE_INT,
		'caller' => self::TYPE_STRING,
		'lines' => self::TYPE_ARRAY,
	];

	/**
	 * @var array<string,string> Accepted line fields, mapped to their boundary type
	 */
	private const RECURRING_LINE_FIELD_TYPES = [
		'desc' => self::TYPE_STRING,
		'label' => self::TYPE_STRING,
		'subprice' => self::TYPE_MONEY,
		'qty' => self::TYPE_NUMBER,
		'tva_tx' => self::TYPE_NUMBER,
		'localtax1_tx' => self::TYPE_NUMBER,
		'localtax2_tx' => self::TYPE_NUMBER,
		'fk_product' => self::TYPE_INT,
		'remise_percent' => self::TYPE_NUMBER,
		'price_base_type' => self::TYPE_STRING,
		'product_type' => self::TYPE_INT,
		'rang' => self::TYPE_INT,
		'special_code' => self::TYPE_INT,
		'info_bits' => self::TYPE_INT,
		'fk_parent_line' => self::TYPE_INT,
		'fk_unit' => self::TYPE_INT,
		'pa_ht' => self::TYPE_MONEY,
		'fk_fournprice' => self::TYPE_INT,
		'date_start_fill' => self::TYPE_INT,
		'date_end_fill' => self::TYPE_INT,
		'array_options' => self::TYPE_ARRAY,
	];

	/**
	 * Return the boundary type of an accepted header field.
	 *
	 * @param string $field Field name
	 * @return string One of the TYPE_* constants, TYPE_STRING when the field is unknown
	 */
	public function headerType(string $field): string
	{
		return self::RECURRING_HEADER_FIELD_TYPES[$field] ?? self::TYPE_STRING;
	}

	/**
	 * Collect every validation error of a create payload.
	 *
	 * @param mixed $data Raw decoded request body
	 * @return array<int,string> Error messages, empty when the payload is valid
	 */
	public function collectErrors(mixed $data): array
	{
		return $this->collectFieldErrors($data, true);
	}

	/**
	 * Collect every validation error of a partial update payload.
	 *
	 * An update sends only the fields that change, so no field is mandatory.
	 * Provided values still face the same type and whitelist rules.
	 *
	 * @param mixed $data Raw decoded request body
	 * @return array<int,string> Error messages, empty when the payload is valid
	 */
	public function collectUpdateErrors(mixed $data): array
	{
		return $this->collectFieldErrors($data, false);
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
			if ($field === 'lines' || $value === null || !isset(self::RECURRING_HEADER_FIELD_TYPES[$field])) {
				continue;
			}
			$header[$field] = $this->convert($value, self::RECURRING_HEADER_FIELD_TYPES[$field]);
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
			if ($value === null || !isset(self::RECURRING_LINE_FIELD_TYPES[$field])) {
				continue;
			}
			$normalized[$field] = $this->convert($value, self::RECURRING_LINE_FIELD_TYPES[$field]);
		}
		return $normalized;
	}

	/**
	 * Collect the errors of a payload, in create or update mode.
	 *
	 * @param mixed $data Raw decoded request body
	 * @param bool $creation True when mandatory fields and the frequency unit rule apply
	 * @return array<int,string> Error messages, empty when the payload is valid
	 */
	private function collectFieldErrors(mixed $data, bool $creation): array
	{
		if (!is_array($data)) {
			return ['Request body must be a JSON object'];
		}

		$errors = [];
		foreach ($data as $field => $value) {
			if ($field === 'id') {
				// The id travels in the URL. A body id would collide with the sequence.
				$errors[] = "Field 'id' is forbidden";
				continue;
			}
			if ($field === 'lines') {
				continue; // Checked separately below.
			}
			if (!isset(self::RECURRING_HEADER_FIELD_TYPES[$field])) {
				$errors[] = "Unknown field '".$field."'";
				continue;
			}
			foreach ($this->checkType("Field '".$field."'", $value, self::RECURRING_HEADER_FIELD_TYPES[$field]) as $error) {
				$errors[] = $error;
			}
		}

		if (isset($data['unit_frequency']) && $data['unit_frequency'] !== null && !in_array($data['unit_frequency'], self::UNIT_FREQUENCY_VALUES, true)) {
			// The core form only offers day, month and year. A typo would store an unusable unit.
			$errors[] = "Field 'unit_frequency' must be one of: d, m, y";
		}

		if (!empty($data['frequency']) && empty($data['unit_frequency'])) {
			// Core setFrequencyAndUnit refuses the same combination, in create and update alike.
			$errors[] = "Field 'unit_frequency' is mandatory when 'frequency' is set";
		}

		if ($creation) {
			if (!isset($data['socid'])) {
				// The fk_soc column is NOT NULL, so the boundary requires it.
				$errors[] = "Field 'socid' is mandatory";
			} elseif (is_numeric($data['socid']) && ((int) $data['socid']) <= 0) {
				$errors[] = "Field 'socid' must be a positive integer";
			}
			if (!isset($data['title']) || (is_scalar($data['title']) && trim((string) $data['title']) === '')) {
				// The titre column is NOT NULL, so the boundary requires it.
				// The is_scalar guard keeps an array title on its single type error.
				$errors[] = "Field 'title' is mandatory";
			}
		} else {
			if (isset($data['socid']) && is_numeric($data['socid']) && ((int) $data['socid']) <= 0) {
				$errors[] = "Field 'socid' must be a positive integer";
			}
			if (isset($data['title']) && is_scalar($data['title']) && trim((string) $data['title']) === '') {
				$errors[] = "Field 'title' must not be empty";
			}
		}

		if (isset($data['lines'])) {
			foreach ($this->checkLines($data['lines']) as $error) {
				$errors[] = $error;
			}
		}

		return $errors;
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
				if (!isset(self::RECURRING_LINE_FIELD_TYPES[$field])) {
					$errors[] = "Unknown field '".$field."' on line ".$index;
					continue;
				}
				$label = "Field '".$field."' on line ".$index;
				foreach ($this->checkType($label, $value, self::RECURRING_LINE_FIELD_TYPES[$field]) as $error) {
					$errors[] = $error;
				}
			}
		}
		return $errors;
	}
}
