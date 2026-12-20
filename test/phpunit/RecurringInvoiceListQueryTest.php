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
 * Unit tests for the recurring invoice rules of DolibridgeListQuery.
 *
 * No database. No Dolibarr. The status mapping is pure boundary logic.
 */
final class RecurringInvoiceListQueryTest extends TestCase
{
	public function testEmptyStatusProducesNoFilter(): void
	{
		$this->assertSame('', DolibridgeListQuery::recurringInvoiceStatusSql(''));
		$this->assertSame('', DolibridgeListQuery::recurringInvoiceStatusSql('   '));
	}

	public function testDraftFiltersOnMissingFrequency(): void
	{
		// A draft is a template that never got a frequency, whatever its suspended flag.
		$this->assertSame(' AND t.frequency IS NULL', DolibridgeListQuery::recurringInvoiceStatusSql('draft'));
	}

	public function testActiveFiltersOnSuspendedFlagAndFrequency(): void
	{
		$this->assertSame(
			' AND t.suspended = 0 AND t.frequency IS NOT NULL',
			DolibridgeListQuery::recurringInvoiceStatusSql('active')
		);
	}

	public function testSuspendedFiltersOnSuspendedFlagAndFrequency(): void
	{
		$this->assertSame(
			' AND t.suspended = 1 AND t.frequency IS NOT NULL',
			DolibridgeListQuery::recurringInvoiceStatusSql('suspended')
		);
	}

	public function testStatusNameIsCaseInsensitive(): void
	{
		$this->assertSame(' AND t.frequency IS NULL', DolibridgeListQuery::recurringInvoiceStatusSql('DRAFT'));
	}

	public function testUnknownStatusIsRejected(): void
	{
		// An unknown value would silently return the whole list as if it were the filtered one.
		$this->expectException(\Luracast\Restler\RestException::class);
		DolibridgeListQuery::recurringInvoiceStatusSql('bogus');
	}
}
