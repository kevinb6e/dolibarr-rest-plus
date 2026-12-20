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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

use Luracast\Restler\RestException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for RestplusCreditNote.
 *
 * No database. No Dolibarr. The source invoice rules guard a cross-entity
 * write primitive, so every refusal path is pinned here with stdClass
 * mocks standing in for the fetched Facture.
 */
final class CreditNoteTest extends TestCase
{
	private function source(array $props): object
	{
		return (object) array_merge([
			'id' => 42,
			'entity' => 1,
		'type' => 0,
		'socid' => 7,
	], $props);
	}

	public function testInternalUserPasses(): void
	{
		RestplusCreditNote::assertInternalUser(0);
		$this->addToAssertionCount(1);
	}

	public function testExternalUserIsRefused(): void
	{
		try {
			RestplusCreditNote::assertInternalUser(7);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
		}
	}

	public function testStandardInvoicePayloadPasses(): void
	{
		RestplusCreditNote::assertStandardInvoicePayload(['socid' => 7, 'type' => 0]);
		RestplusCreditNote::assertStandardInvoicePayload(['socid' => 7]);
		$this->addToAssertionCount(2);
	}

	public function testCreditNoteTypeOnInvoicePayloadIsRefused(): void
	{
		try {
			RestplusCreditNote::assertStandardInvoicePayload(['socid' => 7, 'type' => 2]);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('credit-notes', $e->getMessage());
		}
	}

	public function testSourceFieldOnInvoicePayloadIsRefused(): void
	{
		try {
			RestplusCreditNote::assertStandardInvoicePayload(['socid' => 7, 'fk_facture_source' => 42]);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testNonexistentSourceIsRefused(): void
	{
		try {
			RestplusCreditNote::assertSourceUsable(null, 7, 1, false);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('nonexistent', $e->getMessage());
		}
	}

	public function testCrossEntitySourceIsRefused(): void
	{
		try {
			RestplusCreditNote::assertSourceUsable($this->source(['entity' => 2]), 7, 1, true);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
			$this->assertStringContainsString('entity', $e->getMessage());
		}
	}

	public function testCreditNoteOfACreditNoteIsRefused(): void
	{
		try {
			RestplusCreditNote::assertSourceUsable($this->source(['type' => 2]), 7, 1, true);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testSourceOfAnotherThirdpartyIsRefused(): void
	{
		try {
			RestplusCreditNote::assertSourceUsable($this->source(['socid' => 8]), 7, 1, true);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('thirdparty', $e->getMessage());
		}
	}

	public function testSourceWithoutPayloadSocidSkipsTheThirdpartyCheck(): void
	{
		// The input validation reports the missing socid; the source rules
		// must not mask it with a misleading thirdparty mismatch.
		RestplusCreditNote::assertSourceUsable($this->source(['socid' => 8]), 0, 1, true);
		$this->addToAssertionCount(1);
	}

	public function testInvisibleSourceIsRefused(): void
	{
		try {
			RestplusCreditNote::assertSourceUsable($this->source([]), 7, 1, false);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
		}
	}

	public function testUsableSourcePasses(): void
	{
		RestplusCreditNote::assertSourceUsable($this->source([]), 7, 1, true);
		$this->addToAssertionCount(1);
	}

	public function testRefusedDeleteAnswers409(): void
	{
		foreach ([0, -1] as $result) {
			try {
				RestplusCreditNote::assertDeleteSucceeded($result, 'NotEradable');
				$this->fail('Expected RestException for result '.$result);
			} catch (RestException $e) {
				$this->assertSame(409, $e->getCode());
				$this->assertStringContainsString('NotEradable', $e->getMessage());
			}
		}
	}

	public function testSuccessfulDeletePasses(): void
	{
		RestplusCreditNote::assertDeleteSucceeded(1, '');
		$this->addToAssertionCount(1);
	}
}
