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
 * Unit tests for RestplusInvoiceDelete.
 *
 * No database. No Dolibarr. The draft-only rule protects validated
 * invoices from erasure, so every refusal path is pinned here.
 */
final class InvoiceDeleteTest extends TestCase
{
	public function testDraftStatusPasses(): void
	{
		RestplusInvoiceDelete::assertDraftStatus(RestplusInvoiceDelete::STATUS_DRAFT);
		$this->addToAssertionCount(1);
	}

	public function testNonDraftStatusesAreRefused(): void
	{
		// 1 validated, 2 paid, 3 cancelled. None of them may be erased.
		foreach (array(1, 2, 3) as $statut) {
			try {
				RestplusInvoiceDelete::assertDraftStatus($statut);
				$this->fail('Expected RestException for statut '.$statut);
			} catch (RestException $e) {
				$this->assertSame(409, $e->getCode());
				$this->assertStringContainsString('draft', $e->getMessage());
			}
		}
	}

	public function testRefusedDeleteAnswers409(): void
	{
		foreach (array(0, -1) as $result) {
			try {
				RestplusInvoiceDelete::assertDeleteSucceeded($result, 'ErrorDelete');
				$this->fail('Expected RestException for result '.$result);
			} catch (RestException $e) {
				$this->assertSame(409, $e->getCode());
				$this->assertStringContainsString('ErrorDelete', $e->getMessage());
			}
		}
	}

	public function testSuccessfulDeletePasses(): void
	{
		RestplusInvoiceDelete::assertDeleteSucceeded(1, '');
		$this->addToAssertionCount(1);
	}
}
