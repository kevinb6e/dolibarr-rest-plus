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
 * Unit tests for the pure journal entry creation rules.
 */
final class JournalEntryTest extends TestCase
{
	private function validPayload(): array
	{
		return [
			'doc_date' => '2026-12-20',
			'doc_ref' => 'OD-2026-0001',
			'code_journal' => 'OD',
			'lines' => [
				['account_number' => '411000', 'label' => 'Client', 'debit' => 10000],
				['account_number' => '707000', 'label' => 'Vente', 'credit' => 10000],
			],
		];
	}

	public function testValidPayloadNormalizes(): void
	{
		$payload = RestplusJournalEntry::parse($this->validPayload());

		$this->assertSame('2026-12-20', $payload['doc_date']);
		$this->assertSame('OD-2026-0001', $payload['doc_ref']);
		$this->assertSame('manual', $payload['doc_type']);
		$this->assertSame('OD', $payload['code_journal']);
		$this->assertNull($payload['journal_label']);
		$this->assertNull($payload['piece_num']);
		$this->assertNull($payload['ref']);
		$this->assertCount(2, $payload['lines']);
		$this->assertSame(10000, $payload['lines'][0]['debit']);
		$this->assertSame(0, $payload['lines'][0]['credit']);
		$this->assertSame('Client', $payload['lines'][0]['label']);
	}

	public function testNonArrayBodyIsRejected(): void
	{
		try {
			RestplusJournalEntry::parse('nope');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testMandatoryFieldsAreCollectedInOnePass(): void
	{
		try {
			RestplusJournalEntry::parse([]);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$message = $e->getMessage();
			$this->assertStringContainsString("Field 'doc_date' is mandatory", $message);
			$this->assertStringContainsString("Field 'doc_ref' is mandatory", $message);
			$this->assertStringContainsString("Field 'code_journal' is mandatory", $message);
			$this->assertStringContainsString("Field 'lines' must be an array", $message);
		}
	}

	public function testUnknownFieldsAreRejected(): void
	{
		$data = $this->validPayload();
		$data['fk_doc'] = 12;
		$data['lines'][0]['montant'] = 5;

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString("Unknown field 'fk_doc'", $e->getMessage());
			$this->assertStringContainsString("Unknown field 'montant' on line 0", $e->getMessage());
		}
	}

	public function testUnbalancedPieceIsRejected(): void
	{
		$data = $this->validPayload();
		$data['lines'][1]['credit'] = 9999;

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('not balanced', $e->getMessage());
			$this->assertStringContainsString('10000 != total credit 9999', $e->getMessage());
		}
	}

	public function testLineWithBothSidesIsRejected(): void
	{
		$data = $this->validPayload();
		$data['lines'][0]['credit'] = 10000;

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString('one-sided', $e->getMessage());
		}
	}

	public function testLineWithoutAmountIsRejected(): void
	{
		$data = $this->validPayload();
		unset($data['lines'][0]['debit']);

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString('carries no amount', $e->getMessage());
		}
	}

	public function testNegativeAndFloatAmountsAreRejected(): void
	{
		$data = $this->validPayload();
		$data['lines'][0]['debit'] = -5;
		$data['lines'][1]['credit'] = 10.5;

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString("Field 'debit' on line 0 must be a non-negative integer", $e->getMessage());
			$this->assertStringContainsString("Field 'credit' on line 1 must be a non-negative integer", $e->getMessage());
		}
	}

	public function testFewerThanTwoLinesIsRejected(): void
	{
		$data = $this->validPayload();
		$data['lines'] = [$data['lines'][0]];

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString('at least 2 lines', $e->getMessage());
		}
	}

	public function testBadDateAndOverlongRefsAreRejected(): void
	{
		$data = $this->validPayload();
		$data['doc_date'] = 'not-a-date';
		$data['doc_ref'] = str_repeat('x', 301);
		$data['ref'] = str_repeat('y', 31);

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString("Field 'doc_date' must be a date", $e->getMessage());
			$this->assertStringContainsString("Field 'doc_ref' exceeds 300 characters", $e->getMessage());
			$this->assertStringContainsString("Field 'ref' exceeds 30 characters", $e->getMessage());
		}
	}

	public function testBadPieceNumIsRejected(): void
	{
		$data = $this->validPayload();
		$data['piece_num'] = 0;

		try {
			RestplusJournalEntry::parse($data);
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString("Field 'piece_num' must be a positive integer", $e->getMessage());
		}
	}

	public function testExternalUserIsRefused(): void
	{
		try {
			RestplusJournalEntry::assertInternalUser(42);
			$this->fail('Expected 403');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
		}
		RestplusJournalEntry::assertInternalUser(0);
		$this->addToAssertionCount(1);
	}

	public function testBlockedOnClosedModeRefusesClosedPeriod(): void
	{
		$periods = [
			['date_start' => '2025-01-01 00:00:00', 'date_end' => '2025-12-31 23:59:59', 'statut' => 1],
			['date_start' => '2026-01-01 00:00:00', 'date_end' => '2026-12-31 23:59:59', 'statut' => 0],
		];

		try {
			RestplusJournalEntry::assertDateOnOpenPeriod('2025-06-15', $periods, 'blockedonclosed');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('closed fiscal period', $e->getMessage());
		}

		// A day outside every closed period passes, even outside active ones:
		// this mirrors core validBookkeepingDate exactly.
		RestplusJournalEntry::assertDateOnOpenPeriod('2026-06-15', $periods, 'blockedonclosed');
		RestplusJournalEntry::assertDateOnOpenPeriod('2030-01-01', $periods, 'blockedonclosed');
		$this->addToAssertionCount(2);
	}

	public function testDefaultModeRequiresAnActivePeriod(): void
	{
		$periods = [
			['date_start' => '2026-01-01 00:00:00', 'date_end' => '2026-12-31 23:59:59', 'statut' => 0],
		];

		RestplusJournalEntry::assertDateOnOpenPeriod('2026-06-15', $periods, '');
		$this->addToAssertionCount(1);

		try {
			RestplusJournalEntry::assertDateOnOpenPeriod('2027-06-15', $periods, '');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertStringContainsString('not on an active fiscal period', $e->getMessage());
		}

		// No fiscal year configured at all refuses writes, like the core UI.
		try {
			RestplusJournalEntry::assertDateOnOpenPeriod('2026-06-15', [], '');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testOpenEndedActivePeriodAcceptsAnyLaterDay(): void
	{
		$periods = [
			['date_start' => '2026-01-01 00:00:00', 'date_end' => null, 'statut' => 0],
		];

		RestplusJournalEntry::assertDateOnOpenPeriod('2035-06-15', $periods, '');
		$this->addToAssertionCount(1);

		try {
			RestplusJournalEntry::assertDateOnOpenPeriod('2025-12-31', $periods, '');
			$this->fail('Expected 400');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testPeriodBoundariesAreInclusive(): void
	{
		$periods = [
			['date_start' => '2026-01-01 00:00:00', 'date_end' => '2026-12-31 23:59:59', 'statut' => 0],
		];

		RestplusJournalEntry::assertDateOnOpenPeriod('2026-01-01', $periods, '');
		RestplusJournalEntry::assertDateOnOpenPeriod('2026-12-31', $periods, '');
		$this->addToAssertionCount(2);
	}
}
