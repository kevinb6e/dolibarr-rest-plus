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
 * Unit tests for the accounting serializer whitelists.
 */
final class AccountingSerializerTest extends TestCase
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

	public function testJournalEntryOutputWhitelistMoneyAndDates(): void
	{
		$entry = $this->mock([
			'id' => 17,
			'piece_num' => 3,
			'ref' => 'FEC-3',
			'doc_date' => '2026-12-20',
			'doc_date_hour' => '2026-12-20 10:30:00',
			'doc_ref' => 'FA2612-0017',
			'thirdparty_code' => 'CUST01',
			'numero_compte' => '411000',
			'label_compte' => 'Customers',
			'label_operation' => 'Invoice line',
			'debit' => 120.5,
			'credit' => 0.0,
			'multicurrency_amount' => 12.345,
			'lettering_code' => null,
			'entity' => 1,
			'extraparams' => '{"internal":true}',
			'db' => new stdClass(),
		]);

		$out = $this->serializer->serializeJournalEntry($entry);

		$this->assertSame(17, $out['id']);
		$this->assertSame('2026-12-20', $out['doc_date']);
		$this->assertSame('2026-12-20T10:30:00Z', $out['doc_date_hour']);
		$this->assertSame(12050, $out['debit']);
		$this->assertSame(0, $out['credit']);
		$this->assertSame('12.345', $out['multicurrency_amount']);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertArrayNotHasKey('entity', $out);
		$this->assertArrayNotHasKey('extraparams', $out);
	}

	public function testAccountOutputWhitelist(): void
	{
		$account = $this->mock([
			'id' => 4,
			'account_number' => '512000',
			'label' => 'Bank',
			'pcg_type' => 'BANK',
			'fk_pcg_version' => 'PCG25',
			'active' => 1,
			'datec' => '2026-01-01 00:00:00',
			'fk_user_author' => 9,
			'db' => new stdClass(),
		]);

		$out = $this->serializer->serializeAccount($account);

		$this->assertSame(4, $out['id']);
		$this->assertSame('512000', $out['account_number']);
		$this->assertSame('2026-01-01T00:00:00Z', $out['datec']);
		$this->assertArrayNotHasKey('db', $out);
	}

	public function testBalanceOutputKeepsMinorIntegerUnits(): void
	{
		$balance = $this->mock([
			'account_id' => 4,
			'account_number' => '512000',
			'label' => 'Bank',
			'date_from' => '2026-01-01',
			'date_to' => null,
			'debit' => 12345,
			'credit' => 2345,
			'balance' => 10000,
		]);

		$out = $this->serializer->serializeAccountBalance($balance);

		$this->assertSame(12345, $out['debit']);
		$this->assertSame(2345, $out['credit']);
		$this->assertSame(10000, $out['balance']);
		$this->assertSame('2026-01-01', $out['date_from']);
		$this->assertNull($out['date_to']);
	}

	public function testTrialBalanceRowAndBankLineShapes(): void
	{
		$row = $this->mock([
			'account_number' => '411000',
			'label' => 'Customers',
			'debit' => 5000,
			'credit' => 2000,
			'balance' => 3000,
			'db' => new stdClass(),
		]);
		$out = $this->serializer->serializeTrialBalanceRow($row);
		$this->assertSame(5000, $out['debit']);
		$this->assertSame(3000, $out['balance']);
		$this->assertArrayNotHasKey('db', $out);

		$line = $this->mock([
			'id' => 21,
			'datec' => '2026-12-20 09:00:00',
			'dateo' => '2026-12-20',
			'datev' => '2026-12-20',
			'amount' => 99.99,
			'label' => 'Transfer',
			'fk_account' => 2,
			'fk_type' => 'VIR',
			'rappro' => 1,
			'note' => 'secret note',
			'db' => new stdClass(),
		]);
		$lineOut = $this->serializer->serializeBankLine($line);
		$this->assertSame(9999, $lineOut['amount']);
		$this->assertSame('2026-12-20T00:00:00Z', $lineOut['dateo']);
		$this->assertArrayNotHasKey('db', $lineOut);
		$this->assertArrayNotHasKey('note', $lineOut);
	}
}
