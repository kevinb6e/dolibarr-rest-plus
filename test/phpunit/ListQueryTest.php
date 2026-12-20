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
 * Unit tests for RestplusListQuery.
 *
 * No database. No Dolibarr. The class carries every list boundary rule
 * (include parsing, paging normalization, sort whitelist, status mapping,
 * paging URLs) so the API class stays a thin SQL wrapper.
 */
final class ListQueryTest extends TestCase
{
	private const SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'date' => 't.date',
	];

	public function testEmptyIncludeReturnsEmptyList(): void
	{
		$this->assertSame([], RestplusListQuery::parseInclude('', ['lines', 'thirdparty']));
	}

	public function testIncludeParsesCommaSeparatedValues(): void
	{
		$this->assertSame(
			['lines', 'thirdparty'],
			RestplusListQuery::parseInclude('lines,thirdparty', ['lines', 'thirdparty'])
		);
	}

	public function testIncludeTrimsSpacesAndDropsEmptySegments(): void
	{
		$this->assertSame(
			['lines'],
			RestplusListQuery::parseInclude(' lines , ,', ['lines', 'thirdparty'])
		);
	}

	public function testUnknownIncludeThrows400(): void
	{
		// A typo in include must not silently return an unembedded resource.
		try {
			RestplusListQuery::parseInclude('lines,linez', ['lines', 'thirdparty']);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('linez', $e->getMessage());
		}
	}

	public function testNegativePageFallsBackToZero(): void
	{
		$this->assertSame(0, RestplusListQuery::normalizePage(-3));
		$this->assertSame(2, RestplusListQuery::normalizePage(2));
	}

	public function testPageSizeDefaultsWhenAbsentOrNonPositive(): void
	{
		// GETPOSTINT reads an absent parameter as 0, so 0 must mean the default.
		$this->assertSame(100, RestplusListQuery::normalizePageSize(0));
		$this->assertSame(100, RestplusListQuery::normalizePageSize(-5));
	}

	public function testPageSizeAboveMaxIsClamped(): void
	{
		// An unbounded page size would let one request dump the whole table.
		$this->assertSame(1000, RestplusListQuery::normalizePageSize(5000));
		$this->assertSame(25, RestplusListQuery::normalizePageSize(25));
	}

	public function testSortfieldMapsWhitelistedNameToSqlColumn(): void
	{
		$this->assertSame('t.ref', RestplusListQuery::normalizeSortfield('ref', self::SORTFIELDS, 'rowid'));
	}

	public function testEmptySortfieldFallsBackToDefault(): void
	{
		$this->assertSame('t.rowid', RestplusListQuery::normalizeSortfield('', self::SORTFIELDS, 'rowid'));
	}

	public function testUnknownSortfieldThrows400(): void
	{
		// The sortfield reaches SQL, so anything outside the whitelist is rejected.
		try {
			RestplusListQuery::normalizeSortfield('t.rowid; DROP TABLE llx_facture', self::SORTFIELDS, 'rowid');
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testSortorderAcceptsAscAndDescCaseInsensitively(): void
	{
		$this->assertSame('ASC', RestplusListQuery::normalizeSortorder('asc'));
		$this->assertSame('DESC', RestplusListQuery::normalizeSortorder('DESC'));
		$this->assertSame('ASC', RestplusListQuery::normalizeSortorder(''));
	}

	public function testUnknownSortorderThrows400(): void
	{
		try {
			RestplusListQuery::normalizeSortorder('DESC; DROP');
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testInvoiceStatusMapsToSqlFragment(): void
	{
		$this->assertSame(' AND t.fk_statut = 0', RestplusListQuery::invoiceStatusSql('draft'));
		$this->assertSame(' AND t.fk_statut = 1', RestplusListQuery::invoiceStatusSql('validated'));
		$this->assertSame(' AND t.fk_statut = 2', RestplusListQuery::invoiceStatusSql('paid'));
		$this->assertSame(' AND t.fk_statut = 3', RestplusListQuery::invoiceStatusSql('cancelled'));
		$this->assertSame('', RestplusListQuery::invoiceStatusSql(''));
	}

	public function testUnknownInvoiceStatusThrows400(): void
	{
		// Core accepts unpaid where this API says validated. Silently mapping one
		// to the other would filter on the wrong status without any error.
		try {
			RestplusListQuery::invoiceStatusSql('unpaid');
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testThirdpartyStatusMapsToSqlFragment(): void
	{
		$this->assertSame(' AND t.status = 1', RestplusListQuery::thirdpartyStatusSql('active'));
		$this->assertSame(' AND t.status = 0', RestplusListQuery::thirdpartyStatusSql('inactive'));
		$this->assertSame('', RestplusListQuery::thirdpartyStatusSql(''));
	}

	public function testUnknownThirdpartyStatusThrows400(): void
	{
		try {
			RestplusListQuery::thirdpartyStatusSql(' Prospect ');
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testPagingOnFirstPageHasNoPreviousUrl(): void
	{
		$paging = RestplusListQuery::buildPaging(0, 100, 250, 'https://example.com/api/index.php/restplus/v1/invoices', []);

		$this->assertSame(0, $paging['page']);
		$this->assertSame(100, $paging['pageSize']);
		$this->assertSame(250, $paging['total']);
		$this->assertSame(3, $paging['pageCount']);
		$this->assertSame('https://example.com/api/index.php/restplus/v1/invoices?page=0', $paging['firstUrl']);
		$this->assertNull($paging['previousUrl']);
		$this->assertSame('https://example.com/api/index.php/restplus/v1/invoices?page=1', $paging['nextUrl']);
		$this->assertSame('https://example.com/api/index.php/restplus/v1/invoices?page=2', $paging['lastUrl']);
	}

	public function testPagingOnMiddlePageHasBothNeighborUrls(): void
	{
		$paging = RestplusListQuery::buildPaging(1, 100, 250, 'https://example.com/x', []);

		$this->assertSame('https://example.com/x?page=0', $paging['previousUrl']);
		$this->assertSame('https://example.com/x?page=2', $paging['nextUrl']);
	}

	public function testPagingOnLastPageHasNoNextUrl(): void
	{
		$paging = RestplusListQuery::buildPaging(2, 100, 250, 'https://example.com/x', []);

		$this->assertSame('https://example.com/x?page=1', $paging['previousUrl']);
		$this->assertNull($paging['nextUrl']);
		$this->assertSame('https://example.com/x?page=2', $paging['lastUrl']);
	}

	public function testPagingOnSinglePageHasNullNeighborsButKeepFirstAndLast(): void
	{
		// Consumers follow firstUrl and lastUrl unconditionally, so they stay set.
		$paging = RestplusListQuery::buildPaging(0, 100, 42, 'https://example.com/x', []);

		$this->assertSame(1, $paging['pageCount']);
		$this->assertNull($paging['previousUrl']);
		$this->assertNull($paging['nextUrl']);
		$this->assertSame('https://example.com/x?page=0', $paging['firstUrl']);
		$this->assertSame('https://example.com/x?page=0', $paging['lastUrl']);
	}

	public function testPagingWithEmptyTotalReportsZeroPages(): void
	{
		$paging = RestplusListQuery::buildPaging(0, 100, 0, 'https://example.com/x', []);

		$this->assertSame(0, $paging['pageCount']);
		$this->assertNull($paging['previousUrl']);
		$this->assertNull($paging['nextUrl']);
		$this->assertSame('https://example.com/x?page=0', $paging['lastUrl']);
	}

	public function testPagingUrlsPreserveTheCurrentQueryParams(): void
	{
		// A paging link that drops the status filter would silently widen the list.
		$paging = RestplusListQuery::buildPaging(
			1,
			50,
			250,
			'https://example.com/x',
			['status' => 'paid', 'pageSize' => '50', 'include' => 'lines,thirdparty']
		);

		$this->assertSame(
			'https://example.com/x?status=paid&pageSize=50&include=lines%2Cthirdparty&page=0',
			$paging['previousUrl']
		);
		$this->assertStringContainsString('status=paid', $paging['nextUrl']);
		$this->assertStringContainsString('page=2', $paging['nextUrl']);
	}

	public function testPagingBeyondTheLastPageThrows400(): void
	{
		// The data query runs with the requested offset before this meta is built,
		// so an out-of-range page is rejected rather than clamping the meta onto
		// data the query never read.
		try {
			RestplusListQuery::buildPaging(5, 100, 250, 'https://example.com/x', []);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('page', $e->getMessage());
		}
	}
	public function testSingleValueStringRejectsArrays(): void
	{
		$this->assertSame('abc', RestplusListQuery::singleValueString('abc', 'status'));
		$this->assertSame('', RestplusListQuery::singleValueString(null, 'status'));
		try {
			RestplusListQuery::singleValueString(array('x'), 'status');
			$this->fail('Expected 400 for array parameter');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertStringContainsString('status', $e->getMessage());
		}
	}

	public function testThirdpartyFilterSqlBuildsExactMatchFragments(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$this->assertSame(" AND t.ref_ext = 'EXT-42'", RestplusListQuery::thirdpartyFilterSql('ref_ext', 'EXT-42', $escape));
		$this->assertSame(" AND t.email = 'a@b.c'", RestplusListQuery::thirdpartyFilterSql('email', 'a@b.c', $escape));
		$this->assertSame(" AND t.tva_intra = 'FR42'", RestplusListQuery::thirdpartyFilterSql('vat', 'FR42', $escape));
	}

	public function testThirdpartyFilterSqlTrimsAndSkipsEmptyValues(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$this->assertSame(" AND t.ref_ext = 'EXT-42'", RestplusListQuery::thirdpartyFilterSql('ref_ext', '  EXT-42  ', $escape));
		$this->assertSame('', RestplusListQuery::thirdpartyFilterSql('ref_ext', '', $escape));
		$this->assertSame('', RestplusListQuery::thirdpartyFilterSql('email', '   ', $escape));
	}

	public function testThirdpartyFilterSqlEscapesTheValue(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$fragment = RestplusListQuery::thirdpartyFilterSql('ref_ext', "O'Brien", $escape);
		$this->assertStringContainsString("O\\'Brien", $fragment);
		$this->assertStringNotContainsString("O'Brien'", $fragment);
	}

	public function testThirdpartyFilterSqlEmailUsesPlainEquality(): void
	{
		// Plain equality keeps the email index usable on the default
		// case-insensitive MySQL collations; a LOWER() wrap would not.
		$escape = static fn (string $value): string => $value;
		$fragment = RestplusListQuery::thirdpartyFilterSql('email', 'A@B.C', $escape);
		$this->assertSame(" AND t.email = 'A@B.C'", $fragment);
		$this->assertStringNotContainsString('LOWER', $fragment);
	}

	public function testThirdpartyFilterSqlRejectsUnknownField(): void
	{
		$escape = static fn (string $value): string => $value;
		try {
			RestplusListQuery::thirdpartyFilterSql('nom', 'x', $escape);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testThirdpartyFiltersCombineWithAnd(): void
	{
		// The list endpoint concatenates the fragments: each starts with AND.
		$escape = static fn (string $value): string => $value;
		$sql = ' WHERE 1 = 1';
		$sql .= RestplusListQuery::thirdpartyStatusSql('active');
		$sql .= RestplusListQuery::thirdpartyFilterSql('ref_ext', 'EXT-42', $escape);
		$sql .= RestplusListQuery::thirdpartyFilterSql('vat', 'FR42', $escape);
		$this->assertSame(" WHERE 1 = 1 AND t.status = 1 AND t.ref_ext = 'EXT-42' AND t.tva_intra = 'FR42'", $sql);
	}

	public function testContactFilterSqlBuildsExactMatchFragments(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$this->assertSame(" AND t.ref_ext = 'EXT-42'", RestplusListQuery::contactFilterSql('ref_ext', 'EXT-42', $escape));
		$this->assertSame(" AND t.email = 'a@b.c'", RestplusListQuery::contactFilterSql('email', 'a@b.c', $escape));
	}

	public function testContactFilterSqlTrimsAndSkipsEmptyValues(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$this->assertSame(" AND t.ref_ext = 'EXT-42'", RestplusListQuery::contactFilterSql('ref_ext', '  EXT-42  ', $escape));
		$this->assertSame('', RestplusListQuery::contactFilterSql('ref_ext', '', $escape));
		$this->assertSame('', RestplusListQuery::contactFilterSql('email', '   ', $escape));
	}

	public function testContactFilterSqlEscapesTheValue(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$fragment = RestplusListQuery::contactFilterSql('email', "O'Brien", $escape);
		$this->assertStringContainsString("O\\'Brien", $fragment);
	}

	public function testContactFilterSqlRejectsUnknownField(): void
	{
		// socpeople carries no VAT column, so the thirdparty vat filter
		// must not leak into the contact list.
		$escape = static fn (string $value): string => $value;
		try {
			RestplusListQuery::contactFilterSql('vat', 'FR42', $escape);
			$this->fail('Expected RestException');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
		}
	}

	public function testInvoiceRefExtSqlBuildsExactMatchFragment(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$this->assertSame(" AND t.ref_ext = 'EXT-42'", RestplusListQuery::invoiceRefExtSql('EXT-42', $escape));
	}

	public function testInvoiceRefExtSqlTrimsAndSkipsEmptyValues(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$this->assertSame(" AND t.ref_ext = 'EXT-42'", RestplusListQuery::invoiceRefExtSql('  EXT-42  ', $escape));
		$this->assertSame('', RestplusListQuery::invoiceRefExtSql('', $escape));
		$this->assertSame('', RestplusListQuery::invoiceRefExtSql('   ', $escape));
	}

	public function testInvoiceRefExtSqlEscapesTheValue(): void
	{
		$escape = static fn (string $value): string => addslashes($value);
		$fragment = RestplusListQuery::invoiceRefExtSql("O'Brien", $escape);
		$this->assertStringContainsString("O\\'Brien", $fragment);
		$this->assertStringNotContainsString("O'Brien'", $fragment);
	}

	public function testInvoiceRefExtCombinesWithOtherFiltersUsingAnd(): void
	{
		// The list endpoint concatenates the fragments: each starts with AND.
		$escape = static fn (string $value): string => $value;
		$sql = ' WHERE 1 = 1';
		$sql .= RestplusListQuery::invoiceStatusSql('validated');
		$sql .= RestplusListQuery::invoiceRefExtSql('EXT-42', $escape);
		$this->assertSame(" WHERE 1 = 1 AND t.fk_statut = 1 AND t.ref_ext = 'EXT-42'", $sql);
	}
}
