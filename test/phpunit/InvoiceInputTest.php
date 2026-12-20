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
 * Unit tests for RestplusInvoiceInput.
 *
 * No database. No Dolibarr. The class under test is pure boundary logic,
 * so every acceptance rule of the create endpoint is checked here.
 */
final class InvoiceInputTest extends TestCase
{
	private RestplusInvoiceInput $input;

	protected function setUp(): void
	{
		$this->input = new RestplusInvoiceInput();
	}

	public function testValidPayloadCollectsNoError(): void
	{
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'date' => '2026-12-20 14:30:00',
			'ref_client' => 'CMD-42',
			'note_public' => 'Hello',
			'total_ht' => 1000,
			'lines' => [
				['desc' => 'Line one', 'subprice' => 1999, 'qty' => 2, 'tva_tx' => 20],
				['desc' => 'Line two', 'subprice' => 500, 'qty' => 1.5, 'fk_product' => 3],
			],
		]);

		$this->assertSame([], $errors);
	}

	public function testNonArrayBodyIsRejected(): void
	{
		$errors = $this->input->collectErrors('not-an-array');

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('JSON object', $errors[0]);
	}

	public function testUnknownHeaderFieldIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'bogus' => 1]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString("Unknown field 'bogus'", $errors[0]);
	}

	public function testIdFieldIsForbidden(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'id' => 42]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('id', $errors[0]);
	}

	public function testMissingSocidIsRejected(): void
	{
		$errors = $this->input->collectErrors(['ref_client' => 'CMD-42']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('socid', $errors[0]);
	}

	public function testNonPositiveSocidIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 0]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('socid', $errors[0]);
	}

	public function testUnknownLineFieldIsRejectedWithLineIndex(): void
	{
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'lines' => [
				['desc' => 'Ok', 'subprice' => 100],
				['desc' => 'Ko', 'subprice' => 100, 'bogus' => 1],
			],
		]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString("Unknown field 'bogus'", $errors[0]);
		$this->assertStringContainsString('line 1', $errors[0]);
	}

	public function testLinesMustBeAnArrayOfObjects(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'lines' => 'not-an-array']);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('lines', $errors[0]);

		$errors = $this->input->collectErrors(['socid' => 7, 'lines' => ['not-an-object']]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('Line 0', $errors[0]);
	}

	public function testAllErrorsAreCollectedInOnePass(): void
	{
		// The consumer fixes the payload in one iteration, so no error may be dropped.
		$errors = $this->input->collectErrors([
			'bogus_header' => 1,
			'total_ht' => 10.5,
			'lines' => [
				['subprice' => 'abc', 'bogus_line' => 1],
				['qty' => 'x'],
			],
		]);

		$this->assertCount(6, $errors);
		$joined = implode("\n", $errors);
		$this->assertStringContainsString('bogus_header', $joined);
		$this->assertStringContainsString('total_ht', $joined);
		$this->assertStringContainsString('socid', $joined);
		$this->assertStringContainsString('subprice', $joined);
		$this->assertStringContainsString('bogus_line', $joined);
		$this->assertStringContainsString('qty', $joined);
	}

	public function testMoneyFieldsMustBeIntegerMinorUnits(): void
	{
		// A float at the boundary would reintroduce rounding errors the invariant exists to kill.
		$errors = $this->input->collectErrors(['socid' => 7, 'total_ht' => 19.99]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('total_ht', $errors[0]);

		$errors = $this->input->collectErrors([
			'socid' => 7,
			'lines' => [['desc' => 'x', 'subprice' => 19.99]],
		]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('subprice', $errors[0]);
	}

	public function testIntFieldsRejectNonIntegers(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'fk_projet' => 1.5]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('fk_projet', $errors[0]);

		$errors = $this->input->collectErrors(['socid' => 7, 'fk_projet' => 'abc']);
		$this->assertCount(1, $errors);
	}

	public function testNumericStringsAreAcceptedForIntAndMoney(): void
	{
		// JSON decoders and form encoders disagree on int typing, so numeric strings stay valid.
		$errors = $this->input->collectErrors([
			'socid' => '7',
			'total_ht' => '1999',
			'lines' => [['subprice' => '1999', 'fk_product' => '3']],
		]);

		$this->assertSame([], $errors);
	}

	public function testDateFieldsAcceptLiberalFormats(): void
	{
		foreach ([1766000000, '1766000000', '2026-12-17 14:30:00', '2026-12-17T14:30:00Z', '2026-12-17'] as $value) {
			$errors = $this->input->collectErrors(['socid' => 7, 'date' => $value]);
			$this->assertSame([], $errors, 'Failed for value '.var_export($value, true));
		}
	}

	public function testInvalidDateIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'date' => 'not-a-date']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('date', $errors[0]);
	}

	public function testNullValuesAreTreatedAsAbsent(): void
	{
		// Omitting a key and sending null must behave the same for optional fields.
		$errors = $this->input->collectErrors(['socid' => 7, 'note_public' => null, 'date' => null]);

		$this->assertSame([], $errors);
	}

	public function testNormalizeHeaderConvertsMoneyToMajorUnits(): void
	{
		// Dolibarr stores major units. The single conversion happens here, at the edge.
		$header = $this->input->normalizeHeader(['socid' => 7, 'total_ht' => 1999, 'total_ttc' => '2400']);

		$this->assertSame(19.99, $header['total_ht']);
		$this->assertSame(24.00, $header['total_ttc']);
		$this->assertSame(7, $header['socid']);
	}

	public function testNormalizeHeaderConvertsDatesToEpoch(): void
	{
		$header = $this->input->normalizeHeader(['socid' => 7, 'date' => '2026-12-20 14:30:00']);

		$this->assertSame(gmmktime(14, 30, 0, 12, 20, 2026), $header['date']);
	}

	public function testNormalizeHeaderSkipsLinesAndNullValues(): void
	{
		$header = $this->input->normalizeHeader([
			'socid' => 7,
			'note_public' => null,
			'lines' => [['desc' => 'x']],
		]);

		$this->assertArrayNotHasKey('lines', $header);
		$this->assertArrayNotHasKey('note_public', $header);
		$this->assertSame(['socid' => 7], $header);
	}

	public function testNormalizeLineConvertsMoneyAndDates(): void
	{
		$line = $this->input->normalizeLine([
			'desc' => 'Line one',
			'subprice' => 1999,
			'qty' => '2.5',
			'date_start' => '2026-12-01',
			'fk_product' => '3',
		]);

		$this->assertSame(19.99, $line['subprice']);
		$this->assertSame(2.5, $line['qty']);
		$this->assertSame(gmmktime(0, 0, 0, 12, 1, 2026), $line['date_start']);
		$this->assertSame(3, $line['fk_product']);
		$this->assertSame('Line one', $line['desc']);
	}

	public function testStringFieldsRejectNonStringScalars(): void
	{
		// A JSON int or bool on a string field is a client bug, not a coercion case.
		foreach ([42, 1.5, true] as $value) {
			$errors = $this->input->collectErrors(['socid' => 7, 'ref_client' => $value]);
			$this->assertCount(1, $errors, 'Failed for '.var_export($value, true));
			$this->assertStringContainsString('ref_client', $errors[0]);
		}

		$this->assertSame([], $this->input->collectErrors(['socid' => 7, 'ref_client' => 'CMD-42']));
	}

	public function testIntFieldsRejectValuesBeyondTheIntegerRange(): void
	{
		// An out-of-range numeric string would clamp silently on the (int) cast.
		$overflow = ((string) PHP_INT_MAX).'0';
		$errors = $this->input->collectErrors(['socid' => 7, 'fk_projet' => $overflow]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('fk_projet', $errors[0]);

		$errors = $this->input->collectErrors(['socid' => 7, 'fk_projet' => '-'.$overflow]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('fk_projet', $errors[0]);

		// The range edges themselves stay valid.
		$this->assertSame([], $this->input->collectErrors(['socid' => 7, 'fk_projet' => (string) PHP_INT_MAX]));
		$this->assertSame([], $this->input->collectErrors(['socid' => 7, 'fk_projet' => (string) PHP_INT_MIN]));
	}

	public function testLinesNullIsRejected(): void
	{
		// isset() reads null as absent, so lines:null used to skip the line
		// validation entirely and create an invoice with no lines silently.
		$errors = $this->input->collectErrors(['socid' => 7, 'lines' => null]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('lines', $errors[0]);
	}

	public function testDateFieldsRejectFloatEpochs(): void
	{
		// A float epoch truncates on the cast, so the boundary refuses floats outright.
		foreach ([1766000000.0, 1766000000.5] as $value) {
			$errors = $this->input->collectErrors(['socid' => 7, 'date' => $value]);
			$this->assertCount(1, $errors, 'Failed for '.var_export($value, true));
			$this->assertStringContainsString('date', $errors[0]);
		}
	}
}
