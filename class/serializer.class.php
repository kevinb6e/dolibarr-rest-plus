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
 * Shared whitelist serializer for Restplus resources.
 *
 * One whitelist feeds both REST responses and webhook payloads, so the two
 * surfaces cannot drift apart. Only listed properties are read, which keeps
 * internal Dolibarr properties out of the output by construction.
 * Money leaves as integer cents because this class is the single conversion boundary.
 */
class RestplusSerializer
{
	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const INVOICE_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'ref_ext' => 'string',
		'ref_client' => 'string',
		'socid' => 'int',
		'statut' => 'int',
		'status' => 'int',
		'type' => 'int',
		'date' => 'date',
		'date_pointoftax' => 'date',
		'date_lim_reglement' => 'date',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'total_localtax1' => 'money',
		'total_localtax2' => 'money',
		'revenuestamp' => 'money',
		'retained_warranty' => 'money',
		'fk_project' => 'int',
		'cond_reglement_id' => 'int',
		'mode_reglement_id' => 'int',
		'fk_account' => 'int',
		'fk_incoterms' => 'int',
		'location_incoterms' => 'string',
		'fk_facture_source' => 'int',
		'note_public' => 'string',
		'model_pdf' => 'string',
		// Persisted column Facture::fetch loads: relative path of the last main
		// generated document, empty when no template with update_main_doc_field
		// ever generated one. Read-only, never triggers generation.
		'last_main_doc' => 'string',
		'multicurrency_code' => 'string',
		'multicurrency_tx' => 'float',
		'multicurrency_total_ht' => 'money',
		'multicurrency_total_tva' => 'money',
		'multicurrency_total_ttc' => 'money',
		'import_key' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const INVOICE_LINE_WHITELIST = [
		'id' => 'int',
		'fk_product' => 'int',
		'label' => 'string',
		'desc' => 'string',
		'product_type' => 'int',
		'qty' => 'float',
		'subprice' => 'money',
		'remise_percent' => 'float',
		'tva_tx' => 'float',
		'localtax1_tx' => 'float',
		'localtax2_tx' => 'float',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'rang' => 'int',
		'date_start' => 'date',
		'date_end' => 'date',
		'fk_parent_line' => 'int',
		'situation_percent' => 'float',
		'ref_ext' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 *
	 * Billing identity fields travel back out so a consumer that mirrored them
	 * on write can read them back. Societe carries nom and name and
	 * country_id and country_code, and core exposes both. The date twin is
	 * date_creation only: core sets no datec property, but the v1 name stays
	 * listed for objects that carry it.
	 */
	private const THIRDPARTY_WHITELIST = [
		'id' => 'int',
		'nom' => 'string',
		'name' => 'string',
		'name_alias' => 'string',
		'email' => 'string',
		'phone' => 'string',
		'address' => 'string',
		'zip' => 'string',
		'town' => 'string',
		'country_id' => 'int',
		'country_code' => 'string',
		'tva_intra' => 'string',
		'ref_ext' => 'string',
		'client' => 'int',
		'fournisseur' => 'int',
		'code_client' => 'string',
		'datec' => 'date',
		'date_creation' => 'date',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const CONTACT_WHITELIST = [
		'id' => 'int',
		'lastname' => 'string',
		'firstname' => 'string',
		'email' => 'string',
		'phone_pro' => 'string',
		'phone_perso' => 'string',
		'phone_mobile' => 'string',
		'socid' => 'int',
		'ref_ext' => 'string',
		'datec' => 'date',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const RECURRING_INVOICE_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'title' => 'string',
		'socid' => 'int',
		'suspended' => 'int',
		'subtype' => 'int',
		'frequency' => 'int',
		'unit_frequency' => 'string',
		'date_when' => 'date',
		'date_last_gen' => 'date',
		'nb_gen_done' => 'int',
		'nb_gen_max' => 'int',
		'auto_validate' => 'int',
		'generate_pdf' => 'int',
		'usenewprice' => 'int',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'total_localtax1' => 'money',
		'total_localtax2' => 'money',
		'fk_project' => 'int',
		'cond_reglement_id' => 'int',
		'mode_reglement_id' => 'int',
		'date_lim_reglement' => 'date',
		'model_pdf' => 'string',
		'rule_for_lines_dates' => 'string',
		'multicurrency_code' => 'string',
		'multicurrency_tx' => 'float',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const RECURRING_INVOICE_LINE_WHITELIST = [
		'id' => 'int',
		'fk_product' => 'int',
		'label' => 'string',
		'desc' => 'string',
		'product_type' => 'int',
		'qty' => 'float',
		'subprice' => 'money',
		'remise_percent' => 'float',
		'tva_tx' => 'float',
		'localtax1_tx' => 'float',
		'localtax2_tx' => 'float',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'rang' => 'int',
		'info_bits' => 'int',
		'special_code' => 'int',
		'fk_parent_line' => 'int',
		'fk_unit' => 'int',
		'date_start_fill' => 'int',
		'date_end_fill' => 'int',
		'pa_ht' => 'money',
		'fk_fournprice' => 'int',
		'vat_src_code' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const ORDER_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'ref_client' => 'string',
		'ref_ext' => 'string',
		'socid' => 'int',
		'status' => 'int',
		'date_commande' => 'date',
		'date_validation' => 'date',
		'delivery_date' => 'date',
		'date_creation' => 'date',
		'date_modification' => 'date',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'total_localtax1' => 'money',
		'total_localtax2' => 'money',
		'fk_project' => 'int',
		'cond_reglement_id' => 'int',
		'mode_reglement_id' => 'int',
		'availability_id' => 'int',
		'demand_reason_id' => 'int',
		'fk_account' => 'int',
		'deposit_percent' => 'float',
		// note_private stays out: the input accepts it, no output surface may publish it.
		'note_public' => 'string',
		'model_pdf' => 'string',
		'fk_incoterms' => 'int',
		'location_incoterms' => 'string',
		'shipping_method_id' => 'int',
		'warehouse_id' => 'int',
		'fk_delivery_address' => 'int',
		'source' => 'int',
		'billed' => 'int',
		'multicurrency_code' => 'string',
		'multicurrency_tx' => 'float',
		'multicurrency_total_ht' => 'money',
		'multicurrency_total_tva' => 'money',
		'multicurrency_total_ttc' => 'money',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const ORDER_LINE_WHITELIST = [
		'id' => 'int',
		'fk_product' => 'int',
		'label' => 'string',
		'desc' => 'string',
		'product_type' => 'int',
		'qty' => 'float',
		'subprice' => 'money',
		'remise_percent' => 'float',
		'tva_tx' => 'float',
		'localtax1_tx' => 'float',
		'localtax2_tx' => 'float',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'rang' => 'int',
		'date_start' => 'date',
		'date_end' => 'date',
		'fk_parent_line' => 'int',
		'info_bits' => 'int',
		'special_code' => 'int',
		'fk_unit' => 'int',
		'vat_src_code' => 'string',
		'ref_ext' => 'string',
		'pa_ht' => 'money',
		'fk_fournprice' => 'int',
	];


	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const PROPOSAL_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'ref_client' => 'string',
		'ref_ext' => 'string',
		'socid' => 'int',
		'statut' => 'int',
		'status' => 'int',
		'date' => 'date',
		'fin_validite' => 'date',
		'date_validation' => 'date',
		'date_signature' => 'date',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'total_localtax1' => 'money',
		'total_localtax2' => 'money',
		'fk_project' => 'int',
		'cond_reglement_id' => 'int',
		'mode_reglement_id' => 'int',
		'demand_reason_id' => 'int',
		'availability_id' => 'int',
		'shipping_method_id' => 'int',
		'deposit_percent' => 'float',
		'fk_account' => 'int',
		'note_public' => 'string',
		'model_pdf' => 'string',
		'multicurrency_code' => 'string',
		'multicurrency_tx' => 'float',
		'multicurrency_total_ht' => 'money',
		'multicurrency_total_tva' => 'money',
		'multicurrency_total_ttc' => 'money',
		'import_key' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const PROPOSAL_LINE_WHITELIST = [
		'id' => 'int',
		'fk_propal' => 'int',
		'fk_parent_line' => 'int',
		'desc' => 'string',
		'label' => 'string',
		'fk_product' => 'int',
		'product_type' => 'int',
		'qty' => 'float',
		'tva_tx' => 'float',
		'vat_src_code' => 'string',
		'localtax1_tx' => 'float',
		'localtax2_tx' => 'float',
		'subprice' => 'money',
		'remise_percent' => 'float',
		'rang' => 'int',
		'fk_fournprice' => 'int',
		'pa_ht' => 'money',
		'special_code' => 'int',
		'info_bits' => 'int',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'date_start' => 'date',
		'date_end' => 'date',
		'fk_unit' => 'int',
		'ref_ext' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const PAYMENT_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'ref_ext' => 'string',
		'date' => 'date',
		'datepaye' => 'date',
		'amount' => 'money',
		// double(24,8) column: a decimal string keeps the stored precision
		// (KWD 3, CLF 4, BTC 8 minor digits). Breaking change from integer
		// minor units, shipped in 2.0.0 — see ADR 0012 and the CHANGELOG.
		'multicurrency_amount' => 'decimal',
		'num_payment' => 'string',
		'statut' => 'int',
		'status' => 'int',
		'fk_account' => 'int',
		'bank_line' => 'int',
		'paiementid' => 'int',
		'fk_paiement' => 'int',
		'paiementcode' => 'string',
		'type_code' => 'string',
		'type_label' => 'string',
		'ext_payment_id' => 'string',
		'ext_payment_site' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const PAYMENT_ALLOCATION_WHITELIST = [
		'invoice_id' => 'int',
		'amount' => 'money',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const PRODUCT_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'label' => 'string',
		'description' => 'string',
		'other' => 'string',
		'type' => 'int',
		'price' => 'money',
		'price_ttc' => 'money',
		'price_min' => 'money',
		'price_min_ttc' => 'money',
		'price_base_type' => 'string',
		'price_label' => 'string',
		'tva_tx' => 'float',
		'tva_npr' => 'int',
		'localtax1_tx' => 'float',
		'localtax2_tx' => 'float',
		'localtax1_type' => 'string',
		'localtax2_type' => 'string',
		'default_vat_code' => 'string',
		'status' => 'int',
		'status_buy' => 'int',
		'tosell' => 'int',
		'tobuy' => 'int',
		'finished' => 'int',
		'weight' => 'float',
		'weight_units' => 'int',
		'length' => 'float',
		'length_units' => 'int',
		'width' => 'float',
		'width_units' => 'int',
		'height' => 'float',
		'height_units' => 'int',
		'surface' => 'float',
		'surface_units' => 'int',
		'volume' => 'float',
		'volume_units' => 'int',
		'barcode' => 'string',
		'barcode_type' => 'string',
		'barcode_type_code' => 'string',
		'seuil_stock_alerte' => 'float',
		'desiredstock' => 'float',
		'accountancy_code_sell' => 'string',
		'accountancy_code_sell_intra' => 'string',
		'accountancy_code_sell_export' => 'string',
		'accountancy_code_buy' => 'string',
		'accountancy_code_buy_intra' => 'string',
		'accountancy_code_buy_export' => 'string',
		'duration_value' => 'int',
		'duration_unit' => 'string',
		'fk_default_workstation' => 'int',
		'customcode' => 'string',
		'url' => 'string',
		'fk_unit' => 'int',
		'date_creation' => 'date',
		'date_modification' => 'date',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const TAX_RATE_WHITELIST = [
		'id' => 'int',
		'code' => 'string',
		'taux' => 'float',
		'localtax1' => 'string',
		'localtax2' => 'string',
		'localtax1_type' => 'string',
		'localtax2_type' => 'string',
		'type_vat' => 'int',
		'use_default' => 'int',
		'note' => 'string',
		'active' => 'int',
		'fk_pays' => 'int',
		'recuperableonly' => 'int',
		'accountancy_code_sell' => 'string',
		'accountancy_code_buy' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const BUSINESS_EXPENSE_WHITELIST = [
		'id' => 'int',
		'label' => 'string',
		'category' => 'string',
		// Table stores minor units directly, no conversion needed.
		'amount' => 'minor',
		'date' => 'date',
		'project' => 'int',
		'notes' => 'string',
		'date_creation' => 'date',
		'date_modification' => 'date',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const EXPENSE_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'date_debut' => 'date',
		'date_fin' => 'date',
		'date_creation' => 'date',
		'date_modification' => 'date',
		'date_create' => 'date',
		'date_modif' => 'date',
		'date_valid' => 'date',
		'date_approve' => 'date',
		'date_refuse' => 'date',
		'date_cancel' => 'date',
		'fk_user_author' => 'int',
		'fk_user_creat' => 'int',
		'fk_user_valid' => 'int',
		'fk_user_approve' => 'int',
		'fk_user_refuse' => 'int',
		'fk_user_cancel' => 'int',
		'status' => 'int',
		'fk_statut' => 'int',
		'paid' => 'int',
		'fk_c_paiement' => 'int',
		'modepaymentid' => 'int',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'total_localtax1' => 'money',
		'total_localtax2' => 'money',
		'note_public' => 'string',
		'detail_refuse' => 'string',
		'detail_cancel' => 'string',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const EXPENSE_LINE_WHITELIST = [
		'id' => 'int',
		'fk_expensereport' => 'int',
		'fk_c_type_fees' => 'int',
		'fk_c_exp_tax_cat' => 'int',
		'fk_project' => 'int',
		'type' => 'int',
		'date' => 'date',
		'qty' => 'float',
		'value_unit' => 'money',
		'vatrate' => 'float',
		'comments' => 'string',
		'total_ht' => 'money',
		'total_tva' => 'money',
		'total_ttc' => 'money',
		'total_localtax1' => 'money',
		'total_localtax2' => 'money',
		'fk_ecm_files' => 'int',
	];

	/**
	 * Serialize an invoice business object.
	 *
	 * The thirdparty embed is an explicit argument, never a property sniff.
	 * Trigger objects often carry a populated thirdparty property, and reading
	 * it here would silently change webhook payload shapes.
	 *
	 * @param object      $invoice    Facture instance, or a stdClass mock with the same properties in tests
	 * @param object|null $thirdparty Societe to embed, null when include=thirdparty was not requested
	 * @return array<string,mixed> Cleaned resource, money in integer cents, dates in ISO 8601 UTC
	 */
	public function serializeInvoice(object $invoice, ?object $thirdparty = null): array
	{
		$result = $this->serializeWithWhitelist($invoice, self::INVOICE_WHITELIST);
		$result = $this->withStatusTwin($result);
		// Lines travel nested so a create response needs no read-back GET.
		if (isset($invoice->lines) && is_array($invoice->lines)) {
			$result['lines'] = [];
			foreach ($invoice->lines as $line) {
				$result['lines'][] = $this->serializeInvoiceLine($line);
			}
		}
		if ($thirdparty !== null) {
			$result['thirdparty'] = $this->serializeThirdparty($thirdparty);
		}
		// Embeds travel as dynamic properties set by the API class only when
		// requested. They stay here, in serializeInvoice, because the other
		// resources have no payments or credit notes to embed.
		if (isset($invoice->payments) && is_array($invoice->payments)) {
			$result['payments'] = $this->serializePaymentList($invoice->payments);
		}
		if (isset($invoice->creditnotes) && is_array($invoice->creditnotes)) {
			$result['creditnotes'] = $this->serializeInvoiceList($invoice->creditnotes);
		}
		return $result;
	}

	/**
	 * Serialize a list of invoice business objects.
	 *
	 * @param array<int,object>     $invoices         Facture instances or stdClass mocks
	 * @param array<int,object>     $thirdpartyBySocid Map of socid to Societe, embedded when provided
	 * @return array<int,array<string,mixed>> Cleaned resources, one per invoice
	 */
	public function serializeInvoiceList(array $invoices, array $thirdpartyBySocid = []): array
	{
		$result = [];
		foreach ($invoices as $invoice) {
			$thirdparty = null;
			if (isset($invoice->socid) && isset($thirdpartyBySocid[(int) $invoice->socid])) {
				$thirdparty = $thirdpartyBySocid[(int) $invoice->socid];
			}
			$result[] = $this->serializeInvoice($invoice, $thirdparty);
		}
		return $result;
	}

	/**
	 * Serialize an invoice line business object.
	 *
	 * @param object $line FactureLigne instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned line, money in integer cents, dates in ISO 8601 UTC
	 */
	public function serializeInvoiceLine(object $line): array
	{
		return $this->serializeWithWhitelist($line, self::INVOICE_LINE_WHITELIST);
	}

	/**
	 * Serialize a thirdparty business object.
	 *
	 * Societe declares no contacts property, so the contacts embed travels as
	 * an explicit argument. A dynamic property would be deprecated in PHP 8.2.
	 *
	 * @param object             $thirdparty Societe instance, or a stdClass mock with the same properties in tests
	 * @param array<int,object>|null $contacts Contact instances to embed, null when not requested
	 * @return array<string,mixed> Cleaned resource, dates in ISO 8601 UTC
	 */
	public function serializeThirdparty(object $thirdparty, ?array $contacts = null): array
	{
		$result = $this->serializeWithWhitelist($thirdparty, self::THIRDPARTY_WHITELIST);
		if ($contacts !== null) {
			$result['contacts'] = [];
			foreach ($contacts as $contact) {
				$result['contacts'][] = $this->serializeContact($contact);
			}
		}
		return $result;
	}

	/**
	 * Serialize a list of thirdparty business objects.
	 *
	 * @param array<int,object> $thirdparties Societe instances or stdClass mocks
	 * @return array<int,array<string,mixed>> Cleaned resources, one per thirdparty
	 */
	public function serializeThirdpartyList(array $thirdparties): array
	{
		$result = [];
		foreach ($thirdparties as $thirdparty) {
			$result[] = $this->serializeThirdparty($thirdparty);
		}
		return $result;
	}

	/**
	 * Serialize a contact business object.
	 *
	 * @param object $contact Contact instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned resource, dates in ISO 8601 UTC
	 */
	public function serializeContact(object $contact): array
	{
		return $this->serializeWithWhitelist($contact, self::CONTACT_WHITELIST);
	}

	/**
	 * Serialize a list of contact business objects.
	 *
	 * @param array<int,object> $contacts Contact instances or stdClass mocks
	 * @return array<int,array<string,mixed>> Cleaned resources, one per contact
	 */
	public function serializeContactList(array $contacts): array
	{
		$result = [];
		foreach ($contacts as $contact) {
			$result[] = $this->serializeContact($contact);
		}
		return $result;
	}

	/**
	 * Serialize a recurring invoice business object.
	 *
	 * The property names are the ones FactureRec::fetch exposes, so the
	 * whitelist reads title where the table column is named titre.
	 *
	 * @param object $recurringInvoice FactureRec instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned resource, money in integer cents, dates in ISO 8601 UTC
	 */
	public function serializeRecurringInvoice(object $recurringInvoice): array
	{
		$result = $this->serializeWithWhitelist($recurringInvoice, self::RECURRING_INVOICE_WHITELIST);
		// Lines travel nested so a get-one response needs no read-back GET.
		if (isset($recurringInvoice->lines) && is_array($recurringInvoice->lines)) {
			$result['lines'] = [];
			foreach ($recurringInvoice->lines as $line) {
				$result['lines'][] = $this->serializeRecurringInvoiceLine($line);
			}
		}
		return $result;
	}

	/**
	 * Serialize a list of recurring invoice business objects.
	 *
	 * @param array<int,object> $recurringInvoices FactureRec instances or stdClass mocks
	 * @return array<int,array<string,mixed>> Cleaned resources, one per recurring invoice
	 */
	public function serializeRecurringInvoiceList(array $recurringInvoices): array
	{
		$result = [];
		foreach ($recurringInvoices as $recurringInvoice) {
			$result[] = $this->serializeRecurringInvoice($recurringInvoice);
		}
		return $result;
	}

	/**
	 * Serialize a recurring invoice line business object.
	 *
	 * FactureLigneRec carries date_start_fill and date_end_fill flags instead
	 * of the invoice line date_start and date_end, so the line whitelist is
	 * its own and not a reuse of the invoice one.
	 *
	 * @param object $line FactureLigneRec instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned line, money in integer cents, dates in ISO 8601 UTC
	 */
	public function serializeRecurringInvoiceLine(object $line): array
	{
		return $this->serializeWithWhitelist($line, self::RECURRING_INVOICE_LINE_WHITELIST);
	}

	/**
	 * Serialize an order business object.
	 *
	 * The property names are the ones Commande::fetch exposes, so the
	 * whitelist reads status where the table column is named fk_statut and
	 * delivery_date where the column is named date_livraison.
	 *
	 * @param object      $order      Commande instance, or a stdClass mock with the same properties in tests
	 * @param object|null $thirdparty Societe to embed, null when include=thirdparty was not requested
	 * @return array<string,mixed> Cleaned resource, money in integer cents, dates in ISO 8601 UTC
	 */
	public function serializeOrder(object $order, ?object $thirdparty = null): array
	{
		$result = $this->serializeWithWhitelist($order, self::ORDER_WHITELIST);
		// Lines travel nested so a create response needs no read-back GET.
		if (isset($order->lines) && is_array($order->lines)) {
			$result['lines'] = [];
			foreach ($order->lines as $line) {
				$result['lines'][] = $this->serializeOrderLine($line);
			}
		}
		if ($thirdparty !== null) {
			$result['thirdparty'] = $this->serializeThirdparty($thirdparty);
		}
		return $result;
	}

	/**
	 * Serialize a list of order business objects.
	 *
	 * @param array<int,object> $orders           Commande instances or stdClass mocks
	 * @param array<int,object> $thirdpartyBySocid Map of socid to Societe, embedded when provided
	 * @return array<int,array<string,mixed>> Cleaned resources, one per order
	 */
	public function serializeOrderList(array $orders, array $thirdpartyBySocid = []): array
	{
		$result = [];
		foreach ($orders as $order) {
			$thirdparty = null;
			if (isset($order->socid) && isset($thirdpartyBySocid[(int) $order->socid])) {
				$thirdparty = $thirdpartyBySocid[(int) $order->socid];
			}
			$result[] = $this->serializeOrder($order, $thirdparty);
		}
		return $result;
	}

	/**
	 * Serialize an order line business object.
	 *
	 * @param object $line OrderLine instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned line, money in integer cents, dates in ISO 8601 UTC
	 */
	public function serializeOrderLine(object $line): array
	{
		return $this->serializeWithWhitelist($line, self::ORDER_LINE_WHITELIST);
	}


	/**
	 * Serialize a proposal business object.
	 *
	 * @param object      $proposal   Propal instance or stdClass mock
	 * @param object|null $thirdparty Societe to embed, null when not requested
	 * @return array<string,mixed> Cleaned resource
	 */
	public function serializeProposal(object $proposal, ?object $thirdparty = null): array
	{
		$result = $this->serializeWithWhitelist($proposal, self::PROPOSAL_WHITELIST);
		if (isset($proposal->lines) && is_array($proposal->lines)) {
			$result['lines'] = [];
			foreach ($proposal->lines as $line) {
				$result['lines'][] = $this->serializeProposalLine($line);
			}
		}
		if ($thirdparty !== null) {
			$result['thirdparty'] = $this->serializeThirdparty($thirdparty);
		}
		return $result;
	}

	/**
	 * @param array<int,object> $proposals Propal instances or stdClass mocks
	 * @param array<int,object> $thirdpartyBySocid Map of socid to Societe
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeProposalList(array $proposals, array $thirdpartyBySocid = []): array
	{
		$result = [];
		foreach ($proposals as $proposal) {
			$thirdparty = null;
			if (isset($proposal->socid) && isset($thirdpartyBySocid[(int) $proposal->socid])) {
				$thirdparty = $thirdpartyBySocid[(int) $proposal->socid];
			}
			$result[] = $this->serializeProposal($proposal, $thirdparty);
		}
		return $result;
	}

	/**
	 * @param object $line PropaleLigne instance or stdClass mock
	 * @return array<string,mixed>
	 */
	public function serializeProposalLine(object $line): array
	{
		return $this->serializeWithWhitelist($line, self::PROPOSAL_LINE_WHITELIST);
	}

	/**
	 * Serialize a payment business object.
	 *
	 * @param object      $payment  Paiement instance or stdClass mock
	 * @param object|null $invoice  Facture to embed, null when not requested
	 * @param object|null $thirdparty Societe to embed, null when not requested
	 * @return array<string,mixed>
	 */
	public function serializePayment(object $payment, ?object $invoice = null, ?object $thirdparty = null): array
	{
		$result = $this->serializeWithWhitelist($payment, self::PAYMENT_WHITELIST);
		$result = $this->withStatusTwin($result);
		// Allocations travel as a dynamic property set by the API class and
		// the webhook enqueue, the same way the invoice embeds do. A split
		// payment is only reconcilable when each invoice share is visible.
		if (isset($payment->allocations) && is_array($payment->allocations)) {
			$result['allocations'] = [];
			foreach ($payment->allocations as $allocation) {
				$result['allocations'][] = $this->serializeWithWhitelist($allocation, self::PAYMENT_ALLOCATION_WHITELIST);
			}
		}
		if ($invoice !== null) {
			$result['invoice'] = $this->serializeInvoice($invoice);
		}
		if ($thirdparty !== null) {
			$result['thirdparty'] = $this->serializeThirdparty($thirdparty);
		}
		return $result;
	}

	/**
	 * Publish the numeric status twin of Dolibarr's statut.
	 *
	 * Facture::fetch sets both properties, but Paiement only sets statut and
	 * the whitelist skips absent properties. The twin keeps every invoice,
	 * credit note and payment on the consumer contract's status vocabulary.
	 *
	 * @param array<string,mixed> $result Whitelisted payload
	 * @return array<string,mixed>
	 */
	private function withStatusTwin(array $result): array
	{
		if (!array_key_exists('status', $result) && array_key_exists('statut', $result)) {
			$result['status'] = $result['statut'];
		}

		return $result;
	}

	/**
	 * @param array<int,object> $payments Paiement instances or stdClass mocks
	 * @return array<int,array<string,mixed>>
	 */
	public function serializePaymentList(array $payments): array
	{
		$result = [];
		foreach ($payments as $payment) {
			$result[] = $this->serializePayment($payment);
		}
		return $result;
	}

	/**
	 * Serialize a product business object.
	 *
	 * @param object $product Product instance or stdClass mock
	 * @param array<int,object>|null $categories Category rows to embed, null when not requested
	 * @param array<string,mixed>|null $stock Stock summary to embed, null when not requested
	 * @return array<string,mixed>
	 */
	public function serializeProduct(object $product, ?array $categories = null, ?array $stock = null): array
	{
		$result = $this->serializeWithWhitelist($product, self::PRODUCT_WHITELIST);
		if ($categories !== null) {
			$result['categories'] = [];
			foreach ($categories as $category) {
				$result['categories'][] = $this->serializeWithWhitelist($category, [
					'id' => 'int',
					'label' => 'string',
					'ref_ext' => 'string',
					'type' => 'string',
				]);
			}
		}
		if ($stock !== null) {
			$result['stock'] = $stock;
		}
		return $result;
	}

	/**
	 * @param array<int,object> $products Product instances or stdClass mocks
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeProductList(array $products): array
	{
		$result = [];
		foreach ($products as $product) {
			$result[] = $this->serializeProduct($product);
		}
		return $result;
	}

	/**
	 * @param object $taxRate Tax rate row object
	 * @return array<string,mixed>
	 */
	public function serializeTaxRate(object $taxRate): array
	{
		return $this->serializeWithWhitelist($taxRate, self::TAX_RATE_WHITELIST);
	}

	/**
	 * @param array<int,object> $taxRates Tax rate row objects
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeTaxRateList(array $taxRates): array
	{
		$result = [];
		foreach ($taxRates as $taxRate) {
			$result[] = $this->serializeTaxRate($taxRate);
		}
		return $result;
	}

	/**
	 * Serialize a business expense row.
	 *
	 * @param object $expense Business expense row object
	 * @return array<string,mixed>
	 */
	public function serializeBusinessExpense(object $expense): array
	{
		return $this->serializeWithWhitelist($expense, self::BUSINESS_EXPENSE_WHITELIST);
	}

	/**
	 * @param array<int,object> $expenses Business expense row objects
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeBusinessExpenseList(array $expenses): array
	{
		$result = [];
		foreach ($expenses as $expense) {
			$result[] = $this->serializeBusinessExpense($expense);
		}
		return $result;
	}

	/**
	 * Serialize an expense report business object.
	 *
	 * @param object $expense ExpenseReport instance or stdClass mock
	 * @return array<string,mixed>
	 */
	public function serializeExpense(object $expense, ?object $thirdparty = null): array
	{
		$result = $this->serializeWithWhitelist($expense, self::EXPENSE_WHITELIST);
		if (isset($expense->lines) && is_array($expense->lines)) {
			$result['lines'] = [];
			foreach ($expense->lines as $line) {
				$result['lines'][] = $this->serializeExpenseLine($line);
			}
		}
		if ($thirdparty !== null) {
			$result['thirdparty'] = $this->serializeThirdparty($thirdparty);
		}
		return $result;
	}

	/**
	 * @param array<int,object> $expenses ExpenseReport instances or stdClass mocks
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeExpenseList(array $expenses): array
	{
		$result = [];
		foreach ($expenses as $expense) {
			$result[] = $this->serializeExpense($expense);
		}
		return $result;
	}

	/**
	 * @param object $line ExpenseReportLine instance or stdClass mock
	 * @return array<string,mixed>
	 */
	public function serializeExpenseLine(object $line): array
	{
		$result = $this->serializeWithWhitelist($line, self::EXPENSE_LINE_WHITELIST);
		if (!isset($result['id']) && isset($line->rowid)) {
			$result = array('id' => (int) $line->rowid) + $result;
		}
		return $result;
	}

	/**
	 * @var array<string,string> Journal entry whitelist
	 */
	private const JOURNAL_ENTRY_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'piece_num' => 'int',
		'doc_date' => 'day',
		'doc_date_hour' => 'date',
		'doc_type' => 'string',
		'doc_ref' => 'string',
		'fk_doc' => 'int',
		'fk_docdet' => 'int',
		'thirdparty_code' => 'string',
		'subledger_account' => 'string',
		'subledger_label' => 'string',
		'numero_compte' => 'string',
		'label_compte' => 'string',
		'label_operation' => 'string',
		'debit' => 'money',
		'credit' => 'money',
		'montant' => 'money',
		'sens' => 'string',
		'multicurrency_amount' => 'decimal',
		'multicurrency_code' => 'string',
		'matching_general' => 'int',
		'lettering_code' => 'string',
		'date_lettering' => 'date',
		'date_lim_reglement' => 'date',
		'fk_user_author' => 'int',
		'fk_user_modif' => 'int',
		'date_creation' => 'date',
		'fk_user' => 'int',
		'code_journal' => 'string',
		'journal_label' => 'string',
		'date_validated' => 'date',
		'date_export' => 'date',
		'import_key' => 'string',
	];

	/**
	 * @var array<string,string> Chart of accounts whitelist
	 */
	private const ACCOUNT_WHITELIST = [
		'id' => 'int',
		'datec' => 'date',
		'fk_pcg_version' => 'string',
		'pcg_type' => 'string',
		'account_number' => 'string',
		'account_parent' => 'int',
		'label' => 'string',
		'labelshort' => 'string',
		'fk_accounting_category' => 'int',
		'fk_user_author' => 'int',
		'fk_user_modif' => 'int',
		'active' => 'int',
		'centralized' => 'int',
		'reconcilable' => 'int',
		'import_key' => 'string',
	];

	/**
	 * @var array<string,string> Account balance whitelist, values already in minor units
	 */
	private const ACCOUNT_BALANCE_WHITELIST = [
		'account_id' => 'int',
		'account_number' => 'string',
		'label' => 'string',
		'date_from' => 'day',
		'date_to' => 'day',
		'debit' => 'minor',
		'credit' => 'minor',
		'balance' => 'minor',
	];

	/**
	 * @var array<string,string> Trial balance row whitelist, values already in minor units
	 */
	private const TRIAL_BALANCE_ROW_WHITELIST = [
		'account_number' => 'string',
		'label' => 'string',
		'debit' => 'minor',
		'credit' => 'minor',
		'balance' => 'minor',
	];

	/**
	 * @var array<string,string> Bank transaction line whitelist
	 *
	 * Limited to the properties core AccountLine::fetch() actually loads
	 * (account.class.php). Keys outside that set would emit silent nulls in
	 * webhook payloads. Note: property bank_chq carries the SQL column banque.
	 */
	private const BANK_LINE_WHITELIST = [
		'id' => 'int',
		'datec' => 'date',
		'dateo' => 'date',
		'datev' => 'date',
		'amount' => 'money',
		'label' => 'string',
		'fk_account' => 'int',
		'fk_user_author' => 'int',
		'fk_user_rappro' => 'int',
		'fk_type' => 'string',
		'num_releve' => 'string',
		'num_chq' => 'string',
		'rappro' => 'int',
		'fk_bordereau' => 'int',
		'emetteur' => 'string',
		'bank_chq' => 'string',
	];

	/**
	 * Format a decimal value as a plain string with up to 8 fractional digits.
	 *
	 * A fixed minor-unit integer cannot represent multicurrency amounts:
	 * KWD has 3 minor digits, CLF 4 and BTC 8. The column is double(24,8),
	 * so the string carries the stored precision instead of rounding it away.
	 *
	 * @param mixed $value Major-unit decimal value
	 * @return string Decimal string without trailing zeros
	 */
	private static function toDecimalString(mixed $value): string
	{
		$formatted = number_format((float) $value, 8, '.', '');
		$formatted = rtrim(rtrim($formatted, '0'), '.');
		if ($formatted === '' || $formatted === '-0') {
			return '0';
		}
		return $formatted;
	}

	/**
	 * Convert a major-unit money value to integer minor units.
	 *
	 * One conversion formula serves the serializer and SQL aggregate readers.
	 * number_format rounds the decimal string, avoiding float multiplication
	 * that drops half cents beyond float precision.
	 *
	 * @param mixed $value Major-unit amount or null
	 * @return int Integer minor units
	 */
	public static function toMinorUnits(mixed $value): int
	{
		if ($value === null || $value === '') {
			return 0;
		}
		return (int) str_replace('.', '', number_format((float) $value, 2, '.', ''));
	}

	/**
	 * Serialize a journal entry row.
	 *
	 * @param object $entry Row with id alias
	 * @return array<string,mixed>
	 */
	public function serializeJournalEntry(object $entry): array
	{
		return $this->serializeWithWhitelist($entry, self::JOURNAL_ENTRY_WHITELIST);
	}

	/**
	 * @param array<int,object> $entries Journal entry rows
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeJournalEntryList(array $entries): array
	{
		$result = array();
		foreach ($entries as $entry) {
			$result[] = $this->serializeJournalEntry($entry);
		}
		return $result;
	}

	/**
	 * Serialize a chart of accounts row.
	 *
	 * @param object $account Account row
	 * @return array<string,mixed>
	 */
	public function serializeAccount(object $account): array
	{
		return $this->serializeWithWhitelist($account, self::ACCOUNT_WHITELIST);
	}

	/**
	 * @param array<int,object> $accounts Account rows
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeAccountList(array $accounts): array
	{
		$result = array();
		foreach ($accounts as $account) {
			$result[] = $this->serializeAccount($account);
		}
		return $result;
	}

	/**
	 * Serialize a computed account balance.
	 *
	 * @param object $balance Balance row with minor-unit totals
	 * @return array<string,mixed>
	 */
	public function serializeAccountBalance(object $balance): array
	{
		return $this->serializeWithWhitelist($balance, self::ACCOUNT_BALANCE_WHITELIST);
	}

	/**
	 * Serialize one trial balance row.
	 *
	 * @param object $row Row with minor-unit totals
	 * @return array<string,mixed>
	 */
	public function serializeTrialBalanceRow(object $row): array
	{
		return $this->serializeWithWhitelist($row, self::TRIAL_BALANCE_ROW_WHITELIST);
	}

	/**
	 * @param array<int,object> $rows Trial balance rows
	 * @return array<int,array<string,mixed>>
	 */
	public function serializeTrialBalanceList(array $rows): array
	{
		$result = array();
		foreach ($rows as $row) {
			$result[] = $this->serializeTrialBalanceRow($row);
		}
		return $result;
	}

	/**
	 * Serialize a bank transaction line.
	 *
	 * @param object $line AccountLine instance or stdClass mock
	 * @return array<string,mixed>
	 */
	public function serializeBankLine(object $line): array
	{
		return $this->serializeWithWhitelist($line, self::BANK_LINE_WHITELIST);
	}

	/**
	 * Build the output array from a whitelist.
	 *
	 * @param object $source Business object or mock
	 * @param array<string,string> $whitelist Map of source property to conversion type
	 * @return array<string,mixed>
	 */
	private function serializeWithWhitelist(object $source, array $whitelist): array
	{
		$result = [];
		// get_object_vars reads the public surface only, so a private property
		// sharing a whitelist name is skipped instead of fataling on access.
		$vars = get_object_vars($source);
		foreach ($whitelist as $property => $type) {
			// Absent properties are omitted. Inventing keys would break strict consumers.
			if (!array_key_exists($property, $vars)) {
				continue;
			}
			$result[$property] = $this->convert($vars[$property], $type);
		}
		return $result;
	}

	/**
	 * Convert one property value according to its whitelist type.
	 *
	 * @param mixed $value Raw property value
	 * @param string $type Conversion type: int, string, float, date, money
	 * @return mixed
	 */
	private function convert(mixed $value, string $type): mixed
	{
		if ($value === null) {
			return null;
		}
		if ($value === '' && $type !== 'string') {
			// An empty string on a typed field usually hides a typo. On a string
			// field it is a value, so it survives the conversion.
			return null;
		}
		return match ($type) {
			'int' => (int) $value,
			'string' => (string) $value,
			'float' => (float) $value,
			'date' => RestplusDateNormalizer::toIso8601($value),
			// DATE columns have no time. A midnight-UTC instant reads as the
			// previous calendar day for consumers behind UTC.
			'day' => RestplusDateNormalizer::toDateOnly($value),
			'decimal' => self::toDecimalString($value),
			// round($v * 100) drops half cents once the product exceeds the float
			// precision. number_format rounds the decimal string instead.
			'money' => self::toMinorUnits($value),
			// Already stored in minor units (module-owned tables).
			'minor' => (int) $value,
		};
	}
}
