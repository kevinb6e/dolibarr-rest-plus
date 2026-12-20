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
	 */
	private const THIRDPARTY_WHITELIST = [
		'id' => 'int',
		'nom' => 'string',
		'name_alias' => 'string',
		'email' => 'string',
		'phone' => 'string',
		'client' => 'int',
		'fournisseur' => 'int',
		'datec' => 'date',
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
			// round($v * 100) drops half cents once the product exceeds the float
			// precision. number_format rounds the decimal string instead.
			'money' => (int) str_replace('.', '', number_format((float) $value, 2, '.', '')),
		};
	}
}
