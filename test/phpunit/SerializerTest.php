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

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for RestplusSerializer.
 *
 * No database. No Dolibarr. Business objects are replaced by stdClass mocks
 * carrying the same property names, so the whitelist is tested against realistic shapes.
 */
final class SerializerTest extends TestCase
{
	private RestplusSerializer $serializer;

	protected function setUp(): void
	{
		$this->serializer = new RestplusSerializer();
	}

	/**
	 * Build a stdClass mock with the given properties.
	 *
	 * @param array<string,mixed> $properties
	 */
	private function mock(array $properties): stdClass
	{
		$object = new stdClass();
		foreach ($properties as $name => $value) {
			$object->$name = $value;
		}
		return $object;
	}

	public function testInvoiceOutputContainsOnlyWhitelistedFields(): void
	{
		$invoice = $this->mock([
			'id' => 42,
			'ref' => 'FA2612-0042',
			'ref_ext' => 'EXT-42',
			'socid' => 7,
			'statut' => 1,
			'date' => '2026-12-20 14:30:00',
			'date_lim_reglement' => '2027-01-19 14:30:00',
			'total_ht' => 1000.0,
			'total_tva' => 200.0,
			'total_ttc' => 1200.0,
			// Internal Dolibarr properties. None of these may ever appear in the output.
			'db' => new stdClass(),
			'error' => 'DB_ERROR',
			'errors' => ['first', 'second'],
			'lastquery' => 'SELECT * FROM llx_facture',
			'context' => ['inventory' => 1],
			'internal_note' => 'secret',
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame(
			['id', 'ref', 'ref_ext', 'socid', 'statut', 'date', 'date_lim_reglement', 'total_ht', 'total_tva', 'total_ttc', 'status'],
			array_keys($out)
		);
		foreach (['db', 'error', 'errors', 'lastquery', 'context', 'internal_note'] as $leaked) {
			$this->assertArrayNotHasKey($leaked, $out);
		}
	}

	public function testInvoiceExposesStatusTwinFromStatut(): void
	{
		// Dolibarr's Facture::fetch sets both statut and the deprecated status
		// twin, but a mock or a path that only carries statut must still publish
		// the consumer contract's numeric status.
		$out = $this->serializer->serializeInvoice($this->mock(['id' => 42, 'statut' => 1]));

		$this->assertSame(1, $out['statut']);
		$this->assertSame(1, $out['status']);
	}

	public function testCreditNoteExposesStatusTwin(): void
	{
		$creditNote = $this->mock(['id' => 43, 'type' => 2, 'statut' => 0]);

		$out = $this->serializer->serializeInvoice($creditNote);

		$this->assertSame(2, $out['type']);
		$this->assertSame(0, $out['statut']);
		$this->assertSame(0, $out['status']);
	}

	public function testInvoiceEmbedsExposeStatusTwin(): void
	{
		$invoice = $this->mock(['id' => 42, 'statut' => 1]);
		$invoice->payments = [$this->mock(['id' => 5, 'amount' => 400, 'statut' => 1])];
		$invoice->creditnotes = [$this->mock(['id' => 43, 'type' => 2, 'statut' => 2])];

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame(1, $out['status']);
		$this->assertSame(1, $out['payments'][0]['statut']);
		$this->assertSame(1, $out['payments'][0]['status']);
		$this->assertSame(2, $out['creditnotes'][0]['statut']);
		$this->assertSame(2, $out['creditnotes'][0]['status']);
	}

	public function testInvoiceDatesAreIso8601Utc(): void
	{
		$invoice = $this->mock([
			'id' => 42,
			'date' => '2026-12-20 14:30:00',
			'date_lim_reglement' => 1797777000,
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame('2026-12-20T14:30:00Z', $out['date']);
		$this->assertSame('2026-12-20T14:30:00Z', $out['date_lim_reglement']);
	}

	public function testInvoiceDatesNormalizeOffsetsToUtc(): void
	{
		$invoice = $this->mock([
			'id' => 42,
			'date' => '2026-12-20T15:30:00+01:00',
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame('2026-12-20T14:30:00Z', $out['date']);
	}

	public function testInvoiceMoneyIsIntegerCents(): void
	{
		$invoice = $this->mock([
			'id' => 42,
			'total_ht' => 1234.56,
			'total_tva' => '200.5',
			'total_ttc' => 1435.06,
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		// assertSame checks the type. A float here would break consumers doing integer arithmetic.
		$this->assertSame(123456, $out['total_ht']);
		// The business property is total_tva. A whitelist entry named total_vat would drop the VAT total silently.
		$this->assertSame(20050, $out['total_tva']);
		$this->assertSame(143506, $out['total_ttc']);
	}

	public function testInvoiceNullAndEmptyValuesStayNull(): void
	{
		$invoice = $this->mock([
			'id' => 42,
			'ref' => null,
			'date' => '',
			'date_lim_reglement' => null,
			'total_ht' => null,
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertNull($out['ref']);
		$this->assertNull($out['date']);
		$this->assertNull($out['date_lim_reglement']);
		$this->assertNull($out['total_ht']);
	}

	public function testMissingPropertiesAreOmitted(): void
	{
		// A specimen object may not carry every property. Inventing keys would break strict consumers.
		$invoice = $this->mock(['id' => 42, 'ref' => 'FA2612-0042']);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame(['id', 'ref'], array_keys($out));
	}

	public function testThirdpartyOutputShape(): void
	{
		$thirdparty = $this->mock([
			'id' => 7,
			'nom' => 'ACME Corp',
			'name_alias' => 'ACME',
			'email' => 'contact@acme.example',
			'phone' => '+33100000000',
			'client' => 1,
			'fournisseur' => 0,
			'datec' => '2026-01-05 10:00:00',
			'db' => new stdClass(),
			'properties' => ['internal'],
		]);

		$out = $this->serializer->serializeThirdparty($thirdparty);

		$this->assertSame(
			['id', 'nom', 'name_alias', 'email', 'phone', 'client', 'fournisseur', 'datec'],
			array_keys($out)
		);
		$this->assertSame(7, $out['id']);
		$this->assertSame('ACME Corp', $out['nom']);
		$this->assertSame(1, $out['client']);
		$this->assertSame(0, $out['fournisseur']);
		$this->assertSame('2026-01-05T10:00:00Z', $out['datec']);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertArrayNotHasKey('properties', $out);
	}

	public function testContactOutputShape(): void
	{
		$contact = $this->mock([
			'id' => 11,
			'lastname' => 'Doe',
			'firstname' => 'Jane',
			'email' => 'jane@acme.example',
			'phone_pro' => '+33100000001',
			'phone_perso' => null,
			'phone_mobile' => '+33600000001',
			'socid' => 7,
			'ref_ext' => 'EXT-42',
			'datec' => 1767607200,
			'db' => new stdClass(),
			'note_private' => 'internal',
		]);

		$out = $this->serializer->serializeContact($contact);

		$this->assertSame(
			['id', 'lastname', 'firstname', 'email', 'phone_pro', 'phone_perso', 'phone_mobile', 'socid', 'ref_ext', 'datec'],
			array_keys($out)
		);
		$this->assertSame('Doe', $out['lastname']);
		$this->assertSame(7, $out['socid']);
		$this->assertSame('EXT-42', $out['ref_ext']);
		$this->assertNull($out['phone_perso']);
		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', 1767607200), $out['datec']);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertArrayNotHasKey('note_private', $out);
	}

	public function testInternalPropertiesNeverLeakOnAnyResource(): void
	{
		// One whitelist per resource. A leak on any surface is a breaking bug for consumers.
		$internal = [
			'db' => new stdClass(),
			'conf' => new stdClass(),
			'user' => new stdClass(),
			'errors' => ['x'],
			'lastquery' => 'SELECT 1',
			'result' => new stdClass(),
		];
		$invoice = $this->mock(array_merge(['id' => 1, 'ref' => 'FA1'], $internal));
		$thirdparty = $this->mock(array_merge(['id' => 2, 'nom' => 'ACME'], $internal));
		$contact = $this->mock(array_merge(['id' => 3, 'lastname' => 'Doe'], $internal));

		foreach ([
			$this->serializer->serializeInvoice($invoice),
			$this->serializer->serializeThirdparty($thirdparty),
			$this->serializer->serializeContact($contact),
		] as $out) {
			foreach (array_keys($internal) as $leaked) {
				$this->assertArrayNotHasKey($leaked, $out);
			}
		}
	}

	public function testInvoiceLinesAreSerializedNested(): void
	{
		// The create response carries its lines, so the consumer never needs a read-back GET.
		$invoice = $this->mock([
			'id' => 42,
			'ref' => 'FA2612-0042',
			'total_tva' => 4.0,
			'lines' => [
				$this->mock([
					'id' => 1,
					'fk_product' => 5,
					'desc' => 'Line one',
					'qty' => 2.0,
					'subprice' => 10.0,
					'tva_tx' => 20.0,
					'total_ht' => 20.0,
					'total_tva' => 4.0,
					'total_ttc' => 24.0,
					'rang' => 1,
					'db' => new stdClass(),
					'error' => 'DB_ERROR',
				]),
			],
			'db' => new stdClass(),
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertArrayHasKey('lines', $out);
		$this->assertCount(1, $out['lines']);
		$line = $out['lines'][0];
		$this->assertSame(1, $line['id']);
		$this->assertSame(5, $line['fk_product']);
		$this->assertSame('Line one', $line['desc']);
		$this->assertSame(2.0, $line['qty']);
		$this->assertSame(1000, $line['subprice']);
		$this->assertSame(2000, $line['total_ht']);
		$this->assertSame(400, $line['total_tva']);
		$this->assertSame(2400, $line['total_ttc']);
		$this->assertSame(1, $line['rang']);
		$this->assertArrayNotHasKey('db', $line);
		$this->assertArrayNotHasKey('error', $line);
		$this->assertArrayNotHasKey('db', $out);
	}

	public function testSerializeInvoiceLineOmitsMissingProperties(): void
	{
		$line = $this->mock(['id' => 7, 'desc' => 'Only desc']);

		$out = $this->serializer->serializeInvoiceLine($line);

		$this->assertSame(['id', 'desc'], array_keys($out));
	}

	public function testSerializeInvoiceExposesLastMainDoc(): void
	{
		// Facture::fetch loads the persisted last_main_doc column, so a consumer
		// mirroring documents reads the last generated file without calling build.
		$invoice = $this->mock([
			'id' => 42,
			'last_main_doc' => 'facture/FA2412-0001/FA2412-0001.pdf',
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame('facture/FA2412-0001/FA2412-0001.pdf', $out['last_main_doc']);
	}

	public function testSerializeInvoiceOmitsLastMainDocWhenPropertyAbsent(): void
	{
		$invoice = $this->mock(['id' => 42]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertArrayNotHasKey('last_main_doc', $out);
	}

	public function testInvoiceWithoutLinesHasNoLinesKey(): void
	{
		// An absent lines property must not invent an empty key. Strict consumers read key presence.
		$out = $this->serializer->serializeInvoice($this->mock(['id' => 1, 'ref' => 'FA1']));

		$this->assertArrayNotHasKey('lines', $out);
	}

	public function testSerializeInvoiceListSerializesEachInvoice(): void
	{
		$invoices = [
			$this->mock(['id' => 1, 'ref' => 'FA1', 'total_ttc' => 10.0]),
			$this->mock(['id' => 2, 'ref' => 'FA2', 'total_ttc' => 20.0]),
		];

		$out = $this->serializer->serializeInvoiceList($invoices);

		$this->assertCount(2, $out);
		$this->assertSame(1, $out[0]['id']);
		$this->assertSame(1000, $out[0]['total_ttc']);
		$this->assertSame(2, $out[1]['id']);
		$this->assertSame(2000, $out[1]['total_ttc']);
	}

	public function testSerializeInvoiceListKeepsEmbeddedThirdparty(): void
	{
		// The list endpoint embeds on demand, so the list serializer must not drop it.
		$invoice = $this->mock(['id' => 1, 'ref' => 'FA1', 'socid' => 7]);
		$thirdparty = $this->mock(['id' => 7, 'nom' => 'ACME Corp']);

		$out = $this->serializer->serializeInvoiceList([$invoice], [7 => $thirdparty]);

		$this->assertSame('ACME Corp', $out[0]['thirdparty']['nom']);
	}

	public function testSerializeInvoiceListWithoutMapEmbedsNothing(): void
	{
		$invoice = $this->mock(['id' => 1, 'ref' => 'FA1', 'socid' => 7]);

		$out = $this->serializer->serializeInvoiceList([$invoice]);

		$this->assertArrayNotHasKey('thirdparty', $out[0]);
	}

	public function testSerializeThirdpartyListSerializesEachThirdparty(): void
	{
		$thirdparties = [
			$this->mock(['id' => 7, 'nom' => 'ACME Corp']),
			$this->mock(['id' => 8, 'nom' => 'Globex']),
		];

		$out = $this->serializer->serializeThirdpartyList($thirdparties);

		$this->assertCount(2, $out);
		$this->assertSame(7, $out[0]['id']);
		$this->assertSame('Globex', $out[1]['nom']);
	}

	public function testInvoiceEmbedsThirdpartyOnlyWhenPassedExplicitly(): void
	{
		// Trigger objects often carry a populated thirdparty property. Reading it
		// here would silently change webhook payload shapes, so the embed is an
		// explicit argument only.
		$invoice = $this->mock(['id' => 1, 'ref' => 'FA1']);
		$invoice->thirdparty = $this->mock(['id' => 7, 'nom' => 'ACME Corp']);
		$this->assertArrayNotHasKey('thirdparty', $this->serializer->serializeInvoice($invoice));

		$thirdparty = $this->mock(['id' => 7, 'nom' => 'ACME Corp', 'db' => new stdClass()]);
		$out = $this->serializer->serializeInvoice($invoice, $thirdparty);

		$this->assertSame(7, $out['thirdparty']['id']);
		$this->assertSame('ACME Corp', $out['thirdparty']['nom']);
		$this->assertArrayNotHasKey('db', $out['thirdparty']);
	}

	public function testThirdpartyEmbedsContactsOnlyWhenPassed(): void
	{
		// Societe declares no contacts property, so the embed travels as an
		// explicit argument instead of a dynamic property deprecated in PHP 8.2.
		$thirdparty = $this->mock(['id' => 7, 'nom' => 'ACME Corp']);
		$this->assertArrayNotHasKey('contacts', $this->serializer->serializeThirdparty($thirdparty));

		$contact = $this->mock(['id' => 11, 'lastname' => 'Doe', 'socid' => 7, 'db' => new stdClass()]);
		$out = $this->serializer->serializeThirdparty($thirdparty, [$contact]);

		$this->assertCount(1, $out['contacts']);
		$this->assertSame('Doe', $out['contacts'][0]['lastname']);
		$this->assertArrayNotHasKey('db', $out['contacts'][0]);
	}

	public function testContactListSerializesEachContact(): void
	{
		$contacts = [
			$this->mock(['id' => 11, 'lastname' => 'Doe', 'ref_ext' => 'EXT-1', 'db' => new stdClass()]),
			$this->mock(['id' => 12, 'lastname' => 'Smith', 'ref_ext' => 'EXT-2']),
		];

		$out = $this->serializer->serializeContactList($contacts);

		$this->assertCount(2, $out);
		$this->assertSame('Doe', $out[0]['lastname']);
		$this->assertSame('EXT-2', $out[1]['ref_ext']);
		$this->assertArrayNotHasKey('db', $out[0]);
	}

	public function testInvoiceMoneyRoundsHalfCentsOnTheDecimalString(): void
	{
		// round($v * 100) drops the half cent once the product exceeds the float
		// precision, so the conversion rounds the decimal string instead.
		$invoice = $this->mock([
			'id' => 42,
			'total_ht' => 75543.025,
			'total_tva' => 2.675,
			'total_ttc' => -75543.025,
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame(7554303, $out['total_ht']);
		$this->assertSame(268, $out['total_tva']);
		$this->assertSame(-7554303, $out['total_ttc']);
	}

	public function testPrivatePropertiesAreSkippedWithoutError(): void
	{
		// property_exists sees private properties too, and reading one from this
		// scope fatals. Only the public surface may feed the whitelist.
		$probe = new class {
			public $id = 42;
			public $ref = 'FA1';
			private $total_ht = 999.0;
		};

		$out = $this->serializer->serializeInvoice($probe);

		$this->assertSame(['id', 'ref'], array_keys($out));
	}

	public function testEmptyStringStaysAValueOnStringFields(): void
	{
		// An empty string is a value on a string field, not an absent one.
		// On typed fields it still reads as absent, because it usually hides a typo.
		$invoice = $this->mock(['id' => 42, 'ref' => '', 'socid' => '']);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame('', $out['ref']);
		$this->assertNull($out['socid']);
	}

	public function testInvoiceOutputCoversTheFieldsTheInputAccepts(): void
	{
		// Every field the create boundary accepts must read back, under the
		// property name Facture::fetch exposes, so a round trip loses nothing.
		$invoice = $this->mock([
			'id' => 42,
			'ref_client' => 'CMD-42',
			'type' => 0,
			'date_pointoftax' => '2026-12-20 14:30:00',
			'note_public' => 'Hello',
			'note_private' => 'secret',
			'model_pdf' => 'crabe',
			'fk_project' => 5,
			'cond_reglement_id' => 2,
			'mode_reglement_id' => 3,
			'fk_account' => 7,
			'fk_incoterms' => 1,
			'location_incoterms' => 'PARIS',
			'fk_facture_source' => 9,
			'multicurrency_code' => 'EUR',
			'multicurrency_tx' => 1.5,
			'multicurrency_total_ht' => 10.0,
			'multicurrency_total_tva' => 2.0,
			'multicurrency_total_ttc' => 12.0,
			'total_localtax1' => 1.0,
			'total_localtax2' => 0.5,
			'revenuestamp' => 3.0,
			'retained_warranty' => 4.0,
			'import_key' => 'AB12',
		]);

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame('CMD-42', $out['ref_client']);
		$this->assertSame(0, $out['type']);
		$this->assertSame('2026-12-20T14:30:00Z', $out['date_pointoftax']);
		$this->assertSame('Hello', $out['note_public']);
		$this->assertSame('crabe', $out['model_pdf']);
		$this->assertSame(5, $out['fk_project']);
		$this->assertSame(2, $out['cond_reglement_id']);
		$this->assertSame(3, $out['mode_reglement_id']);
		$this->assertSame(7, $out['fk_account']);
		$this->assertSame(1, $out['fk_incoterms']);
		$this->assertSame('PARIS', $out['location_incoterms']);
		$this->assertSame(9, $out['fk_facture_source']);
		$this->assertSame('EUR', $out['multicurrency_code']);
		$this->assertSame(1.5, $out['multicurrency_tx']);
		$this->assertSame(1000, $out['multicurrency_total_ht']);
		$this->assertSame(200, $out['multicurrency_total_tva']);
		$this->assertSame(1200, $out['multicurrency_total_ttc']);
		$this->assertSame(100, $out['total_localtax1']);
		$this->assertSame(50, $out['total_localtax2']);
		$this->assertSame(300, $out['revenuestamp']);
		$this->assertSame(400, $out['retained_warranty']);
		$this->assertSame('AB12', $out['import_key']);
		// note_private stays write-only: accepted on input, never exposed on output.
		$this->assertArrayNotHasKey('note_private', $out);
	}

	public function testPaymentMulticurrencyAmountIsADecimalString(): void
	{
		// Breaking change shipped in 2.0.0 (ADR 0012): the double(24,8) column
		// keeps its precision as a major-unit decimal string instead of being
		// rounded to 2-decimal integer minor units.
		$payment = $this->mock(['id' => 5, 'amount' => 400, 'multicurrency_amount' => 12.345678]);

		$out = $this->serializer->serializePayment($payment);

		$this->assertSame(40000, $out['amount']);
		$this->assertSame('12.345678', $out['multicurrency_amount']);
	}

	public function testPaymentExposesStatusTwinFromStatut(): void
	{
		// Paiement::fetch sets only statut, so the serializer must publish the
		// status twin consumers read without dropping the existing statut key.
		foreach ([0 => 'pending', 1 => 'validated', 2 => 'rejected'] as $code => $label) {
			$out = $this->serializer->serializePayment($this->mock(['id' => 5, 'amount' => 400, 'statut' => $code]));

			$this->assertSame($code, $out['statut'], $label);
			$this->assertSame($code, $out['status'], $label);
		}
	}

	public function testPaymentMulticurrencyAmountNullStaysNull(): void
	{
		$payment = $this->mock(['id' => 5, 'amount' => 400, 'multicurrency_amount' => null]);

		$out = $this->serializer->serializePayment($payment);

		$this->assertNull($out['multicurrency_amount']);
	}

	public function testPaymentSerializesSingleInvoiceAllocation(): void
	{
		$payment = $this->mock(['id' => 5, 'amount' => 400]);
		$payment->allocations = [
			$this->mock(['fk_paiement' => 5, 'invoice_id' => 42, 'amount' => '400.00']),
		];

		$out = $this->serializer->serializePayment($payment);

		$this->assertSame([['invoice_id' => 42, 'amount' => 40000]], $out['allocations']);
		// The payment total stays available and unchanged.
		$this->assertSame(40000, $out['amount']);
	}

	public function testPaymentSerializesSplitAllocations(): void
	{
		// A split payment allocates parts of its total to several invoices.
		$payment = $this->mock(['id' => 5, 'amount' => 500]);
		$payment->allocations = [
			$this->mock(['fk_paiement' => 5, 'invoice_id' => 42, 'amount' => '400.00']),
			$this->mock(['fk_paiement' => 5, 'invoice_id' => 43, 'amount' => '100.00']),
		];

		$out = $this->serializer->serializePayment($payment);

		$this->assertSame(
			[['invoice_id' => 42, 'amount' => 40000], ['invoice_id' => 43, 'amount' => 10000]],
			$out['allocations']
		);
		$this->assertSame(50000, $out['amount']);
	}

	public function testPaymentAllocationLeaksNoInternalColumn(): void
	{
		$payment = $this->mock(['id' => 5, 'amount' => 400]);
		$payment->allocations = [
			$this->mock(['rowid' => 9, 'fk_paiement' => 5, 'invoice_id' => 42, 'amount' => '400.00']),
		];

		$out = $this->serializer->serializePayment($payment);

		$this->assertSame(['invoice_id', 'amount'], array_keys($out['allocations'][0]));
	}

	public function testPaymentWithoutAllocationsPropertyOmitsTheKey(): void
	{
		$out = $this->serializer->serializePayment($this->mock(['id' => 5, 'amount' => 400]));

		$this->assertArrayNotHasKey('allocations', $out);
	}

	public function testPaymentWithEmptyAllocationsEmitsAnEmptyArray(): void
	{
		$payment = $this->mock(['id' => 5, 'amount' => 400]);
		$payment->allocations = [];

		$out = $this->serializer->serializePayment($payment);

		$this->assertSame([], $out['allocations']);
	}

	public function testInvoiceEmbedPaymentsCarryTheirAllocations(): void
	{
		// include=payments must make the amount belonging to the invoice
		// unambiguous, also when the payment is split across invoices.
		$invoice = $this->mock(['id' => 42, 'ref' => 'FA42']);
		$payment = $this->mock(['id' => 5, 'ref' => 'PAY5', 'amount' => 500]);
		$payment->allocations = [
			$this->mock(['fk_paiement' => 5, 'invoice_id' => 42, 'amount' => '400.00']),
			$this->mock(['fk_paiement' => 5, 'invoice_id' => 43, 'amount' => '100.00']),
		];
		$invoice->payments = [$payment];

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame(42, $out['payments'][0]['allocations'][0]['invoice_id']);
		$this->assertSame(40000, $out['payments'][0]['allocations'][0]['amount']);
		$this->assertSame(43, $out['payments'][0]['allocations'][1]['invoice_id']);
		$this->assertSame(10000, $out['payments'][0]['allocations'][1]['amount']);
	}

	public function testInvoiceEmbedsPaymentsWhenSet(): void
	{
		$invoice = $this->mock(['id' => 1, 'ref' => 'FA1', 'total_ttc' => 1000]);
		$invoice->payments = [
			$this->mock(['id' => 5, 'ref' => 'PAY5', 'amount' => 400, 'num_payment' => 'P0042']),
			$this->mock(['id' => 6, 'ref' => 'PAY6', 'amount' => 600]),
		];

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertArrayHasKey('payments', $out);
		$this->assertCount(2, $out['payments']);
		$this->assertSame(5, $out['payments'][0]['id']);
		// Money fields serialize as integer minor units: 400.00 becomes 40000.
		$this->assertSame(40000, $out['payments'][0]['amount']);
		$this->assertSame('P0042', $out['payments'][0]['num_payment']);
	}

	public function testInvoiceEmbedsEmptyPaymentsArray(): void
	{
		$invoice = $this->mock(['id' => 1, 'ref' => 'FA1']);
		$invoice->payments = [];

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertSame([], $out['payments']);
	}

	public function testInvoiceWithoutPaymentsPropertyEmbedsNothing(): void
	{
		$out = $this->serializer->serializeInvoice($this->mock(['id' => 1, 'ref' => 'FA1']));

		$this->assertArrayNotHasKey('payments', $out);
		$this->assertArrayNotHasKey('creditnotes', $out);
	}

	public function testInvoiceEmbedsCreditnotesWhenSet(): void
	{
		$invoice = $this->mock(['id' => 1, 'ref' => 'FA1']);
		$invoice->creditnotes = [
			$this->mock(['id' => 9, 'ref' => 'AV9', 'type' => 2, 'fk_facture_source' => 1, 'total_ttc' => -500]),
		];

		$out = $this->serializer->serializeInvoice($invoice);

		$this->assertArrayHasKey('creditnotes', $out);
		$this->assertCount(1, $out['creditnotes']);
		$this->assertSame(9, $out['creditnotes'][0]['id']);
		$this->assertSame(1, $out['creditnotes'][0]['fk_facture_source']);
		// The embedded credit notes do not recurse into their own embeds.
		$this->assertArrayNotHasKey('creditnotes', $out['creditnotes'][0]);
	}

	public function testOtherResourcesNeverGainAPaymentsKey(): void
	{
		// Regression guard for the copy-paste bug that added the payments
		// embed block to five serializers: only serializeInvoice embeds.
		$payment = $this->mock(['id' => 5, 'amount' => 400]);
		$payment->payments = [$this->mock(['id' => 6])];
		$this->assertArrayNotHasKey('payments', $this->serializer->serializePayment($payment));

		$order = $this->mock(['id' => 2, 'ref' => 'CMD2']);
		$order->payments = [$payment];
		$this->assertArrayNotHasKey('payments', $this->serializer->serializeOrder($order));

		$proposal = $this->mock(['id' => 3, 'ref' => 'PR3']);
		$proposal->payments = [$payment];
		$this->assertArrayNotHasKey('payments', $this->serializer->serializeProposal($proposal));

		$expense = $this->mock(['id' => 4, 'ref' => 'EXP4']);
		$expense->payments = [$payment];
		$this->assertArrayNotHasKey('payments', $this->serializer->serializeExpense($expense));
	}
}
