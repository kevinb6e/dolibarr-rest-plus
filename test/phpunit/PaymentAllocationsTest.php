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

use Luracast\Restler\RestException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for RestplusPaymentAllocations, using a scripted database.
 */
final class PaymentAllocationsTest extends TestCase
{
	private FakeDoliDB $db;

	protected function setUp(): void
	{
		$this->db = new FakeDoliDB();
	}

	/**
	 * Build a stdClass row with the given properties.
	 *
	 * @param array<string,mixed> $properties
	 */
	private function row(array $properties): stdClass
	{
		$object = new stdClass();
		foreach ($properties as $name => $value) {
			$object->$name = $value;
		}
		return $object;
	}

	public function testFetchForPaymentReturnsTheAllocationRows(): void
	{
		$this->db->fetchQueue[] = $this->row(['fk_paiement' => 5, 'invoice_id' => 42, 'amount' => '400.00']);

		$allocations = (new RestplusPaymentAllocations($this->db))->fetchForPayment(5);

		$this->assertCount(1, $allocations);
		$this->assertSame(42, (int) $allocations[0]->invoice_id);
		// Amounts stay in major units here, the serializer converts at the edge.
		$this->assertSame('400.00', $allocations[0]->amount);
	}

	public function testFetchForPaymentWithoutAllocationReturnsAnEmptyArray(): void
	{
		$allocations = (new RestplusPaymentAllocations($this->db))->fetchForPayment(5);

		$this->assertSame([], $allocations);
	}

	public function testFetchForPaymentsGroupsRowsByPaymentIdInOneQuery(): void
	{
		$this->db->fetchQueue[] = $this->row(['fk_paiement' => 5, 'invoice_id' => 42, 'amount' => '400.00']);
		$this->db->fetchQueue[] = $this->row(['fk_paiement' => 5, 'invoice_id' => 43, 'amount' => '100.00']);
		$this->db->fetchQueue[] = $this->row(['fk_paiement' => 6, 'invoice_id' => 42, 'amount' => '60.00']);

		$map = (new RestplusPaymentAllocations($this->db))->fetchForPayments([5, 6]);

		$this->assertCount(1, $this->db->queries);
		$this->assertCount(2, $map[5]);
		$this->assertCount(1, $map[6]);
		$this->assertSame(43, (int) $map[5][1]->invoice_id);
	}

	public function testQueryScopesOnEntityThroughThePaymentJoin(): void
	{
		// llx_paiement_facture carries no entity column, the join on
		// llx_paiement provides the scope. The suite stubs getEntity to
		// the current entity only.
		(new RestplusPaymentAllocations($this->db))->fetchForPayments([5, 6]);

		$sql = $this->db->queries[0];
		$this->assertStringContainsString('llx_paiement_facture', $sql);
		$this->assertStringContainsString('INNER JOIN llx_paiement', $sql);
		$this->assertStringContainsString('p.entity IN (1)', $sql);
		$this->assertStringContainsString('pf.fk_paiement IN (5,6)', $sql);
		$this->assertStringContainsString('ORDER BY pf.rowid ASC', $sql);
	}

	public function testPaymentIdsAreCastToInt(): void
	{
		(new RestplusPaymentAllocations($this->db))->fetchForPayments(['abc', 6]);

		$this->assertStringContainsString('pf.fk_paiement IN (0,6)', $this->db->queries[0]);
	}

	public function testEmptyPaymentIdListRunsNoQuery(): void
	{
		$map = (new RestplusPaymentAllocations($this->db))->fetchForPayments([]);

		$this->assertSame([], $map);
		$this->assertSame([], $this->db->queries);
	}

	public function testSqlErrorThrowsARestException503(): void
	{
		$this->db->queryResults[] = false;

		try {
			(new RestplusPaymentAllocations($this->db))->fetchForPayment(5);
			$this->fail('A SQL error must throw');
		} catch (RestException $e) {
			$this->assertSame(503, $e->getCode());
		}
	}
}
