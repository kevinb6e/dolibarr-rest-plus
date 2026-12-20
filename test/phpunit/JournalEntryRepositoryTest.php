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
 * Unit tests for the journal entry write path, using a scripted database.
 */
final class JournalEntryRepositoryTest extends TestCase
{
	private FakeDoliDB $db;

	/** @var array<int,array> Recorded trigger firer calls */
	private array $triggerCalls = [];

	private int $triggerResult = 1;

	protected function setUp(): void
	{
		$this->db = new FakeDoliDB();
		$this->triggerCalls = [];
		$this->triggerResult = 1;
	}

	private function accounting(): RestplusAccounting
	{
		$self = $this;
		return new RestplusAccounting($this->db, function (array $line, array $common, int $rowid, string $accountLabel, object $user) use ($self): int {
			$self->triggerCalls[] = [$line, $common, $rowid, $accountLabel, $user];
			return $self->triggerResult;
		});
	}

	private function row(array $properties): stdClass
	{
		$object = new stdClass();
		foreach ($properties as $name => $value) {
			$object->$name = $value;
		}
		return $object;
	}

	private function user(): object
	{
		return (object) ['id' => 9, 'socid' => 0];
	}

	private function payload(array $overrides = []): array
	{
		return array_merge([
			'doc_date' => '2026-12-20',
			'doc_ref' => 'OD-2026-0001',
			'doc_type' => 'manual',
			'code_journal' => 'OD',
			'journal_label' => null,
			'piece_num' => null,
			'ref' => null,
			'lines' => [
				['account_number' => '411000', 'label' => 'Client', 'debit' => 10000, 'credit' => 0, 'subledger_account' => null, 'subledger_label' => null],
				['account_number' => '707000', 'label' => 'Vente', 'debit' => 0, 'credit' => 10000, 'subledger_account' => null, 'subledger_label' => null],
			],
		], $overrides);
	}

	/**
	 * Script the read queries preceding the inserts: fiscal periods,
	 * accounts, journal, and the piece number probe when relevant.
	 */
	private function scriptReads(bool $withNextPieceNum = true, int $existingPieceRows = 0): void
	{
		$fetch = [
			// fetchFiscalPeriods
			$this->row(['date_start' => '2026-01-01 00:00:00', 'date_end' => '2026-12-31 23:59:59', 'statut' => 0]),
			false,
			// fetchAccountLabels
			$this->row(['account_number' => '411000', 'label' => 'Clients']),
			$this->row(['account_number' => '707000', 'label' => 'Ventes de marchandises']),
			false,
			// fetchActiveJournal
			$this->row(['code' => 'OD', 'label' => 'Operations diverses']),
		];
		if ($withNextPieceNum) {
			// nextPieceNum
			$fetch[] = $this->row(['maxpiecenum' => 7]);
		} else {
			// pieceNumExists
			$fetch[] = $this->row(['nb' => $existingPieceRows]);
		}
		$this->db->fetchQueue = $fetch;
	}

	public function testCreateCommitsWholePieceInOneTransaction(): void
	{
		$this->scriptReads();
		// fetchPieceRows at the end
		$this->db->fetchQueue[] = $this->row(['id' => 42, 'piece_num' => 7, 'debit' => 100.0, 'credit' => 0.0]);
		$this->db->fetchQueue[] = $this->row(['id' => 43, 'piece_num' => 7, 'debit' => 0.0, 'credit' => 100.0]);
		$this->db->fetchQueue[] = false;

		$result = $this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), '');

		$this->assertSame(1, $this->db->begins);
		$this->assertSame(1, $this->db->commits);
		$this->assertSame(0, $this->db->rollbacks);
		$this->assertSame(7, $result['piece_num']);
		$this->assertSame('7', $result['ref']);
		$this->assertSame('Operations diverses', $result['journal_label']);
		$this->assertCount(2, $result['rows']);

		// Two INSERTs, both scoped on the entity and carrying the piece number.
		$inserts = array_values(array_filter($this->db->queries, fn (string $q): bool => str_starts_with($q, 'INSERT')));
		$this->assertCount(2, $inserts);
		foreach ($inserts as $sql) {
			$this->assertStringContainsString('llx_accounting_bookkeeping', $sql);
			$this->assertStringContainsString("'2026-12-20 00:00:00'", $sql);
			$this->assertStringContainsString("'2026-12-20 12:00:00'", $sql);
			$this->assertStringContainsString("'OD-2026-0001'", $sql);
			$this->assertStringContainsString(', 7,', $sql);
			$this->assertStringContainsString(', 3)', $sql);
		}
		// Minor units become major units at the insert, one-sided sens.
		$this->assertStringContainsString(', 100.00, 0.00, 100.00', $inserts[0]);
		$this->assertStringContainsString(", 'D'", $inserts[0]);
		$this->assertStringContainsString(', 0.00, 100.00, 100.00', $inserts[1]);
		$this->assertStringContainsString(", 'C'", $inserts[1]);
		// label_compte comes from the chart, not the payload.
		$this->assertStringContainsString("'Clients'", $inserts[0]);
		$this->assertStringContainsString("'Ventes de marchandises'", $inserts[1]);

		// The core trigger fires once per line, after its insert.
		$this->assertCount(2, $this->triggerCalls);
		$this->assertSame(42, $this->triggerCalls[0][2]);
		$this->assertSame('Clients', $this->triggerCalls[0][3]);
		$this->assertSame(9, $this->triggerCalls[0][4]->id);
	}

	public function testAccountAndJournalReadsScopeOnEntityAndActive(): void
	{
		$this->scriptReads();
		$this->db->fetchQueue[] = false;

		try {
			$this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), '');
		} catch (RestException $e) {
			// The empty fetchPieceRows still answers; only the SQL matters here.
		}

		$accountSql = $this->db->queries[1];
		$this->assertStringContainsString('entity = 3', $accountSql);
		$this->assertStringContainsString('active = 1', $accountSql);
		$this->assertStringContainsString("'411000'", $accountSql);
		$journalSql = $this->db->queries[2];
		$this->assertStringContainsString('entity = 3', $journalSql);
		$this->assertStringContainsString('active = 1', $journalSql);
		$this->assertStringContainsString("code = 'OD'", $journalSql);
	}

	public function testInsertFailureRollsBackTheWholePiece(): void
	{
		$this->scriptReads();
		// fiscal, accounts, journal, nextPieceNum read true; first INSERT fails.
		$this->db->queryResults = [true, true, true, true, false];

		try {
			$this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), '');
			$this->fail('Expected 500');
		} catch (RestException $e) {
			$this->assertSame(500, $e->getCode());
		}
		$this->assertSame(1, $this->db->begins);
		$this->assertSame(0, $this->db->commits);
		$this->assertSame(1, $this->db->rollbacks);
		$this->assertCount(0, $this->triggerCalls);
	}

	public function testTriggerFailureRollsBackTheWholePiece(): void
	{
		$this->scriptReads();
		$this->triggerResult = -1;

		try {
			$this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), '');
			$this->fail('Expected 500');
		} catch (RestException $e) {
			$this->assertSame(500, $e->getCode());
			$this->assertStringContainsString('trigger', $e->getMessage());
		}
		$this->assertSame(0, $this->db->commits);
		$this->assertSame(1, $this->db->rollbacks);
		$this->assertCount(1, $this->triggerCalls);
	}

	public function testUnknownAccountIsRefusedBeforeAnyWrite(): void
	{
		$this->db->fetchQueue = [
			$this->row(['date_start' => '2026-01-01 00:00:00', 'date_end' => '2026-12-31 23:59:59', 'statut' => 0]),
			false,
			// Only one of the two accounts exists.
			$this->row(['account_number' => '411000', 'label' => 'Clients']),
			false,
		];

		try {
			$this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), '');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('707000', $e->getMessage());
		}
		$this->assertSame(0, $this->db->begins);
	}

	public function testUnknownJournalIsRefusedBeforeAnyWrite(): void
	{
		$this->db->fetchQueue = [
			$this->row(['date_start' => '2026-01-01 00:00:00', 'date_end' => '2026-12-31 23:59:59', 'statut' => 0]),
			false,
			$this->row(['account_number' => '411000', 'label' => 'Clients']),
			$this->row(['account_number' => '707000', 'label' => 'Ventes']),
			false,
			false, // no journal row
		];

		try {
			$this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), '');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString("Unknown or inactive journal code 'OD'", $e->getMessage());
		}
		$this->assertSame(0, $this->db->begins);
	}

	public function testClosedFiscalPeriodIsRefusedBeforeAnyWrite(): void
	{
		$this->db->fetchQueue = [
			$this->row(['date_start' => '2026-01-01 00:00:00', 'date_end' => '2026-12-31 23:59:59', 'statut' => 1]),
			false,
		];

		try {
			$this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), 'blockedonclosed');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('closed fiscal period', $e->getMessage());
		}
		$this->assertSame(0, $this->db->begins);
	}

	public function testDateOutsideActivePeriodIsRefusedBeforeAnyWrite(): void
	{
		$this->db->fetchQueue = [
			$this->row(['date_start' => '2027-01-01 00:00:00', 'date_end' => '2027-12-31 23:59:59', 'statut' => 0]),
			false,
		];

		try {
			$this->accounting()->createJournalEntry($this->payload(), 3, $this->user(), '');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('not on an active fiscal period', $e->getMessage());
		}
		$this->assertSame(0, $this->db->begins);
	}

	public function testReusedPieceNumIsRefusedBeforeAnyWrite(): void
	{
		$this->scriptReads(false, 2);

		try {
			$this->accounting()->createJournalEntry($this->payload(['piece_num' => 7]), 3, $this->user(), '');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('piece_num 7 already exists', $e->getMessage());
		}
		$this->assertSame(0, $this->db->begins);
	}

	public function testExplicitPieceNumAndRefAreUsed(): void
	{
		$this->scriptReads(false, 0);
		$this->db->fetchQueue[] = $this->row(['id' => 42, 'piece_num' => 99]);
		$this->db->fetchQueue[] = $this->row(['id' => 43, 'piece_num' => 99]);
		$this->db->fetchQueue[] = false;

		$result = $this->accounting()->createJournalEntry(
			$this->payload(['piece_num' => 99, 'ref' => 'OD-99', 'journal_label' => 'Custom label']),
			3,
			$this->user(),
			''
		);

		$this->assertSame(99, $result['piece_num']);
		$this->assertSame('OD-99', $result['ref']);
		$this->assertSame('Custom label', $result['journal_label']);
		$inserts = array_values(array_filter($this->db->queries, fn (string $q): bool => str_starts_with($q, 'INSERT')));
		$this->assertStringContainsString(', 99,', $inserts[0]);
		$this->assertStringContainsString("'OD-99'", $inserts[0]);
		$this->assertStringContainsString("'Custom label'", $inserts[0]);
	}
}
