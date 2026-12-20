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
 * Unit tests for the recurring invoice surface of DolibridgeSerializer.
 *
 * No database. No Dolibarr. Business objects are stdClass mocks carrying
 * the property names FactureRec and FactureLigneRec expose after fetch.
 */
final class RecurringInvoiceSerializerTest extends TestCase
{
	private DolibridgeSerializer $serializer;

	protected function setUp(): void
	{
		$this->serializer = new DolibridgeSerializer();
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

	public function testOutputContainsOnlyWhitelistedFields(): void
	{
		$rec = $this->mock([
			'id' => 42,
			'ref' => 'Monthly retainer',
			'title' => 'Monthly retainer',
			'socid' => 7,
			'suspended' => 0,
			'subtype' => 0,
			'frequency' => 1,
			'unit_frequency' => 'm',
			'date_when' => '2027-01-01 00:00:00',
			'date_last_gen' => null,
			'nb_gen_done' => 3,
			'nb_gen_max' => 12,
			'auto_validate' => 1,
			'generate_pdf' => 1,
			'usenewprice' => 0,
			'total_ht' => 1000.0,
			'total_tva' => 200.0,
			'total_ttc' => 1200.0,
			'total_localtax1' => 0.0,
			'total_localtax2' => 0.0,
			'fk_project' => 5,
			'cond_reglement_id' => 1,
			'mode_reglement_id' => 2,
			'date_lim_reglement' => '2027-01-31 00:00:00',
			'model_pdf' => 'crabe',
			'rule_for_lines_dates' => 'prepaid',
			'multicurrency_code' => 'EUR',
			'multicurrency_tx' => 1.0,
			// Internal Dolibarr properties. None of these may ever appear in the output.
			'db' => new stdClass(),
			'error' => 'DB_ERROR',
			'errors' => ['first', 'second'],
			'lastquery' => 'SELECT * FROM llx_facture_rec',
			'context' => ['inventory' => 1],
			'note_private' => 'secret',
			'entity' => 1,
			'user_creation_id' => 2,
			'titre' => 'Monthly retainer',
			'status' => 0,
		]);

		$out = $this->serializer->serializeRecurringInvoice($rec);

		foreach (['db', 'error', 'errors', 'lastquery', 'context', 'note_private', 'entity', 'user_creation_id', 'titre', 'status'] as $leaked) {
			$this->assertArrayNotHasKey($leaked, $out);
		}
		$this->assertSame(42, $out['id']);
		$this->assertSame('Monthly retainer', $out['title']);
		$this->assertSame(7, $out['socid']);
		$this->assertSame(0, $out['suspended']);
		$this->assertSame(1, $out['frequency']);
		$this->assertSame('m', $out['unit_frequency']);
		$this->assertSame(3, $out['nb_gen_done']);
		$this->assertSame(12, $out['nb_gen_max']);
		$this->assertSame(5, $out['fk_project']);
		$this->assertSame('crabe', $out['model_pdf']);
	}

	public function testMoneyIsIntegerCents(): void
	{
		// assertSame checks the type. A float here would break consumers doing integer arithmetic.
		$rec = $this->mock([
			'id' => 42,
			'total_ht' => 1234.56,
			'total_tva' => '200.5',
			'total_ttc' => 1435.06,
			'total_localtax1' => 10.0,
			'total_localtax2' => 0.0,
		]);

		$out = $this->serializer->serializeRecurringInvoice($rec);

		$this->assertSame(123456, $out['total_ht']);
		$this->assertSame(20050, $out['total_tva']);
		$this->assertSame(143506, $out['total_ttc']);
		$this->assertSame(1000, $out['total_localtax1']);
		$this->assertSame(0, $out['total_localtax2']);
	}

	public function testDatesAreIso8601Utc(): void
	{
		$rec = $this->mock([
			'id' => 42,
			'date_when' => '2027-01-01 00:00:00',
			'date_last_gen' => 1797777000,
			'date_lim_reglement' => '2027-01-31T01:00:00+01:00',
		]);

		$out = $this->serializer->serializeRecurringInvoice($rec);

		$this->assertSame('2027-01-01T00:00:00Z', $out['date_when']);
		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', 1797777000), $out['date_last_gen']);
		$this->assertSame('2027-01-31T00:00:00Z', $out['date_lim_reglement']);
	}

	public function testNullAndEmptyValuesStayNull(): void
	{
		$rec = $this->mock([
			'id' => 42,
			'date_when' => null,
			'date_last_gen' => '',
			'multicurrency_code' => null,
			'total_ht' => null,
		]);

		$out = $this->serializer->serializeRecurringInvoice($rec);

		$this->assertNull($out['date_when']);
		$this->assertNull($out['date_last_gen']);
		$this->assertNull($out['multicurrency_code']);
		$this->assertNull($out['total_ht']);
	}

	public function testMissingPropertiesAreOmitted(): void
	{
		// A specimen object may not carry every property. Inventing keys would break strict consumers.
		$out = $this->serializer->serializeRecurringInvoice($this->mock(['id' => 42, 'title' => 'T']));

		$this->assertSame(['id', 'title'], array_keys($out));
	}

	public function testLinesAreSerializedNested(): void
	{
		// The get-one response carries its lines, so the consumer never needs a read-back GET.
		$rec = $this->mock([
			'id' => 42,
			'title' => 'T',
			'lines' => [
				$this->mock([
					'id' => 1,
					'fk_product' => 5,
					'label' => 'Retainer',
					'desc' => 'Line one',
					'product_type' => 1,
					'qty' => 2.0,
					'subprice' => 10.0,
					'remise_percent' => 0.0,
					'tva_tx' => 20.0,
					'localtax1_tx' => 0.0,
					'localtax2_tx' => 0.0,
					'total_ht' => 20.0,
					'total_tva' => 4.0,
					'total_ttc' => 24.0,
					'rang' => 1,
					'info_bits' => 0,
					'special_code' => 0,
					'fk_parent_line' => null,
					'fk_unit' => null,
					'date_start_fill' => 1,
					'date_end_fill' => 0,
					'pa_ht' => 5.0,
					'db' => new stdClass(),
					'error' => 'DB_ERROR',
				]),
			],
			'db' => new stdClass(),
		]);

		$out = $this->serializer->serializeRecurringInvoice($rec);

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
		$this->assertSame(500, $line['pa_ht']);
		$this->assertSame(1, $line['date_start_fill']);
		$this->assertSame(0, $line['date_end_fill']);
		$this->assertSame(1, $line['rang']);
		$this->assertArrayNotHasKey('db', $line);
		$this->assertArrayNotHasKey('error', $line);
		$this->assertArrayNotHasKey('db', $out);
	}

	public function testRecurringInvoiceWithoutLinesHasNoLinesKey(): void
	{
		// An absent lines property must not invent an empty key. Strict consumers read key presence.
		$out = $this->serializer->serializeRecurringInvoice($this->mock(['id' => 1, 'title' => 'T']));

		$this->assertArrayNotHasKey('lines', $out);
	}

	public function testSerializeRecurringInvoiceLineOmitsMissingProperties(): void
	{
		$line = $this->mock(['id' => 7, 'desc' => 'Only desc']);

		$out = $this->serializer->serializeRecurringInvoiceLine($line);

		$this->assertSame(['id', 'desc'], array_keys($out));
	}
}
