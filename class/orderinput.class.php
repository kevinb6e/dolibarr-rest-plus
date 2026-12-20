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
 * Boundary validation and normalization for the order endpoints.
 *
 * Core POST /orders ignores the lines array and accepts any field name,
 * so typos corrupt integrations without any error. This class reverses
 * that: an explicit whitelist decides what enters, and every violation
 * is collected so the consumer fixes the payload in one iteration.
 * The field names are the Commande property names that create and update
 * read, so the normalized header assigns without a mapping table.
 * The type checking machinery is inherited from RestplusInvoiceInput,
 * so both boundaries reject the same malformed values. Money enters as
 * integer minor units and leaves as major units, the single conversion
 * boundary.
 */
class RestplusOrderInput extends RestplusInvoiceInput
{
	/**
	 * @var array<string,string> Accepted header fields, mapped to their boundary type
	 */
	private const HEADER_FIELD_TYPES = [
		'socid' => self::TYPE_INT,
		'date_commande' => self::TYPE_DATE,
		'delivery_date' => self::TYPE_DATE,
		'ref_client' => self::TYPE_STRING,
		'ref_ext' => self::TYPE_STRING,
		'fk_project' => self::TYPE_INT,
		'source' => self::TYPE_INT,
		'note_private' => self::TYPE_STRING,
		'note_public' => self::TYPE_STRING,
		'model_pdf' => self::TYPE_STRING,
		'cond_reglement_id' => self::TYPE_INT,
		'deposit_percent' => self::TYPE_NUMBER,
		'mode_reglement_id' => self::TYPE_INT,
		'fk_account' => self::TYPE_INT,
		'availability_id' => self::TYPE_INT,
		'demand_reason_id' => self::TYPE_INT,
		'shipping_method_id' => self::TYPE_INT,
		'warehouse_id' => self::TYPE_INT,
		'fk_delivery_address' => self::TYPE_INT,
		'fk_incoterms' => self::TYPE_INT,
		'location_incoterms' => self::TYPE_STRING,
		'multicurrency_code' => self::TYPE_STRING,
		'multicurrency_tx' => self::TYPE_NUMBER,
		'import_key' => self::TYPE_STRING,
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
		'info_bits' => self::TYPE_INT,
		'fk_remise_except' => self::TYPE_INT,
		'price_base_type' => self::TYPE_STRING,
		'product_type' => self::TYPE_INT,
		'rang' => self::TYPE_INT,
		'special_code' => self::TYPE_INT,
		'fk_parent_line' => self::TYPE_INT,
		'fk_fournprice' => self::TYPE_INT,
		'pa_ht' => self::TYPE_MONEY,
		'array_options' => self::TYPE_ARRAY,
		'fk_unit' => self::TYPE_INT,
		'origin' => self::TYPE_STRING,
		'origin_id' => self::TYPE_INT,
		'date_start' => self::TYPE_DATE,
		'date_end' => self::TYPE_DATE,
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
	 * Collect the errors of a payload, in create or update mode.
	 *
	 * @param mixed $data Raw decoded request body
	 * @param bool $creation True when the mandatory socid rule applies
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

		if ($creation) {
			if (!isset($data['socid'])) {
				// Core requires socid as well. An order without a thirdparty is rejected upstream anyway.
				$errors[] = "Field 'socid' is mandatory";
			} elseif (is_numeric($data['socid']) && ((int) $data['socid']) <= 0) {
				$errors[] = "Field 'socid' must be a positive integer";
			}
		} elseif (isset($data['socid']) && is_numeric($data['socid']) && ((int) $data['socid']) <= 0) {
			$errors[] = "Field 'socid' must be a positive integer";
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
}
