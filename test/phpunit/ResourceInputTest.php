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
 * Unit tests for the generic resource boundary validation.
 */
final class ResourceInputTest extends TestCase
{
	public function testProposalAcceptsNestedLinesAndMoneyMinorUnits(): void
	{
		$input = RestplusResourceInput::proposal();
		$errors = $input->collectErrors([
			'socid' => 7,
			'date' => '2026-12-20',
			'lines' => [['desc' => 'Line', 'subprice' => 1999, 'qty' => 2, 'tva_tx' => 20]],
		]);
		$this->assertSame([], $errors);
		$line = $input->normalizeLine(['desc' => 'Line', 'subprice' => 1999, 'qty' => 2]);
		$this->assertSame(19.99, $line['subprice']);
	}

	public function testProposalRequiresSocidAndRejectsUnknownFields(): void
	{
		$input = RestplusResourceInput::proposal();
		$errors = $input->collectErrors(['bogus' => 1]);
		$this->assertContains("Unknown field 'bogus'", $errors);
		$this->assertContains("Field 'socid' is mandatory", $errors);
	}

	public function testPaymentRequiresMandatoryFieldsAndPositiveAmount(): void
	{
		$input = RestplusResourceInput::payment();
		$errors = $input->collectErrors(['amount' => 0]);
		$this->assertContains("Field 'invoice_id' is mandatory", $errors);
		$this->assertContains("Field 'payment_mode_id' is mandatory", $errors);
		$this->assertContains("Field 'amount' must be a positive integer number of minor units", $errors);
	}

	public function testPaymentUpdateAcceptsPartialFieldsOnly(): void
	{
		$input = RestplusResourceInput::paymentUpdate();
		$this->assertSame([], $input->collectUpdateErrors(['num_payment' => 'CHQ-2']));
		$this->assertContains("Unknown field 'amount'", $input->collectUpdateErrors(['amount' => 100]));
	}

	public function testProductRequiresRef(): void
	{
		$input = RestplusResourceInput::product();
		$errors = $input->collectErrors(['label' => 'No ref']);
		$this->assertContains("Field 'ref' is mandatory", $errors);
	}

	public function testThirdpartyRequiresNomAndValidatesMoney(): void
	{
		$input = RestplusResourceInput::thirdparty();
		$errors = $input->collectErrors(['capital' => 12.5]);
		$this->assertContains("Field 'nom' is mandatory", $errors);
		$this->assertContains("Field 'capital' must be an integer number of minor units", $errors);
	}

	public function testExpenseValidatesLines(): void
	{
		$input = RestplusResourceInput::expense();
		$this->assertSame([], $input->collectErrors(['lines' => [['qty' => 2, 'up' => 1500, 'vatrate' => 20]]]));
		$errors = $input->collectErrors(['lines' => [['bogus' => 1]]]);
		$this->assertContains("Unknown field 'bogus' on line 0", $errors);
	}

	public function testBusinessExpenseRequiresLabelAmountDateAndPositiveAmount(): void
	{
		$input = RestplusResourceInput::businessExpense();
		$errors = $input->collectErrors(['amount' => 0]);
		$this->assertContains("Field 'label' is mandatory", $errors);
		$this->assertContains("Field 'date' is mandatory", $errors);
		$this->assertContains("Field 'amount' must be a positive integer number of minor units", $errors);
		$this->assertContains("Unknown field 'bogus'", $input->collectErrors(['label' => 'x', 'amount' => 100, 'date' => '2026-12-20', 'bogus' => 1]));
	}

	public function testBusinessExpenseAcceptsCreateAndUpdateShapes(): void
	{
		$input = RestplusResourceInput::businessExpense();
		$this->assertSame([], $input->collectErrors([
			'label' => 'Office chair',
			'amount' => 19999,
			'date' => '2026-12-20',
			'category' => 'Office',
			'project' => 3,
			'notes' => 'Replacement',
		]));
		$this->assertSame([], $input->collectUpdateErrors(['label' => 'Desk']));
		$this->assertContains("Field 'amount' must be a positive integer number of minor units", $input->collectUpdateErrors(['amount' => 0]));
	}

	public function testBusinessExpenseMoneyStaysExactMinorUnits(): void
	{
		$input = RestplusResourceInput::businessExpense();
		$this->assertSame([], $input->collectErrors(['label' => 'x', 'amount' => 12345, 'date' => '2026-12-20']));
		$this->assertContains("Field 'amount' must be an integer number of minor units", $input->collectErrors(['label' => 'x', 'amount' => 12.5, 'date' => '2026-12-20']));
	}

	public function testTaxRateRequiresCodeAndTaux(): void
	{
		$input = RestplusResourceInput::taxRate();
		$errors = $input->collectErrors(['active' => 1]);
		$this->assertContains("Field 'code' is mandatory", $errors);
		$this->assertContains("Field 'taux' is mandatory", $errors);
	}

	public function testContactRequiresLastnameAndRejectsUnknownFields(): void
	{
		$input = RestplusResourceInput::contact();
		$errors = $input->collectErrors(['firstname' => 'Jane', 'bogus' => 1]);
		$this->assertContains("Field 'lastname' is mandatory", $errors);
		$this->assertContains("Unknown field 'bogus'", $errors);
	}

	public function testContactAcceptsCoreFieldsAndNormalizesThem(): void
	{
		$input = RestplusResourceInput::contact();
		$data = [
			'socid' => '7',
			'lastname' => 'Doe',
			'firstname' => 'Jane',
			'email' => 'jane@acme.example',
			'phone_pro' => '+33100000001',
			'phone_perso' => '+33100000002',
			'phone_mobile' => '+33600000001',
			'ref_ext' => 'EXT-42',
		];
		$this->assertSame([], $input->collectErrors($data));
		$header = $input->normalizeHeader($data);
		$this->assertSame(7, $header['socid']);
		$this->assertSame('Doe', $header['lastname']);
		$this->assertSame('EXT-42', $header['ref_ext']);
	}

	public function testContactUpdateAcceptsPartialFieldsOnly(): void
	{
		$input = RestplusResourceInput::contact();
		$this->assertSame([], $input->collectUpdateErrors(['email' => 'jane@acme.example']));
		$this->assertContains("Unknown field 'nom'", $input->collectUpdateErrors(['nom' => 'ACME']));
	}
}
