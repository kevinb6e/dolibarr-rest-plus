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
 * Unit tests for RestplusRecurringInvoiceInput.
 *
 * No database. No Dolibarr. The class under test is pure boundary logic,
 * so every acceptance rule of the recurring invoice endpoints is checked here.
 */
final class RecurringInvoiceInputTest extends TestCase
{
	private RestplusRecurringInvoiceInput $input;

	protected function setUp(): void
	{
		$this->input = new RestplusRecurringInvoiceInput();
	}

	public function testValidCreatePayloadCollectsNoError(): void
	{
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'title' => 'Monthly retainer',
			'frequency' => 1,
			'unit_frequency' => 'm',
			'date_when' => '2027-01-01 00:00:00',
			'nb_gen_max' => 12,
			'auto_validate' => 1,
			'generate_pdf' => 1,
			'note_public' => 'Hello',
			'lines' => [
				['desc' => 'Line one', 'subprice' => 1999, 'qty' => 2, 'tva_tx' => 20],
				['desc' => 'Line two', 'subprice' => 500, 'qty' => 1.5, 'fk_product' => 3, 'date_start_fill' => 1],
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
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'bogus' => 1]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString("Unknown field 'bogus'", $errors[0]);
	}

	public function testIdFieldIsForbidden(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'id' => 42]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('id', $errors[0]);
	}

	public function testMissingSocidIsRejected(): void
	{
		$errors = $this->input->collectErrors(['title' => 'T']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('socid', $errors[0]);
	}

	public function testNonPositiveSocidIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 0, 'title' => 'T']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('socid', $errors[0]);
	}

	public function testMissingTitleIsRejected(): void
	{
		// The titre column is NOT NULL in llx_facture_rec, so the boundary must require it.
		$errors = $this->input->collectErrors(['socid' => 7]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('title', $errors[0]);
	}

	public function testEmptyTitleIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => '   ']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('title', $errors[0]);
	}

	public function testFrequencyWithoutUnitIsRejected(): void
	{
		// Core setFrequencyAndUnit refuses the same combination, so the boundary mirrors it.
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'frequency' => 3]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('unit_frequency', $errors[0]);
	}

	public function testUnknownUnitFrequencyIsRejected(): void
	{
		// The core form only offers day, month and year.
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'frequency' => 1, 'unit_frequency' => 'w']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('unit_frequency', $errors[0]);
	}

	public function testUnknownLineFieldIsRejectedWithLineIndex(): void
	{
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'title' => 'T',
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
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'lines' => 'not-an-array']);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('lines', $errors[0]);

		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'lines' => ['not-an-object']]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('Line 0', $errors[0]);
	}

	public function testAllErrorsAreCollectedInOnePass(): void
	{
		// The consumer fixes the payload in one iteration, so no error may be dropped.
		$errors = $this->input->collectErrors([
			'bogus_header' => 1,
			'frequency' => 2,
			'lines' => [
				['subprice' => 'abc', 'bogus_line' => 1],
				['qty' => 'x'],
			],
		]);

		$joined = implode("\n", $errors);
		$this->assertStringContainsString('bogus_header', $joined);
		$this->assertStringContainsString('socid', $joined);
		$this->assertStringContainsString('title', $joined);
		$this->assertStringContainsString('unit_frequency', $joined);
		$this->assertStringContainsString('subprice', $joined);
		$this->assertStringContainsString('bogus_line', $joined);
		$this->assertStringContainsString('qty', $joined);
		$this->assertCount(7, $errors);
	}

	public function testMoneyFieldsMustBeIntegerMinorUnits(): void
	{
		// A float at the boundary would reintroduce the rounding errors the invariant exists to kill.
		$errors = $this->input->collectErrors([
			'socid' => 7,
			'title' => 'T',
			'lines' => [['desc' => 'x', 'subprice' => 19.99]],
		]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('subprice', $errors[0]);

		$errors = $this->input->collectErrors([
			'socid' => 7,
			'title' => 'T',
			'lines' => [['desc' => 'x', 'pa_ht' => 10.5]],
		]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('pa_ht', $errors[0]);
	}

	public function testNumericStringsAreAcceptedForIntAndMoney(): void
	{
		// JSON decoders and form encoders disagree on int typing, so numeric strings stay valid.
		$errors = $this->input->collectErrors([
			'socid' => '7',
			'title' => 'T',
			'frequency' => '1',
			'unit_frequency' => 'm',
			'lines' => [['subprice' => '1999', 'fk_product' => '3']],
		]);

		$this->assertSame([], $errors);
	}

	public function testDateFieldsAcceptLiberalFormats(): void
	{
		foreach ([1766000000, '1766000000', '2026-12-17 14:30:00', '2026-12-17T14:30:00Z', '2026-12-17'] as $value) {
			$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'date_when' => $value]);
			$this->assertSame([], $errors, 'Failed for value '.var_export($value, true));
		}
	}

	public function testInvalidDateIsRejected(): void
	{
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'date_when' => 'not-a-date']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('date_when', $errors[0]);
	}

	public function testNullValuesAreTreatedAsAbsent(): void
	{
		// Omitting a key and sending null must behave the same for optional fields.
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'note_public' => null, 'date_when' => null]);

		$this->assertSame([], $errors);
	}

	public function testUpdateValidationRequiresNoMandatoryField(): void
	{
		// A partial update sends only the fields that change.
		$errors = $this->input->collectUpdateErrors(['note_public' => 'New note']);
		$this->assertSame([], $errors);

		$errors = $this->input->collectUpdateErrors([]);
		$this->assertSame([], $errors);
	}

	public function testUpdateValidationStillRejectsUnknownFieldsAndBadTypes(): void
	{
		$errors = $this->input->collectUpdateErrors(['bogus' => 1]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString("Unknown field 'bogus'", $errors[0]);

		$errors = $this->input->collectUpdateErrors(['socid' => 0]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('socid', $errors[0]);

		$errors = $this->input->collectUpdateErrors(['title' => '']);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('title', $errors[0]);

		$errors = $this->input->collectUpdateErrors(['lines' => [['subprice' => 19.99]]]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('subprice', $errors[0]);
	}

	public function testUpdateValidationRequiresUnitWithFrequency(): void
	{
		// The frequency cross-check runs in both modes: an update that sets a
		// frequency without a unit would store a template core cannot schedule.
		$errors = $this->input->collectUpdateErrors(['frequency' => 3]);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString('unit_frequency', $errors[0]);

		$this->assertSame([], $this->input->collectUpdateErrors(['frequency' => 3, 'unit_frequency' => 'm']));
	}

	public function testNormalizeHeaderConvertsDatesToEpoch(): void
	{
		$header = $this->input->normalizeHeader(['socid' => 7, 'title' => 'T', 'date_when' => '2026-12-20 14:30:00']);

		$this->assertSame(gmmktime(14, 30, 0, 12, 20, 2026), $header['date_when']);
		$this->assertSame(7, $header['socid']);
		$this->assertSame('T', $header['title']);
	}

	public function testNormalizeHeaderSkipsLinesAndNullValues(): void
	{
		$header = $this->input->normalizeHeader([
			'socid' => 7,
			'title' => 'T',
			'note_public' => null,
			'lines' => [['desc' => 'x']],
		]);

		$this->assertArrayNotHasKey('lines', $header);
		$this->assertArrayNotHasKey('note_public', $header);
		$this->assertSame(['socid' => 7, 'title' => 'T'], $header);
	}

	public function testNormalizeLineConvertsMoneyToMajorUnits(): void
	{
		// Dolibarr stores major units. The single conversion happens here, at the edge.
		$line = $this->input->normalizeLine([
			'desc' => 'Line one',
			'subprice' => 1999,
			'pa_ht' => 500,
			'qty' => '2.5',
			'fk_product' => '3',
			'date_start_fill' => 1,
		]);

		$this->assertSame(19.99, $line['subprice']);
		$this->assertSame(5.00, $line['pa_ht']);
		$this->assertSame(2.5, $line['qty']);
		$this->assertSame(3, $line['fk_product']);
		$this->assertSame(1, $line['date_start_fill']);
		$this->assertSame('Line one', $line['desc']);
	}

	public function testArrayTitleYieldsOnlyTheTypeError(): void
	{
		// A (string) cast on an array emits a warning, and failOnWarning turns it
		// into a suite failure. The is_scalar guard keeps the single type error.
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => ['not-a-string']]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('title', $errors[0]);

		$errors = $this->input->collectUpdateErrors(['title' => ['not-a-string']]);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('title', $errors[0]);
	}

	public function testNotePrivateIsNotAccepted(): void
	{
		// The serializer never exposes note_private on this resource, so the
		// boundary must not accept a value the client can never read back.
		$errors = $this->input->collectErrors(['socid' => 7, 'title' => 'T', 'note_private' => 'secret']);

		$this->assertCount(1, $errors);
		$this->assertStringContainsString("Unknown field 'note_private'", $errors[0]);
	}
}
