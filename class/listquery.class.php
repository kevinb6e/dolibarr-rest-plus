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

/**
 * List boundary rules for the Restplus read endpoints.
 *
 * Every rule that turns query parameters into SQL fragments or response
 * metadata lives here as pure static methods, so the API class stays a thin
 * wrapper and the rules run under PHPUnit without a database. The class name
 * carries the module prefix because Dolibarr loads module code in the shared
 * global namespace, where a generic name could collide.
 */
class RestplusListQuery
{
	/** @var int Page size applied when the parameter is absent or not positive */
	public const DEFAULT_PAGE_SIZE = 100;

	/** @var int Hard ceiling, so one request cannot dump a whole table */
	public const MAX_PAGE_SIZE = 1000;

	/**
	 * Parse the include parameter into a list of requested relationships.
	 *
	 * Unknown values are rejected instead of ignored, because a typo would
	 * silently return an unembedded resource that the consumer believes is complete.
	 *
	 * @param string        $include Raw include parameter, comma separated
	 * @param array<int,string> $allowed Relationship names this endpoint supports
	 * @return array<int,string> Requested names, in request order, deduplicated
	 * @throws RestException 400 When a requested name is not allowed
	 */
	public static function parseInclude(string $include, array $allowed): array
	{
		$requested = [];
		foreach (explode(',', $include) as $segment) {
			$name = trim($segment);
			if ($name === '') {
				continue;
			}
			if (!in_array($name, $allowed, true)) {
				throw new RestException(400, "Bad value for parameter include. Unknown relationship '$name'. Expected one of: ".implode(', ', $allowed));
			}
			if (!in_array($name, $requested, true)) {
				$requested[] = $name;
			}
		}
		return $requested;
	}

	/**
	 * Validate one raw query parameter as a single string value.
	 *
	 * GETPOST returns an array for ?name[]=x. With strict_types, passing that
	 * array to a string-typed helper raises a TypeError and a 500 response.
	 *
	 * @param mixed  $value Raw value from GETPOST
	 * @param string $name  Parameter name used in the error
	 * @return string Single value, empty string for null
	 * @throws RestException 400 When the value is an array
	 */
	public static function singleValueString(mixed $value, string $name): string
	{
		if (is_array($value)) {
			throw new RestException(400, 'Bad value for parameter '.$name.'. Expected a single value');
		}
		return $value === null ? '' : (string) $value;
	}

	/**
	 * Normalize the page number.
	 *
	 * @param int $page Raw page parameter
	 * @return int Page number, never negative
	 */
	public static function normalizePage(int $page): int
	{
		return max(0, $page);
	}

	/**
	 * Normalize the page size.
	 *
	 * GETPOSTINT reads an absent parameter as 0, so a non positive value means
	 * the default. The ceiling is clamped rather than rejected, because a
	 * consumer asking for too much still gets a usable answer.
	 *
	 * @param int $pageSize Raw pageSize parameter
	 * @return int Page size within 1..MAX_PAGE_SIZE
	 */
	public static function normalizePageSize(int $pageSize): int
	{
		if ($pageSize <= 0) {
			return self::DEFAULT_PAGE_SIZE;
		}
		return min($pageSize, self::MAX_PAGE_SIZE);
	}

	/**
	 * Map a public sort field name to its SQL column through a whitelist.
	 *
	 * The sort field reaches the ORDER BY clause, so anything outside the
	 * whitelist is rejected instead of being interpolated.
	 *
	 * @param string                $sortfield Raw sortfield parameter
	 * @param array<string,string>  $whitelist Map of public name to SQL column
	 * @param string                $default   Public name used when the parameter is empty
	 * @return string SQL column expression
	 * @throws RestException 400 When the name is not whitelisted
	 */
	public static function normalizeSortfield(string $sortfield, array $whitelist, string $default): string
	{
		$name = trim($sortfield) === '' ? $default : trim($sortfield);
		if (!isset($whitelist[$name])) {
			throw new RestException(400, "Bad value for parameter sortfield. Expected one of: ".implode(', ', array_keys($whitelist)));
		}
		return $whitelist[$name];
	}

	/**
	 * Normalize the sort order.
	 *
	 * @param string $sortorder Raw sortorder parameter
	 * @return string ASC or DESC
	 * @throws RestException 400 When the value is neither ASC nor DESC
	 */
	public static function normalizeSortorder(string $sortorder): string
	{
		$value = strtoupper(trim($sortorder));
		if ($value === '') {
			return 'ASC';
		}
		if ($value !== 'ASC' && $value !== 'DESC') {
			throw new RestException(400, 'Bad value for parameter sortorder. Expected ASC or DESC');
		}
		return $value;
	}

	/**
	 * Map an invoice status name to its SQL filter fragment.
	 *
	 * The names are the bridge vocabulary. Core calls the validated state
	 * unpaid, and silently accepting both would filter on the wrong status.
	 *
	 * @param string $status Raw status parameter
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the status name is unknown
	 */
	public static function invoiceStatusSql(string $status): string
	{
		$map = [
			'draft' => 0,
			'validated' => 1,
			'paid' => 2,
			'cancelled' => 3,
		];
		$name = strtolower(trim($status));
		if ($name === '') {
			return '';
		}
		if (!isset($map[$name])) {
			throw new RestException(400, 'Bad value for parameter status. Expected one of: '.implode(', ', array_keys($map)));
		}
		return ' AND t.fk_statut = '.$map[$name];
	}

	/**
	 * Map a thirdparty status name to its SQL filter fragment.
	 *
	 * @param string $status Raw status parameter
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the status name is unknown
	 */
	public static function thirdpartyStatusSql(string $status): string
	{
		$map = [
			'active' => 1,
			'inactive' => 0,
		];
		$name = strtolower(trim($status));
		if ($name === '') {
			return '';
		}
		if (!isset($map[$name])) {
			throw new RestException(400, 'Bad value for parameter status. Expected one of: '.implode(', ', array_keys($map)));
		}
		return ' AND t.status = '.$map[$name];
	}

	/**
	 * Map a thirdparty exact-match filter to its SQL fragment.
	 *
	 * The search-before-create pattern needs exact matches, not the hostile
	 * semantics of the core sqlfilters search. The value is trimmed and
	 * escaped by the caller provided escaper; the column comes from a fixed
	 * whitelist so no request value ever reaches the SQL as a column name.
	 *
	 * Email matching uses a plain equality on purpose: the default MySQL
	 * collations are case-insensitive, so the email index stays usable,
	 * where a LOWER() wrap would force a full scan. On PostgreSQL the
	 * comparison is case-sensitive; that deviation is documented in the
	 * README rather than paid for on every MySQL install.
	 *
	 * @param string   $field  Filter name: ref_ext, email or vat
	 * @param string   $value  Raw filter value, trimmed inside
	 * @param callable $escape Escaper, usually the database handler escape method
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the filter name is unknown
	 */
	public static function thirdpartyFilterSql(string $field, string $value, callable $escape): string
	{
		$columns = [
			'ref_ext' => 't.ref_ext',
			'email' => 't.email',
			'vat' => 't.tva_intra',
		];
		$value = trim($value);
		if ($value === '') {
			return '';
		}
		if (!isset($columns[$field])) {
			throw new RestException(400, 'Bad value for parameter '.$field);
		}
		return " AND ".$columns[$field]." = '".$escape($value)."'";
	}

	/**
	 * Map a contact exact-match filter to its SQL fragment.
	 *
	 * Same search-before-create semantics as the thirdparty filters, on
	 * the socpeople columns. The whitelist stays separate from the
	 * thirdparty one: socpeople carries no VAT column, so reusing that
	 * map would emit SQL against a nonexistent column.
	 *
	 * @param string   $field  Filter name: ref_ext or email
	 * @param string   $value  Raw filter value, trimmed inside
	 * @param callable $escape Escaper, usually the database handler escape method
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the filter name is unknown
	 */
	public static function contactFilterSql(string $field, string $value, callable $escape): string
	{
		$columns = [
			'ref_ext' => 't.ref_ext',
			'email' => 't.email',
		];
		$value = trim($value);
		if ($value === '') {
			return '';
		}
		if (!isset($columns[$field])) {
			throw new RestException(400, 'Bad value for parameter '.$field);
		}
		return " AND ".$columns[$field]." = '".$escape($value)."'";
	}

	/**
	 * Build the exact match fragment for an invoice external reference.
	 *
	 * Consumers expect one ref_ext semantic on every list endpoint, so the
	 * invoice lists reuse the thirdparty ref_ext rule instead of copying it.
	 * The generated fragment stays valid on the invoice table: both queries
	 * alias the table as t and both tables carry a ref_ext column.
	 *
	 * @param string   $value  Raw filter value, trimmed inside
	 * @param callable $escape Escaper, usually the database handler escape method
	 * @return string SQL fragment starting with AND, empty when no filter
	 */
	public static function invoiceRefExtSql(string $value, callable $escape): string
	{
		return self::thirdpartyFilterSql('ref_ext', $value, $escape);
	}

	/**
	 * Map a recurring invoice status name to its SQL filter fragment.
	 *
	 * The names mirror the core template list, where a draft has no frequency
	 * and a suspended template keeps one. Filtering on the suspended flag
	 * alone would miss the templates that never got a frequency.
	 *
	 * @param string $status Raw status parameter
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the status name is unknown
	 */
	public static function recurringInvoiceStatusSql(string $status): string
	{
		$map = [
			'draft' => ' AND t.frequency IS NULL',
			'active' => ' AND t.suspended = 0 AND t.frequency IS NOT NULL',
			'suspended' => ' AND t.suspended = 1 AND t.frequency IS NOT NULL',
		];
		$name = strtolower(trim($status));
		if ($name === '') {
			return '';
		}
		if (!isset($map[$name])) {
			throw new RestException(400, 'Bad value for parameter status. Expected one of: '.implode(', ', array_keys($map)));
		}
		return $map[$name];
	}

	/**
	 * Map an order status name to its SQL filter fragment.
	 *
	 * The names are the bridge vocabulary. Core stores canceled as -1 and
	 * closed as 3, while 2 means a shipment is in process, so guessing the
	 * numbers would filter on the wrong states.
	 *
	 * @param string $status Raw status parameter
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the status name is unknown
	 */
	public static function orderStatusSql(string $status): string
	{
		$map = [
			'draft' => 0,
			'validated' => 1,
			'closed' => 3,
			'cancelled' => -1,
		];
		$name = strtolower(trim($status));
		if ($name === '') {
			return '';
		}
		if (!isset($map[$name])) {
			throw new RestException(400, 'Bad value for parameter status. Expected one of: '.implode(', ', array_keys($map)));
		}
		return ' AND t.fk_statut = '.$map[$name];
	}


	/**
	 * Map a proposal status name to its SQL filter fragment.
	 *
	 * @param string $status Raw status parameter
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the status name is unknown
	 */
	public static function proposalStatusSql(string $status): string
	{
		$map = [
			'draft' => 0,
			'validated' => 1,
			'signed' => 2,
			'refused' => 3,
			'billed' => 4,
		];
		$name = strtolower(trim($status));
		if ($name === '') {
			return '';
		}
		if (!isset($map[$name])) {
			throw new RestException(400, 'Bad value for parameter status. Expected one of: '.implode(', ', array_keys($map)));
		}
		return ' AND t.fk_statut = '.$map[$name];
	}

	/**
	 * Map an expense report status name to its SQL filter fragment.
	 *
	 * @param string $status Raw status parameter
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the status name is unknown
	 */
	public static function expenseStatusSql(string $status): string
	{
		$map = [
			'draft' => 0,
			'validated' => 2,
			'canceled' => 4,
			'approved' => 5,
			'paid' => 6,
			'refused' => 99,
		];
		$name = strtolower(trim($status));
		if ($name === '') {
			return '';
		}
		if (!isset($map[$name])) {
			throw new RestException(400, 'Bad value for parameter status. Expected one of: '.implode(', ', array_keys($map)));
		}
		return ' AND t.fk_statut = '.$map[$name];
	}

	/**
	 * Map a product status name to its SQL filter fragment.
	 *
	 * @param string $status Raw status parameter
	 * @return string SQL fragment starting with AND, empty when no filter
	 * @throws RestException 400 When the status name is unknown
	 */
	public static function productStatusSql(string $status): string
	{
		$map = [
			'active' => 1,
			'inactive' => 0,
		];
		$name = strtolower(trim($status));
		if ($name === '') {
			return '';
		}
		if (!isset($map[$name])) {
			throw new RestException(400, 'Bad value for parameter status. Expected one of: '.implode(', ', array_keys($map)));
		}
		return ' AND t.tosell = '.$map[$name];
	}

	/**
	 * Build the meta.paging block with absolute navigation URLs.
	 *
	 * firstUrl and lastUrl stay set even on a single page, because consumers
	 * follow them unconditionally. previousUrl and nextUrl are null at the
	 * edges. The current query parameters are preserved in every URL, so a
	 * paging link never widens the filter silently.
	 *
	 * @param int                  $page     Current page, already normalized
	 * @param int                  $pageSize Page size, already normalized
	 * @param int                  $total    Total matching records
	 * @param string               $baseUrl  Absolute URL of the endpoint, without query string
	 * @param array<string,string> $params   Current query parameters except page
	 * @return array{page: int, pageSize: int, total: int, pageCount: int, firstUrl: string, previousUrl: string|null, nextUrl: string|null, lastUrl: string}
	 * @throws RestException 400 When the page is beyond the last page
	 */
	public static function buildPaging(int $page, int $pageSize, int $total, string $baseUrl, array $params): array
	{
		$pageCount = $pageSize > 0 ? (int) ceil($total / $pageSize) : 0;
		$lastPage = max(0, $pageCount - 1);
		if ($page > $lastPage) {
			// The data query already ran with this page offset, so clamping the
			// meta here would contradict the rows the query actually read.
			throw new RestException(400, 'Bad value for parameter page. Expected a page between 0 and '.$lastPage);
		}

		return [
			'page' => $page,
			'pageSize' => $pageSize,
			'total' => $total,
			'pageCount' => $pageCount,
			'firstUrl' => self::pageUrl($baseUrl, $params, 0),
			'previousUrl' => $page > 0 ? self::pageUrl($baseUrl, $params, $page - 1) : null,
			'nextUrl' => $page < $lastPage ? self::pageUrl($baseUrl, $params, $page + 1) : null,
			'lastUrl' => self::pageUrl($baseUrl, $params, $lastPage),
		];
	}

	/**
	 * Build one paging URL with the given page number merged into the parameters.
	 *
	 * @param string               $baseUrl Absolute endpoint URL
	 * @param array<string,string> $params  Current query parameters except page
	 * @param int                  $page    Page number to encode
	 * @return string Absolute URL
	 */
	private static function pageUrl(string $baseUrl, array $params, int $page): string
	{
		return $baseUrl.'?'.http_build_query(array_merge($params, ['page' => $page]));
	}
}
