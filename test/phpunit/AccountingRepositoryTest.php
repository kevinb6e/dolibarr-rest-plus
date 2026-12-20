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
 * Unit tests for the accounting query layer, using a scripted database.
 */
final class AccountingRepositoryTest extends TestCase
{
	private FakeDoliDB $db;
	private RestplusAccounting $accounting;

	protected function setUp(): void
	{
		$this->db = new FakeDoliDB();
		$this->accounting = new RestplusAccounting($this->db);
	}

	private function row(array $properties): stdClass
	{
		$object = new stdClass();
		foreach ($properties as $name => $value) {
			$object->$name = $value;
		}
		return $object;
	}

	public function testJournalListScopesEntityAndAppliesFilters(): void
	{
		$this->db->queryResults = [true, true, true];
		$this->db->fetchQueue = [
			$this->row(['id' => 1, 'debit' => 10.0, 'credit' => 0.0]),
			false,
			$this->row(['total' => 1]),
		];

		$result = $this->accounting->fetchJournalEntries(3, [
			'date_from' => '2026-01-01',
			'date_to' => '2026-01-31',
			'account' => '411000',
			'piece' => 'FA001',
			'thirdparty' => 'CUST01',
		], 0, 100, 't.rowid', 'ASC');

		$this->assertCount(1, $result['rows']);
		$this->assertSame(1, $result['total']);
		$dataSql = $this->db->queries[0];
		$this->assertStringContainsString('t.entity = 3', $dataSql);
		$this->assertStringNotContainsString('IN (0', $dataSql);
		$this->assertStringContainsString("t.doc_date >= '2026-01-01'", $dataSql);
		$this->assertStringContainsString("t.doc_date <= '2026-01-31'", $dataSql);
		$this->assertStringContainsString("t.numero_compte = '411000'", $dataSql);
		$this->assertStringContainsString("t.doc_ref LIKE 'FA001%'", $dataSql);
		$this->assertStringNotContainsString("LIKE '%FA001%'", $dataSql);
		$this->assertStringContainsString("t.thirdparty_code = 'CUST01'", $dataSql);
		$countSql = $this->db->queries[1];
		$this->assertStringContainsString('t.entity = 3', $countSql);
	}

	public function testJournalSingleFetchScopesEntityAnd404s(): void
	{
		$this->db->fetchQueue = [false];
		try {
			$this->accounting->fetchJournalEntry(8, 2);
			$this->fail('Expected 404');
		} catch (RestException $e) {
			$this->assertSame(404, $e->getCode());
		}
		$this->assertStringContainsString('t.entity = 2', $this->db->queries[0]);
		$this->assertStringNotContainsString('IN (0', $this->db->queries[0]);
	}

	public function testJournalDateFilterRejectsGarbage(): void
	{
		try {
			$this->accounting->fetchJournalEntries(1, ['date_from' => 'not-a-date'], 0, 100, 't.rowid', 'ASC');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testDateFilterKeepsTheCalendarDayWrittenInZonedInput(): void
	{
		$this->db->queryResults = [true, true];
		$this->db->fetchQueue = [false, $this->row(['total' => 0])];
		$filters = [
			'date_from' => '2026-01-15T23:00:00-05:00',
			'date_to' => '2026-01-15T01:00:00+05:00',
		];
		$this->accounting->fetchJournalEntries(1, $filters, 0, 100, 't.rowid', 'ASC');
		$this->assertStringContainsString("t.doc_date >= '2026-01-15'", $this->db->queries[0]);
		$this->assertStringContainsString("t.doc_date <= '2026-01-15'", $this->db->queries[0]);
		$this->assertStringNotContainsString('2026-01-16', $this->db->queries[0]);
	}

	public function testAccountListAndSingleFetchScopeEntity(): void
	{
		$this->db->fetchQueue = [$this->row(['id' => 2]), false, $this->row(['total' => 1])];
		$result = $this->accounting->fetchAccounts(5, ['account_number' => '512', 'active' => '1'], 0, 50, 't.rowid', 'ASC');
		$this->assertCount(1, $result['rows']);
		$this->assertStringContainsString('t.entity = 5', $this->db->queries[0]);
		$this->assertStringNotContainsString('IN (0', $this->db->queries[0]);
		$this->assertStringContainsString("t.account_number LIKE '%512%'", $this->db->queries[0]);
		$this->assertStringContainsString('t.active = 1', $this->db->queries[0]);

		$this->db->queries = [];
		$this->db->fetchQueue = [$this->row(['id' => 2, 'account_number' => '512000', 'label' => 'Bank'])];
		$account = $this->accounting->fetchAccount(2, 5);
		$this->assertSame('512000', $account->account_number);
		$this->assertStringContainsString('t.entity = 5', $this->db->queries[0]);
		$this->assertStringNotContainsString('IN (0', $this->db->queries[0]);

		$this->db->fetchQueue = [false];
		try {
			$this->accounting->fetchAccount(99, 5);
			$this->fail('Expected 404');
		} catch (RestException $e) {
			$this->assertSame(404, $e->getCode());
		}
	}

	public function testAccountListRejectsInvalidActiveFilter(): void
	{
		foreach (array('abc', '2', '-1') as $bad) {
			try {
				$this->accounting->fetchAccounts(5, array('active' => $bad), 0, 50, 't.rowid', 'ASC');
				$this->fail('Expected 400 for active='.$bad);
			} catch (RestException $e) {
				$this->assertSame(400, $e->getCode());
			}
		}
	}

	public function testAccountBalanceComputesMinorUnitsAndHandlesZeroMatch(): void
	{
		$this->db->fetchQueue = [$this->row(['id' => 4, 'account_number' => '512000', 'label' => 'Bank'])];
		$this->db->queryResults = [true, true];
		$this->db->fetchQueue[] = $this->row(['debit' => 123.45, 'credit' => 23.45]);
		$balance = $this->accounting->fetchAccountBalance(4, 6, '2026-01-01', '2026-01-31');
		$this->assertSame(12345, $balance->debit);
		$this->assertSame(2345, $balance->credit);
		$this->assertSame(10000, $balance->balance);
		$this->assertSame('2026-01-01', $balance->date_from);
		$balanceSql = $this->db->queries[1];
		$this->assertStringContainsString('t.entity = 6', $balanceSql);
		$this->assertStringContainsString("t.numero_compte = '512000'", $balanceSql);
		$this->assertStringContainsString("t.doc_date >= '2026-01-01'", $balanceSql);

		// Zero entries: SUM returns NULL or 0, the result must still be zero integers.
		$this->db->queries = [];
		$this->db->fetchQueue = [
			$this->row(['id' => 4, 'account_number' => '512000', 'label' => 'Bank']),
			$this->row(['debit' => null, 'credit' => null]),
		];
		$zero = $this->accounting->fetchAccountBalance(4, 6, null, null);
		$this->assertSame(0, $zero->debit);
		$this->assertSame(0, $zero->credit);
		$this->assertSame(0, $zero->balance);
		$this->assertNull($zero->date_from);
	}

	public function testTrialBalanceScopesBothTablesAndAggregatesInOneQuery(): void
	{
		$this->db->queryResults = [true];
		$this->db->fetchQueue = [
			$this->row(['account_number' => '411000', 'label' => 'Customers', 'debit' => 50.0, 'credit' => 20.0]),
			$this->row(['account_number' => '512000', 'label' => 'Bank', 'debit' => 10.0, 'credit' => 0.0]),
			false,
		];
		$result = $this->accounting->fetchTrialBalance(7, '2026-01-01', '2026-01-31', 0, 1, 'agg.numero_compte', 'ASC');
		$this->assertCount(1, $this->db->queries, 'Trial balance must scan the ledger once');
		$this->assertStringContainsString('entity = 7', $this->db->queries[0]);
		$this->assertStringNotContainsString('IN (0', $this->db->queries[0]);
		$this->assertSame(2, $result['total']);
		$this->assertCount(1, $result['rows']);
		$this->assertSame('411000', $result['rows'][0]->account_number);
		$this->assertSame(3000, $result['rows'][0]->balance);
		// Totals cover the whole period, not only the returned page.
		$this->assertSame(6000, $result['totals']['debit']);
		$this->assertSame(2000, $result['totals']['credit']);
		$this->assertSame(4000, $result['totals']['balance']);

		$this->db->queries = [];
		$this->db->fetchQueue = [false];
		$empty = $this->accounting->fetchTrialBalance(7, null, null, 0, 100, 'agg.numero_compte', 'ASC');
		$this->assertCount(1, $this->db->queries);
		$this->assertSame([], $empty['rows']);
		$this->assertSame(0, $empty['total']);
		$this->assertSame(0, $empty['totals']['balance']);
	}

}
