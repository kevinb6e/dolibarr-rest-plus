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
 * Generic whitelist validation for the Restplus CRUD resources.
 *
 * Every resource shares the same rules: unknown fields are rejected, types
 * are checked at the boundary, and every error is collected in one pass.
 * Per resource maps live in factory methods so the API class stays thin.
 */
class RestplusResourceInput extends RestplusInvoiceInput
{
	/** @var array<string,string> */
	private array $headerFields;

	/** @var array<string,string> */
	private array $lineFields;

	/** @var array<int,string> */
	private array $required;

	/** @var callable|null */
	private $validator;

	/** @var array<string,string> Public alias name to canonical field name */
	private array $aliases;

	/**
	 * @param array<string,string> $headerFields Header field type map
	 * @param array<string,string> $lineFields   Line field type map, empty when the resource has no lines
	 * @param array<int,string>    $required     Mandatory header fields on create
	 * @param callable|null        $validator    Optional extra validator returning error strings
	 * @param array<string,string> $aliases      Public alias name to canonical field name
	 */
	public function __construct(array $headerFields, array $lineFields = [], array $required = [], ?callable $validator = null, array $aliases = [])
	{
		$this->headerFields = $headerFields;
		$this->lineFields = $lineFields;
		$this->required = $required;
		$this->validator = $validator;
		$this->aliases = $aliases;
	}

	/**
	 * Build the proposal create input.
	 */
	public static function proposal(): self
	{
		return new self([
			'socid' => self::TYPE_INT,
			'date' => self::TYPE_DATE,
			'fin_validite' => self::TYPE_DATE,
			'duree_validite' => self::TYPE_INT,
			'ref_client' => self::TYPE_STRING,
			'ref_ext' => self::TYPE_STRING,
			'fk_project' => self::TYPE_INT,
			'cond_reglement_id' => self::TYPE_INT,
			'mode_reglement_id' => self::TYPE_INT,
			'demand_reason_id' => self::TYPE_INT,
			'availability_id' => self::TYPE_INT,
			'shipping_method_id' => self::TYPE_INT,
			'deposit_percent' => self::TYPE_NUMBER,
			'note_private' => self::TYPE_STRING,
			'note_public' => self::TYPE_STRING,
			'model_pdf' => self::TYPE_STRING,
			'multicurrency_code' => self::TYPE_STRING,
			'multicurrency_tx' => self::TYPE_NUMBER,
			'import_key' => self::TYPE_STRING,
			'entity' => self::TYPE_INT,
			'caller' => self::TYPE_STRING,
			'lines' => self::TYPE_ARRAY,
		], self::proposalLineFields(), ['socid']);
	}

	/**
	 * Build the payment create input.
	 */
	public static function payment(): self
	{
		$validator = static function (array $data): array {
			if (isset($data['amount']) && is_numeric($data['amount']) && (int) $data['amount'] <= 0) {
				return ["Field 'amount' must be a positive integer number of minor units"];
			}
			return [];
		};
		return new self([
			'invoice_id' => self::TYPE_INT,
			'amount' => self::TYPE_MONEY,
			'date' => self::TYPE_DATE,
			'payment_mode_id' => self::TYPE_INT,
			'account_id' => self::TYPE_INT,
			'num_payment' => self::TYPE_STRING,
			'note_private' => self::TYPE_STRING,
			'ref_ext' => self::TYPE_STRING,
			'ext_payment_id' => self::TYPE_STRING,
			'ext_payment_site' => self::TYPE_STRING,
			'close_paid_invoices' => self::TYPE_INT,
		], [], ['invoice_id', 'amount', 'payment_mode_id'], $validator);
	}

	/**
	 * Build the payment update input.
	 */
	public static function paymentUpdate(): self
	{
		return new self([
			'date' => self::TYPE_DATE,
			'num_payment' => self::TYPE_STRING,
			'account_id' => self::TYPE_INT,
			'note_private' => self::TYPE_STRING,
		]);
	}

	/**
	 * Build the product create input.
	 */
	public static function product(): self
	{
		return new self([
			'ref' => self::TYPE_STRING,
			'label' => self::TYPE_STRING,
			'description' => self::TYPE_STRING,
			'other' => self::TYPE_STRING,
			'type' => self::TYPE_INT,
			'price' => self::TYPE_MONEY,
			'price_ttc' => self::TYPE_MONEY,
			'price_min' => self::TYPE_MONEY,
			'price_min_ttc' => self::TYPE_MONEY,
			'price_base_type' => self::TYPE_STRING,
			'tva_tx' => self::TYPE_NUMBER,
			'tva_npr' => self::TYPE_INT,
			'localtax1_tx' => self::TYPE_NUMBER,
			'localtax2_tx' => self::TYPE_NUMBER,
			'localtax1_type' => self::TYPE_STRING,
			'localtax2_type' => self::TYPE_STRING,
			'default_vat_code' => self::TYPE_STRING,
			'status' => self::TYPE_INT,
			'status_buy' => self::TYPE_INT,
			'tosell' => self::TYPE_INT,
			'tobuy' => self::TYPE_INT,
			'finished' => self::TYPE_INT,
			'weight' => self::TYPE_NUMBER,
			'weight_units' => self::TYPE_INT,
			'length' => self::TYPE_NUMBER,
			'length_units' => self::TYPE_INT,
			'width' => self::TYPE_NUMBER,
			'width_units' => self::TYPE_INT,
			'height' => self::TYPE_NUMBER,
			'height_units' => self::TYPE_INT,
			'surface' => self::TYPE_NUMBER,
			'surface_units' => self::TYPE_INT,
			'volume' => self::TYPE_NUMBER,
			'volume_units' => self::TYPE_INT,
			'barcode' => self::TYPE_STRING,
			'barcode_type' => self::TYPE_STRING,
			'barcode_type_code' => self::TYPE_STRING,
			'seuil_stock_alerte' => self::TYPE_NUMBER,
			'desiredstock' => self::TYPE_NUMBER,
			'accountancy_code_sell' => self::TYPE_STRING,
			'accountancy_code_sell_intra' => self::TYPE_STRING,
			'accountancy_code_sell_export' => self::TYPE_STRING,
			'accountancy_code_buy' => self::TYPE_STRING,
			'accountancy_code_buy_intra' => self::TYPE_STRING,
			'accountancy_code_buy_export' => self::TYPE_STRING,
			'duration_value' => self::TYPE_INT,
			'duration_unit' => self::TYPE_STRING,
			'fk_default_workstation' => self::TYPE_INT,
			'customcode' => self::TYPE_STRING,
			'url' => self::TYPE_STRING,
			'fk_unit' => self::TYPE_INT,
			'array_options' => self::TYPE_ARRAY,
			'entity' => self::TYPE_INT,
			'caller' => self::TYPE_STRING,
		], [], ['ref']);
	}

	/**
	 * Build the thirdparty create input.
	 */
	public static function thirdparty(): self
	{
		// Core names the property name where v1 said nom. Accept both so a
		// consumer written against the core vocabulary keeps working.
		return new self([
			'nom' => self::TYPE_STRING,
			'name_alias' => self::TYPE_STRING,
			'email' => self::TYPE_STRING,
			'phone' => self::TYPE_STRING,
			'phone_mobile' => self::TYPE_STRING,
			'fax' => self::TYPE_STRING,
			'url' => self::TYPE_STRING,
			'address' => self::TYPE_STRING,
			'zip' => self::TYPE_STRING,
			'town' => self::TYPE_STRING,
			'country_id' => self::TYPE_INT,
			'state_id' => self::TYPE_INT,
			'client' => self::TYPE_INT,
			'fournisseur' => self::TYPE_INT,
			'code_client' => self::TYPE_STRING,
			'code_fournisseur' => self::TYPE_STRING,
			'siren' => self::TYPE_STRING,
			'siret' => self::TYPE_STRING,
			'ape' => self::TYPE_STRING,
			'idprof1' => self::TYPE_STRING,
			'idprof2' => self::TYPE_STRING,
			'idprof3' => self::TYPE_STRING,
			'idprof4' => self::TYPE_STRING,
			'idprof5' => self::TYPE_STRING,
			'idprof6' => self::TYPE_STRING,
			'tva_intra' => self::TYPE_STRING,
			'tva_assuj' => self::TYPE_INT,
			'country_code' => self::TYPE_STRING,
			'note_private' => self::TYPE_STRING,
			'note_public' => self::TYPE_STRING,
			'currency_code' => self::TYPE_STRING,
			'multicurrency_code' => self::TYPE_STRING,
			'default_lang' => self::TYPE_STRING,
			'parent' => self::TYPE_INT,
			'fk_incoterms' => self::TYPE_INT,
			'location_incoterms' => self::TYPE_STRING,
			'typent_id' => self::TYPE_INT,
			'effectif' => self::TYPE_INT,
			'capital' => self::TYPE_MONEY,
			'code_compta' => self::TYPE_STRING,
			'code_compta_fournisseur' => self::TYPE_STRING,
			'accountancy_code_buy' => self::TYPE_STRING,
			'accountancy_code_sell' => self::TYPE_STRING,
			'ref_ext' => self::TYPE_STRING,
			'import_key' => self::TYPE_STRING,
			'entity' => self::TYPE_INT,
			'caller' => self::TYPE_STRING,
		], [], ['nom'], null, ['name' => 'nom']);
	}

	/**
	 * Build the contact create input.
	 *
	 * The socid visibility check cannot run here: it needs the database
	 * and the API user, so the API class validates it against the
	 * caller's visible thirdparties before the create.
	 */
	public static function contact(): self
	{
		return new self([
			'socid' => self::TYPE_INT,
			'lastname' => self::TYPE_STRING,
			'firstname' => self::TYPE_STRING,
			'email' => self::TYPE_STRING,
			'phone_pro' => self::TYPE_STRING,
			'phone_perso' => self::TYPE_STRING,
			'phone_mobile' => self::TYPE_STRING,
			'ref_ext' => self::TYPE_STRING,
			'entity' => self::TYPE_INT,
			'caller' => self::TYPE_STRING,
		], [], ['lastname']);
	}

	/**
	 * Build the expense report create input.
	 */
	public static function expense(): self
	{
		return new self([
			'fk_user_author' => self::TYPE_INT,
			'date_debut' => self::TYPE_DATE,
			'date_fin' => self::TYPE_DATE,
			'fk_c_paiement' => self::TYPE_INT,
			'modepaymentid' => self::TYPE_INT,
			'note_private' => self::TYPE_STRING,
			'note_public' => self::TYPE_STRING,
			'entity' => self::TYPE_INT,
			'caller' => self::TYPE_STRING,
			'lines' => self::TYPE_ARRAY,
		], [
			'qty' => self::TYPE_NUMBER,
			'up' => self::TYPE_MONEY,
			'value_unit' => self::TYPE_MONEY,
			'fk_c_type_fees' => self::TYPE_INT,
			'vatrate' => self::TYPE_NUMBER,
			'date' => self::TYPE_DATE,
			'comments' => self::TYPE_STRING,
			'fk_project' => self::TYPE_INT,
			'fk_c_exp_tax_cat' => self::TYPE_INT,
			'type' => self::TYPE_INT,
			'fk_ecm_files' => self::TYPE_INT,
		]);
	}

	/**
	 * Build the business expense create input.
	 */
	public static function businessExpense(): self
	{
		$validator = static function (array $data): array {
			if (isset($data['amount']) && is_numeric($data['amount']) && (int) $data['amount'] <= 0) {
				return ["Field 'amount' must be a positive integer number of minor units"];
			}
			return [];
		};
		return new self([
			'label' => self::TYPE_STRING,
			'amount' => self::TYPE_MONEY,
			'date' => self::TYPE_DATE,
			'category' => self::TYPE_STRING,
			'project' => self::TYPE_INT,
			'notes' => self::TYPE_STRING,
			'entity' => self::TYPE_INT,
		], [], ['label', 'amount', 'date'], $validator);
	}

	/**
	 * Build the business expense update input.
	 */
	public static function businessExpenseUpdate(): self
	{
		$validator = static function (array $data): array {
			if (isset($data['amount']) && is_numeric($data['amount']) && (int) $data['amount'] <= 0) {
				return ["Field 'amount' must be a positive integer number of minor units"];
			}
			return [];
		};
		return new self([
			'label' => self::TYPE_STRING,
			'amount' => self::TYPE_MONEY,
			'date' => self::TYPE_DATE,
			'category' => self::TYPE_STRING,
			'project' => self::TYPE_INT,
			'notes' => self::TYPE_STRING,
			'entity' => self::TYPE_INT,
		], [], [], $validator);
	}

	/**
	 * Build the tax rate create input.
	 */
	public static function taxRate(): self
	{
		return new self([
			'code' => self::TYPE_STRING,
			'taux' => self::TYPE_NUMBER,
			'localtax1' => self::TYPE_STRING,
			'localtax2' => self::TYPE_STRING,
			'localtax1_type' => self::TYPE_STRING,
			'localtax2_type' => self::TYPE_STRING,
			'type_vat' => self::TYPE_INT,
			'use_default' => self::TYPE_INT,
			'note' => self::TYPE_STRING,
			'active' => self::TYPE_INT,
			'fk_pays' => self::TYPE_INT,
			'recuperableonly' => self::TYPE_INT,
			'accountancy_code_sell' => self::TYPE_STRING,
			'accountancy_code_buy' => self::TYPE_STRING,
		], [], ['code', 'taux']);
	}

	/**
	 * @return array<string,string>
	 */
	private static function proposalLineFields(): array
	{
		return [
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
			'info_bits' => self::TYPE_INT,
			'product_type' => self::TYPE_INT,
			'rang' => self::TYPE_INT,
			'special_code' => self::TYPE_INT,
			'fk_parent_line' => self::TYPE_INT,
			'fk_fournprice' => self::TYPE_INT,
			'pa_ht' => self::TYPE_MONEY,
			'date_start' => self::TYPE_DATE,
			'date_end' => self::TYPE_DATE,
			'array_options' => self::TYPE_ARRAY,
			'fk_unit' => self::TYPE_INT,
			'origin' => self::TYPE_STRING,
			'origin_id' => self::TYPE_INT,
			'fk_remise_except' => self::TYPE_INT,
		];
	}

	public function headerType(string $field): string
	{
		return $this->headerFields[$field] ?? self::TYPE_STRING;
	}

	public function collectErrors(mixed $data): array
	{
		return $this->collectFieldErrors($data, true);
	}

	public function collectUpdateErrors(mixed $data): array
	{
		return $this->collectFieldErrors($data, false);
	}

	public function normalizeHeader(array $data): array
	{
		$header = [];
		foreach ($data as $field => $value) {
			$canonical = $this->aliases[$field] ?? $field;
			if ($field === 'lines' || $value === null || !isset($this->headerFields[$canonical])) {
				continue;
			}
			$header[$canonical] = $this->convert($value, $this->headerFields[$canonical]);
		}
		return $header;
	}

	public function normalizeLine(array $line): array
	{
		$normalized = [];
		foreach ($line as $field => $value) {
			if ($value === null || !isset($this->lineFields[$field])) {
				continue;
			}
			$normalized[$field] = $this->convert($value, $this->lineFields[$field]);
		}
		return $normalized;
	}

	private function collectFieldErrors(mixed $data, bool $creation): array
	{
		if (!is_array($data)) {
			return ['Request body must be a JSON object'];
		}

		$errors = [];
		foreach ($data as $field => $value) {
			if ($field === 'id') {
				$errors[] = "Creating with id field is forbidden";
				continue;
			}
			if ($field === 'lines') {
				continue;
			}
			$canonical = $this->aliases[$field] ?? $field;
			if (!isset($this->headerFields[$canonical])) {
				$errors[] = "Unknown field '".$field."'";
				continue;
			}
			if ($canonical !== $field && array_key_exists($canonical, $data)) {
				// One value under two keys. Picking one silently would hide a consumer bug.
				$errors[] = "Fields '".$canonical."' and '".$field."' are aliases, send only one";
				continue;
			}
			foreach ($this->checkType("Field '".$field."'", $value, $this->headerFields[$canonical]) as $error) {
				$errors[] = $error;
			}
		}

		if ($creation) {
			foreach ($this->required as $field) {
				$provided = array_key_exists($field, $data) && $data[$field] !== null;
				foreach (array_keys($this->aliases, $field, true) as $alias) {
					$provided = $provided || (array_key_exists($alias, $data) && $data[$alias] !== null);
				}
				if (!$provided) {
					$errors[] = "Field '".$field."' is mandatory";
				}
			}
		}

		if (isset($data['lines'])) {
			if (empty($this->lineFields)) {
				$errors[] = "Field 'lines' is not supported on this resource";
			} else {
				foreach ($this->checkLines($data['lines']) as $error) {
					$errors[] = $error;
				}
			}
		}

		if ($this->validator !== null) {
			foreach (($this->validator)($data) as $error) {
				$errors[] = $error;
			}
		}

		return $errors;
	}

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
				if (!isset($this->lineFields[$field])) {
					$errors[] = "Unknown field '".$field."' on line ".$index;
					continue;
				}
				$label = "Field '".$field."' on line ".$index;
				foreach ($this->checkType($label, $value, $this->lineFields[$field]) as $error) {
					$errors[] = $error;
				}
			}
		}
		return $errors;
	}
}
