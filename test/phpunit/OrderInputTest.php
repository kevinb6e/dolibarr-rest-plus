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
 * Unit tests for RestplusOrderInput.
 *
 * No database. No Dolibarr. The boundary rules are pure: whitelist
 * rejection, collected errors, type checks and value normalization.
 */
final class OrderInputTest extends TestCase
{
	private RestplusOrderInput $input;

	protected function setUp(): void
	{
		$this->input = new RestplusOrderInput();
	}

	public function testNonArrayBodyIsRejected(): void
	{
		$this->assertSame(['Request body must be a JSON object'], $this->input->collectErrors('nope'));
	}

	public function testUnknownHeaderFieldIsCollected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'unknown_field_xyz' => 1]);

		$this->assertContains("Unknown field 'unknown_field_xyz'", $errors);
	}

	public function testIdFieldIsForbidden(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'id' => 42]);

		$this->assertContains('Creating with id field is forbidden', $errors);
	}

	public function testSocidIsMandatoryOnCreate(): void
	{
		$errors = $this->input->collectErrors(['ref_client' => 'PO-1']);

		$this->assertContains("Field 'socid' is mandatory", $errors);
	}

	public function testSocidMustBePositiveOnCreate(): void
	{
		$errors = $this->input->collectErrors(['socid' => 0]);

		$this->assertContains("Field 'socid' must be a positive integer", $errors);
	}

	public function testValidCreatePayloadHasNoErrors(): void
	{
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'ref_client' => 'PO-1',
			'date_commande' => '2026-12-20 14:30:00',
			'delivery_date' => 1797777000,
			'note_private' => 'note',
			'lines' => [
				['desc' => 'Line 1', 'subprice' => 10000, 'qty' => 2, 'tva_tx' => 20],
			],
		]);

		$this->assertSame([], $errors);
	}

	public function testUnknownLineFieldIsCollectedWithIndex(): void
	{
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'lines' => [
				['desc' => 'Line 1', 'bad_field' => 1],
			],
		]);

		$this->assertContains("Unknown field 'bad_field' on line 0", $errors);
	}

	public function testLineMustBeAnObject(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'lines' => ['nope']]);

		$this->assertContains('Line 0 must be an object', $errors);
	}

	public function testLinesMustBeAnArray(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'lines' => 'nope']);

		$this->assertContains("Field 'lines' must be an array", $errors);
	}

	public function testMoneyAsFloatIsRejected(): void
	{
		// Floats at the boundary would reintroduce the rounding errors the invariant kills.
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'lines' => [
				['desc' => 'Line 1', 'subprice' => 19.99],
			],
		]);

		$this->assertContains("Field 'subprice' on line 0 must be an integer number of minor units", $errors);
	}

	public function testInvalidDateIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'date_commande' => 'not-a-date']);

		$this->assertContains("Field 'date_commande' must be a date (epoch, Y-m-d H:i:s, or ISO 8601)", $errors);
	}

	public function testInvalidIntIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'fk_project' => 'abc']);

		$this->assertContains("Field 'fk_project' must be an integer", $errors);
	}

	public function testUpdateCollectsNoMandatoryErrors(): void
	{
		$this->assertSame([], $this->input->collectUpdateErrors(['note_public' => 'hello']));
		$this->assertSame([], $this->input->collectUpdateErrors([]));
	}

	public function testUpdateStillRejectsUnknownFieldsAndBadTypes(): void
	{
		$errors = $this->input->collectUpdateErrors(['unknown_field_xyz' => 1, 'socid' => -3]);

		$this->assertContains("Unknown field 'unknown_field_xyz'", $errors);
		$this->assertContains("Field 'socid' must be a positive integer", $errors);
	}

	public function testUpdateValidatesProvidedLines(): void
	{
		$errors = $this->input->collectUpdateErrors([
			'lines' => [
				['desc' => 'Line 1', 'bad_field' => 1],
			],
		]);

		$this->assertContains("Unknown field 'bad_field' on line 0", $errors);
	}

	public function testNormalizeHeaderConvertsMoneyAndDates(): void
	{
		$header = $this->input->normalizeHeader([
			'socid' => '7',
			'deposit_percent' => '30.5',
			'date_commande' => '2026-12-20 14:30:00',
			'note_private' => 'note',
			'lines' => [['desc' => 'ignored']],
		]);

		$this->assertSame(7, $header['socid']);
		$this->assertSame(30.5, $header['deposit_percent']);
		$this->assertSame(1797777000, $header['date_commande']);
		$this->assertSame('note', $header['note_private']);
		$this->assertArrayNotHasKey('lines', $header);
	}

	public function testNormalizeLineConvertsMoneyToMajorUnits(): void
	{
		$line = $this->input->normalizeLine([
			'desc' => 'Line 1',
			'subprice' => 10000,
			'qty' => '2',
			'tva_tx' => 20,
			'pa_ht' => 5000,
		]);

		$this->assertSame(100.0, $line['subprice']);
		$this->assertSame(2.0, $line['qty']);
		$this->assertSame(20.0, $line['tva_tx']);
		$this->assertSame(50.0, $line['pa_ht']);
		$this->assertSame('Line 1', $line['desc']);
	}

	public function testNormalizeSkipsNullAndUnknownValues(): void
	{
		$header = $this->input->normalizeHeader(['socid' => 7, 'note_private' => null, 'unknown' => 1]);

		$this->assertSame(['socid' => 7], $header);
	}

	public function testHeaderTypeReturnsBoundaryType(): void
	{
		$this->assertSame(RestplusOrderInput::TYPE_INT, $this->input->headerType('socid'));
		$this->assertSame(RestplusOrderInput::TYPE_DATE, $this->input->headerType('date_commande'));
		$this->assertSame(RestplusOrderInput::TYPE_STRING, $this->input->headerType('note_private'));
		$this->assertSame(RestplusOrderInput::TYPE_STRING, $this->input->headerType('unknown_field'));
	}
}
