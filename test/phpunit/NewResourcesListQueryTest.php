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
 * Unit tests for the status filters of the new list endpoints.
 */
final class NewResourcesListQueryTest extends TestCase
{
	public function testProposalStatusMap(): void
	{
		$this->assertSame(' AND t.fk_statut = 0', RestplusListQuery::proposalStatusSql('draft'));
		$this->assertSame(' AND t.fk_statut = 1', RestplusListQuery::proposalStatusSql('validated'));
		$this->assertSame(' AND t.fk_statut = 2', RestplusListQuery::proposalStatusSql('signed'));
		$this->assertSame(' AND t.fk_statut = 3', RestplusListQuery::proposalStatusSql('refused'));
		$this->assertSame(' AND t.fk_statut = 4', RestplusListQuery::proposalStatusSql('billed'));
		$this->assertSame('', RestplusListQuery::proposalStatusSql(''));
	}

	public function testExpenseStatusMap(): void
	{
		$this->assertSame(' AND t.fk_statut = 0', RestplusListQuery::expenseStatusSql('draft'));
		$this->assertSame(' AND t.fk_statut = 2', RestplusListQuery::expenseStatusSql('validated'));
		$this->assertSame(' AND t.fk_statut = 5', RestplusListQuery::expenseStatusSql('approved'));
		$this->assertSame(' AND t.fk_statut = 6', RestplusListQuery::expenseStatusSql('paid'));
		$this->assertSame(' AND t.fk_statut = 99', RestplusListQuery::expenseStatusSql('refused'));
	}

	public function testProductStatusMap(): void
	{
		$this->assertSame(' AND t.tosell = 1', RestplusListQuery::productStatusSql('active'));
		$this->assertSame(' AND t.tosell = 0', RestplusListQuery::productStatusSql('inactive'));
	}

	public function testUnknownStatusThrows400(): void
	{
		foreach (['proposalStatusSql', 'expenseStatusSql', 'productStatusSql'] as $method) {
			try {
				RestplusListQuery::$method('bogus');
				$this->fail('Expected RestException for '.$method);
			} catch (RestException $e) {
				$this->assertSame(400, $e->getCode());
			}
		}
	}
}
