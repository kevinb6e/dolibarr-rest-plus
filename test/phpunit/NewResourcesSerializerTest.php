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
 * Unit tests for the serializer shapes of the new resources.
 */
final class NewResourcesSerializerTest extends TestCase
{
	private RestplusSerializer $serializer;

	protected function setUp(): void
	{
		$this->serializer = new RestplusSerializer();
	}

	private function mock(array $properties): stdClass
	{
		$object = new stdClass();
		foreach ($properties as $name => $value) {
			$object->$name = $value;
		}
		return $object;
	}

	public function testProposalOutputWhitelistAndMoney(): void
	{
		$proposal = $this->mock([
			'id' => 5,
			'ref' => 'PR2612-0005',
			'socid' => 7,
			'statut' => 1,
			'total_ht' => 100.0,
			'total_ttc' => 120.0,
			'note_private' => 'secret',
			'db' => new stdClass(),
			'lines' => [
				$this->mock(['id' => 1, 'subprice' => 50.0, 'total_ttc' => 60.0, 'db' => new stdClass()]),
			],
		]);

		$out = $this->serializer->serializeProposal($proposal);

		$this->assertSame(5, $out['id']);
		$this->assertSame(10000, $out['total_ht']);
		$this->assertSame(12000, $out['total_ttc']);
		$this->assertArrayNotHasKey('note_private', $out);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertSame(5000, $out['lines'][0]['subprice']);
	}

	public function testPaymentOutputShape(): void
	{
		$payment = $this->mock([
			'id' => 9,
			'ref' => 'PAY0009',
			'datepaye' => 1767607200,
			'amount' => 120.0,
			'num_payment' => 'CHQ-1',
			'note_private' => 'internal',
			'db' => new stdClass(),
		]);

		$out = $this->serializer->serializePayment($payment);

		$this->assertSame(9, $out['id']);
		$this->assertSame(12000, $out['amount']);
		$this->assertSame('2026-01-05T10:00:00Z', $out['datepaye']);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertArrayNotHasKey('note_private', $out);
	}

	public function testProductOutputShapeAndEmbeds(): void
	{
		$product = $this->mock([
			'id' => 3,
			'ref' => 'SKU-3',
			'label' => 'Widget',
			'price' => 19.99,
			'tva_tx' => 20.0,
			'stock_reel' => 12.0,
			'db' => new stdClass(),
		]);
		$categories = [$this->mock(['id' => 2, 'label' => 'Tools'])];
		$stock = ['stock_reel' => 12.0];

		$out = $this->serializer->serializeProduct($product, $categories, $stock);

		$this->assertSame(1999, $out['price']);
		$this->assertSame('Tools', $out['categories'][0]['label']);
		$this->assertSame(12.0, $out['stock']['stock_reel']);
		$this->assertArrayNotHasKey('db', $out);
	}

	public function testExpenseOutputMapsRowidLineAndDates(): void
	{
		$expense = $this->mock([
			'id' => 12,
			'ref' => 'ER0012',
			'status' => 5,
			'date_create' => '2026-12-20 10:00:00',
			'total_ttc' => 50.0,
			'db' => new stdClass(),
			'lines' => [
				$this->mock(['rowid' => 44, 'value_unit' => 25.0, 'total_ttc' => 50.0, 'db' => new stdClass()]),
			],
		]);

		$out = $this->serializer->serializeExpense($expense);

		$this->assertSame(12, $out['id']);
		$this->assertSame(5000, $out['total_ttc']);
		$this->assertSame('2026-12-20T10:00:00Z', $out['date_create']);
		$this->assertSame(44, $out['lines'][0]['id']);
		$this->assertSame(2500, $out['lines'][0]['value_unit']);
		$this->assertArrayNotHasKey('db', $out);
	}

	public function testBusinessExpenseOutputKeepsMinorUnitsAndDates(): void
	{
		$expense = $this->mock([
			'id' => 9,
			'label' => 'Hosting',
			'category' => 'Infrastructure',
			'amount' => 12345,
			'date' => '2026-12-20 10:30:00',
			'project' => 4,
			'notes' => 'Annual invoice',
			'date_creation' => '2026-12-20 10:30:00',
			'date_modification' => '2026-12-20 11:00:00',
			'db' => new stdClass(),
		]);

		$out = $this->serializer->serializeBusinessExpense($expense);

		$this->assertSame(9, $out['id']);
		$this->assertSame(12345, $out['amount']);
		$this->assertSame('2026-12-20T10:30:00Z', $out['date']);
		$this->assertSame(4, $out['project']);
		$this->assertArrayNotHasKey('db', $out);
	}

	public function testTaxRateOutputShape(): void
	{
		$rate = $this->mock(['id' => 1, 'code' => 'FR20', 'taux' => 20.0, 'active' => 1, 'note' => 'Standard']);

		$out = $this->serializer->serializeTaxRate($rate);

		$this->assertSame(['id', 'code', 'taux', 'note', 'active'], array_keys($out));
		$this->assertSame(20.0, $out['taux']);
	}
}
