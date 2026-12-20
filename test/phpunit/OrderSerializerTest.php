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
 * Unit tests for the order shapes of RestplusSerializer.
 *
 * No database. No Dolibarr. Business objects are replaced by stdClass mocks
 * carrying the property names Commande::fetch and fetch_lines expose, so the
 * whitelist is tested against realistic shapes.
 */
final class OrderSerializerTest extends TestCase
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

	public function testOrderOutputContainsOnlyWhitelistedFields(): void
	{
		$order = $this->mock([
			'id' => 42,
			'ref' => 'CO2612-0042',
			'ref_client' => 'PO-777',
			'ref_ext' => 'EXT-42',
			'socid' => 7,
			'status' => 1,
			'date_commande' => '2026-12-20 14:30:00',
			'date_validation' => '2026-12-21 09:00:00',
			'delivery_date' => '2027-01-19 14:30:00',
			'total_ht' => 1000.0,
			'total_tva' => 200.0,
			'total_ttc' => 1200.0,
			'billed' => 0,
			// Internal Dolibarr properties. None of these may ever appear in the output.
			'db' => new stdClass(),
			'error' => 'DB_ERROR',
			'errors' => ['first', 'second'],
			'lastquery' => 'SELECT * FROM llx_commande',
			'context' => ['inventory' => 1],
			'oldcopy' => new stdClass(),
		]);

		$out = $this->serializer->serializeOrder($order);

		foreach (['db', 'error', 'errors', 'lastquery', 'context', 'oldcopy'] as $leaked) {
			$this->assertArrayNotHasKey($leaked, $out);
		}
		$this->assertSame(42, $out['id']);
		$this->assertSame('CO2612-0042', $out['ref']);
		$this->assertSame('PO-777', $out['ref_client']);
		$this->assertSame(7, $out['socid']);
		$this->assertSame(1, $out['status']);
	}

	public function testOrderMoneyLeavesAsIntegerMinorUnits(): void
	{
		$order = $this->mock([
			'id' => 42,
			'total_ht' => 1000.0,
			'total_tva' => 200.0,
			'total_ttc' => 1200.0,
			'total_localtax1' => 10.0,
			'total_localtax2' => 5.0,
			'multicurrency_total_ttc' => 1200.0,
		]);

		$out = $this->serializer->serializeOrder($order);

		$this->assertSame(100000, $out['total_ht']);
		$this->assertSame(20000, $out['total_tva']);
		$this->assertSame(120000, $out['total_ttc']);
		$this->assertSame(1000, $out['total_localtax1']);
		$this->assertSame(500, $out['total_localtax2']);
		$this->assertSame(120000, $out['multicurrency_total_ttc']);
	}

	public function testOrderDatesAreIso8601Utc(): void
	{
		$order = $this->mock([
			'id' => 42,
			'date_commande' => '2026-12-20 14:30:00',
			'date_validation' => 1797777000,
			'delivery_date' => '2027-01-19T14:30:00Z',
		]);

		$out = $this->serializer->serializeOrder($order);

		$this->assertSame('2026-12-20T14:30:00Z', $out['date_commande']);
		$this->assertSame('2026-12-20T14:30:00Z', $out['date_validation']);
		$this->assertSame('2027-01-19T14:30:00Z', $out['delivery_date']);
	}

	public function testOrderLinesTravelNested(): void
	{
		$line = $this->mock([
			'id' => 11,
			'fk_product' => 3,
			'label' => 'Service',
			'desc' => 'Line description',
			'product_type' => 1,
			'qty' => 2.0,
			'subprice' => 500.0,
			'tva_tx' => 20.0,
			'total_ht' => 1000.0,
			'total_tva' => 200.0,
			'total_ttc' => 1200.0,
			'rang' => 1,
			'db' => new stdClass(),
		]);
		$order = $this->mock([
			'id' => 42,
			'ref' => 'CO2612-0042',
			'lines' => [$line],
		]);

		$out = $this->serializer->serializeOrder($order);

		$this->assertCount(1, $out['lines']);
		$this->assertSame(11, $out['lines'][0]['id']);
		$this->assertSame(50000, $out['lines'][0]['subprice']);
		$this->assertSame(120000, $out['lines'][0]['total_ttc']);
		$this->assertSame(2.0, $out['lines'][0]['qty']);
		$this->assertArrayNotHasKey('db', $out['lines'][0]);
	}

	public function testOrderWithoutLinesPropertyOmitsTheKey(): void
	{
		$order = $this->mock(['id' => 42, 'ref' => 'CO2612-0042']);

		$out = $this->serializer->serializeOrder($order);

		$this->assertArrayNotHasKey('lines', $out);
	}

	public function testOrderThirdpartyEmbedIsExplicit(): void
	{
		$order = $this->mock(['id' => 42, 'socid' => 7]);
		$thirdparty = $this->mock(['id' => 7, 'nom' => 'Acme']);

		$out = $this->serializer->serializeOrder($order, $thirdparty);

		$this->assertSame(7, $out['thirdparty']['id']);
		$this->assertSame('Acme', $out['thirdparty']['nom']);
	}

	public function testOrderListEmbedsThirdpartyBySocid(): void
	{
		$first = $this->mock(['id' => 1, 'socid' => 7]);
		$second = $this->mock(['id' => 2, 'socid' => 8]);
		$thirdparty = $this->mock(['id' => 7, 'nom' => 'Acme']);

		$out = $this->serializer->serializeOrderList([$first, $second], [7 => $thirdparty]);

		$this->assertCount(2, $out);
		$this->assertSame('Acme', $out[0]['thirdparty']['nom']);
		$this->assertArrayNotHasKey('thirdparty', $out[1]);
	}

	public function testAbsentPropertiesAreOmitted(): void
	{
		$order = $this->mock(['id' => 42]);

		$out = $this->serializer->serializeOrder($order);

		$this->assertSame(['id'], array_keys($out));
	}

	public function testOrderOutputNeverExposesNotePrivate(): void
	{
		// note_private is write-only: the input accepts it, no output surface may publish it.
		$order = $this->mock([
			'id' => 42,
			'note_private' => 'secret',
			'note_public' => 'Hello',
		]);

		$out = $this->serializer->serializeOrder($order);

		$this->assertArrayNotHasKey('note_private', $out);
		$this->assertSame('Hello', $out['note_public']);
	}
}
