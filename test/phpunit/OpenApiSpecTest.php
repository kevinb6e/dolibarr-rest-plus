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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract tests for the generated OpenAPI specification.
 *
 * The spec is generated from the @OA annotations by `composer openapi`.
 * These tests read the committed files, so a drift between code annotations
 * and the committed spec fails the suite, not only the CI diff check.
 * Regenerate with `composer openapi` after touching the annotations.
 *
 * Routes are derived from the @url annotations in the API class, so adding
 * or removing an endpoint never requires hand-editing this file. Parameter
 * and response-shape contracts of pre-existing operations are pinned in
 * PINNED_CONTRACTS: silently gutting a docblock (dropping a query parameter
 * or a response schema) fails the suite even though the route still exists.
 */
final class OpenApiSpecTest extends TestCase
{
	/**
	 * @var array<string,array<string,array{params: array<int,string>, responseRef?: string, listRef?: string}>>
	 * Contract pins for pre-existing operations: path => method => expectations.
	 * params: query/path parameter names that must stay documented.
	 * responseRef: 200 response schema must be a $ref to this component schema.
	 * listRef: 200 response data items must $ref this component schema.
	 */
	private const PINNED_CONTRACTS = [
		'/restplus/v1/invoices' => [
			'get' => [
				'params' => array('status', 'thirdparty_id', 'sortfield', 'sortorder', 'include', 'page', 'pageSize'),
				'listRef' => 'Invoice',
			],
		],
		'/restplus/v1/invoices/{id}' => [
			'get' => ['params' => array('include'), 'responseRef' => 'Invoice'],
		],
		'/restplus/v1/thirdparties' => [
			'get' => [
				'params' => array('status', 'sortfield', 'sortorder', 'page', 'pageSize'),
				'listRef' => 'Thirdparty',
			],
		],
		'/restplus/v1/thirdparties/{id}' => [
			'get' => ['params' => array('include'), 'responseRef' => 'Thirdparty'],
		],
		'/restplus/v1/contacts' => [
			'get' => [
				'params' => array('ref_ext', 'email', 'thirdparty_id', 'sortfield', 'sortorder', 'page', 'pageSize'),
				'listRef' => 'Contact',
			],
		],
		'/restplus/v1/contacts/{id}' => [
			'get' => ['params' => array(), 'responseRef' => 'Contact'],
		],
		'/restplus/v1/orders' => [
			'get' => [
				'params' => array('status', 'thirdparty_id', 'sortfield', 'sortorder', 'include', 'page', 'pageSize'),
				'listRef' => 'Order',
			],
		],
		'/restplus/v1/payments' => [
			'get' => [
				'params' => array('thirdparty_id', 'sortfield', 'sortorder', 'include', 'page', 'pageSize'),
				'listRef' => 'Payment',
			],
		],
	];

	/** @var array<string> POST routes that honor the Idempotency-Key header */
	private const IDEMPOTENT_POSTS = [
		'/restplus/v1/invoices',
		'/restplus/v1/recurring-invoices',
		'/restplus/v1/orders',
		'/restplus/v1/proposals',
		'/restplus/v1/payments',
		'/restplus/v1/products',
		'/restplus/v1/thirdparties',
		'/restplus/v1/contacts',
		'/restplus/v1/expenses',
		'/restplus/v1/tax-rates',
		'/restplus/v1/proposals/{id}/validate',
		'/restplus/v1/proposals/{id}/close',
		'/restplus/v1/proposals/{id}/create-invoice',
		'/restplus/v1/proposals/{id}/send',
		'/restplus/v1/payments/{id}/send',
		'/restplus/v1/invoices/{id}/clone',
		'/restplus/v1/invoices/{id}/validate',
		'/restplus/v1/invoices/{id}/send',
		'/restplus/v1/invoices/{id}/status',
		'/restplus/v1/invoices/{id}/convert-to-estimate',
		'/restplus/v1/invoices/{id}/register-payment',
		'/restplus/v1/expenses/{id}/validate',
		'/restplus/v1/expenses/{id}/approve',
		'/restplus/v1/expenses/{id}/pay',
		'/restplus/v1/expenses/{id}/receipts',
		'/restplus/v1/business-expenses',
		'/restplus/v1/business-expenses/{id}/receipt',
	];

	private static function spec(): array
	{
		$file = dirname(__DIR__, 2).'/openapi.json';
		if (!is_file($file)) {
			self::fail('openapi.json is missing. Run `composer openapi` to generate it.');
		}
		$spec = json_decode((string) file_get_contents($file), true);
		if (!is_array($spec)) {
			self::fail('openapi.json is not valid JSON.');
		}
		return $spec;
	}

	/**
	 * Routes declared by the @url annotations of the API class.
	 *
	 * @return array<string,array<int,string>> Spec path => list of lowercased methods
	 */
	private static function codeRoutes(): array
	{
		$file = dirname(__DIR__, 2).'/class/api_restplus.class.php';
		$source = (string) file_get_contents($file);
		$routes = array();
		if (preg_match_all('/@url\s+(GET|POST|PUT|DELETE)\s+(v1\/\S+)/', $source, $matches, PREG_SET_ORDER) === false) {
			self::fail('Could not read the @url annotations of '.$file);
		}
		foreach ($matches as $match) {
			$routes['/restplus/'.$match[2]][] = strtolower($match[1]);
		}
		return $routes;
	}

	/**
	 * First content schema of a response, whatever the media type key.
	 */
	private static function responseSchema(array $operation, string $status): array
	{
		$content = $operation['responses'][$status]['content'] ?? array();
		foreach ($content as $media) {
			if (isset($media['schema']) && is_array($media['schema'])) {
				return $media['schema'];
			}
		}
		return array();
	}

	public function testSpecDeclaresOpenApi31(): void
	{
		$spec = self::spec();
		$this->assertStringStartsWith('3.1', (string) ($spec['openapi'] ?? ''));
	}

	public function testYamlCopyExists(): void
	{
		$file = dirname(__DIR__, 2).'/openapi.yaml';
		$this->assertFileExists($file, 'openapi.yaml is missing. Run `composer openapi`.');
		$this->assertStringContainsString('openapi: 3.1', (string) file_get_contents($file));
	}

	public function testEveryRoutedOperationIsDocumented(): void
	{
		$spec = self::spec();
		$paths = $spec['paths'] ?? array();
		$routes = self::codeRoutes();
		$this->assertNotEmpty($routes, 'No @url annotation found in the API class');
		$expected = 0;
		foreach ($routes as $path => $methods) {
			$this->assertArrayHasKey($path, $paths, "Route $path has no OpenAPI path (run composer openapi)");
			foreach ($methods as $method) {
				$expected++;
				$this->assertArrayHasKey($method, $paths[$path], "Route $method $path is not documented with that method");
			}
		}
		// No undocumented extra operations either: the spec mirrors the routes exactly.
		$documented = 0;
		foreach ($paths as $operations) {
			$documented += count(array_intersect(array_keys($operations), array('get', 'post', 'put', 'delete')));
		}
		$this->assertSame($expected, $documented, 'Spec documents operations that no @url route serves (or an @url annotation was removed without regenerating)');
	}

	public function testEveryOperationDocumentsASuccessResponse(): void
	{
		$spec = self::spec();
		foreach ($spec['paths'] as $path => $operations) {
			foreach ($operations as $method => $operation) {
				if (!in_array($method, array('get', 'post', 'put', 'delete'), true)) {
					continue;
				}
				$successes = array_filter(
					array_keys($operation['responses'] ?? array()),
					static fn ($code) => ((int) $code) >= 200 && ((int) $code) < 300
				);
				$this->assertNotEmpty($successes, "$method $path documents no success response");
				foreach ($successes as $code) {
					$this->assertNotEmpty(
						$operation['responses'][$code]['description'] ?? null,
						"$method $path response $code has no description"
					);
				}
			}
		}
	}

	/**
	 * One dataset per pinned operation, so a single run reports the drift of
	 * every operation instead of stopping at the first failure.
	 *
	 * @return array<string,array{0: string, 1: string, 2: array}> Dataset name => arguments
	 */
	public static function pinnedContractProvider(): array
	{
		$cases = array();
		foreach (self::PINNED_CONTRACTS as $path => $methods) {
			foreach ($methods as $method => $contract) {
				$cases[$method.' '.$path] = array($path, $method, $contract);
			}
		}
		return $cases;
	}

	#[DataProvider('pinnedContractProvider')]
	public function testPinnedContract(string $path, string $method, array $contract): void
	{
		$spec = self::spec();
		$operation = $spec['paths'][$path][$method] ?? null;
		$this->assertIsArray($operation, "Pinned operation $method $path is missing from the spec");
		$names = array_column($operation['parameters'] ?? array(), 'name');
		$missing = array_values(array_diff($contract['params'], $names));
		$this->assertSame(
			array(),
			$missing,
			"$method $path lost parameter documentation: ".implode(', ', $missing)
		);
		$schema = self::responseSchema($operation, '200');
		if (isset($contract['responseRef'])) {
			$this->assertSame(
				'#/components/schemas/'.$contract['responseRef'],
				$schema['$ref'] ?? null,
				"$method $path 200 response lost its ".$contract['responseRef']." schema"
			);
		}
		if (isset($contract['listRef'])) {
			$this->assertSame(
				'#/components/schemas/'.$contract['listRef'],
				$schema['properties']['data']['items']['$ref'] ?? null,
				"$method $path 200 response lost its ".$contract['listRef']." list schema"
			);
		}
	}

	public function testEveryOperationDocumentsItsErrorResponses(): void
	{
		$spec = self::spec();
		foreach ($spec['paths'] as $path => $operations) {
			foreach ($operations as $method => $operation) {
				$statuses = array_keys($operation['responses'] ?? []);
				$errors = array_filter($statuses, static fn ($code) => ((int) $code) >= 400);
				$this->assertNotEmpty($errors, "$method $path documents no error response");
				foreach ($errors as $code) {
					$this->assertArrayHasKey('description', $operation['responses'][$code], "$method $path response $code has no description");
				}
			}
		}
	}

	public function testIdempotencyKeyHeaderOnCreateEndpoints(): void
	{
		$spec = self::spec();
		foreach (self::IDEMPOTENT_POSTS as $path) {
			$parameters = $spec['paths'][$path]['post']['parameters'] ?? [];
			$names = array_column($parameters, 'name');
			$this->assertContains('Idempotency-Key', $names, "POST $path misses the Idempotency-Key header");
		}
	}

	public function testResourceAndWebhookSchemasExist(): void
	{
		$spec = self::spec();
		$schemas = $spec['components']['schemas'] ?? [];
		foreach (['Invoice', 'InvoiceLine', 'Thirdparty', 'Contact', 'ContactInput', 'RecurringInvoice', 'Order', 'OrderLine', 'Proposal', 'ProposalLine', 'Payment', 'Product', 'Expense', 'ExpenseLine', 'TaxRate', 'BusinessExpense', 'BusinessExpenseInput', 'JournalEntry', 'AccountingAccount', 'AccountBalance', 'TrialBalanceRow', 'Error', 'WebhookEvent'] as $name) {
			$this->assertArrayHasKey($name, $schemas, "Missing component schema $name");
		}
	}
}
