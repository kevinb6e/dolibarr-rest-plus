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
 * Unit tests for the order status mapping of RestplusListQuery.
 *
 * No database. No Dolibarr. The status names are the bridge vocabulary,
 * mapped on the Commande status constants (draft 0, validated 1,
 * closed 3, canceled -1).
 */
final class OrderListQueryTest extends TestCase
{
	public function testEmptyStatusReturnsNoFilter(): void
	{
		$this->assertSame('', RestplusListQuery::orderStatusSql(''));
		$this->assertSame('', RestplusListQuery::orderStatusSql('   '));
	}

	public function testStatusNamesMapToCoreConstants(): void
	{
		$this->assertSame(' AND t.fk_statut IN (0)', RestplusListQuery::orderStatusSql('draft'));
		$this->assertSame(' AND t.fk_statut IN (1)', RestplusListQuery::orderStatusSql('validated'));
		$this->assertSame(' AND t.fk_statut IN (3)', RestplusListQuery::orderStatusSql('closed'));
		$this->assertSame(' AND t.fk_statut IN (-1)', RestplusListQuery::orderStatusSql('cancelled'));
	}

	public function testStatusNamesAreCaseInsensitive(): void
	{
		$this->assertSame(' AND t.fk_statut IN (1)', RestplusListQuery::orderStatusSql('Validated'));
	}

	public function testUnknownStatusThrows400(): void
	{
		// A typo must not silently return an unfiltered list.
		try {
			RestplusListQuery::orderStatusSql('bogus');
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('status', $e->getMessage());
		}
	}
}
