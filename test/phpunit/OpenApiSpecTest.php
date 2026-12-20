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
 * Contract tests for the generated OpenAPI specification.
 *
 * The spec is generated from the @OA annotations by `composer openapi`.
 * These tests read the committed files, so a drift between code annotations
 * and the committed spec fails the suite, not only the CI diff check.
 * Regenerate with `composer openapi` after touching the annotations.
 */
final class OpenApiSpecTest extends TestCase
{
	/** @var array<string,string> Every routed operation, path to method */
	private const EXPECTED_OPERATIONS = [
		'/restplus/v1/documents/download' => 'get',
		'/restplus/v1/invoices' => 'get,post',
		'/restplus/v1/invoices/{id}' => 'get',
		'/restplus/v1/thirdparties' => 'get',
		'/restplus/v1/thirdparties/{id}' => 'get',
		'/restplus/v1/recurring-invoices' => 'get,post',
		'/restplus/v1/recurring-invoices/{id}' => 'get,put,delete',
		'/restplus/v1/orders' => 'get,post',
		'/restplus/v1/orders/{id}' => 'get,put,delete',
		'/restplus/v1/orders/{id}/validate' => 'post',
		'/restplus/v1/orders/{id}/close' => 'post',
		'/restplus/v1/proposals' => 'get,post',
		'/restplus/v1/proposals/{id}' => 'get,put,delete',
		'/restplus/v1/proposals/{id}/validate' => 'post',
		'/restplus/v1/proposals/{id}/close' => 'post',
		'/restplus/v1/proposals/{id}/create-invoice' => 'post',
		'/restplus/v1/proposals/{id}/send' => 'post',
		'/restplus/v1/payments' => 'get,post',
		'/restplus/v1/payments/{id}' => 'get,put,delete',
		'/restplus/v1/payments/{id}/send' => 'post',
		'/restplus/v1/products' => 'get,post',
		'/restplus/v1/products/{id}' => 'get,put,delete',
		'/restplus/v1/thirdparties' => 'get,post',
		'/restplus/v1/thirdparties/{id}' => 'get,put,delete',
		'/restplus/v1/thirdparties/{id}/stats' => 'get',
		'/restplus/v1/invoices/{id}/clone' => 'post',
		'/restplus/v1/invoices/{id}/validate' => 'post',
		'/restplus/v1/invoices/{id}/send' => 'post',
		'/restplus/v1/invoices/{id}/status' => 'post',
		'/restplus/v1/invoices/{id}/convert-to-estimate' => 'post',
		'/restplus/v1/invoices/{id}/register-payment' => 'post',
		'/restplus/v1/expenses' => 'get,post',
		'/restplus/v1/expenses/{id}' => 'get,put,delete',
		'/restplus/v1/expenses/{id}/validate' => 'post',
		'/restplus/v1/expenses/{id}/approve' => 'post',
		'/restplus/v1/expenses/{id}/pay' => 'post',
		'/restplus/v1/expenses/{id}/receipts' => 'post',
		'/restplus/v1/expenses/{id}/receipts/{file}' => 'get',
		'/restplus/v1/tax-rates' => 'get,post',
		'/restplus/v1/tax-rates/{id}' => 'get,put,delete',
		'/restplus/v1/business-expenses' => 'get,post',
		'/restplus/v1/business-expenses/{id}' => 'get,put,delete',
		'/restplus/v1/business-expenses/categories' => 'get',
		'/restplus/v1/business-expenses/{id}/receipt' => 'post',
		'/restplus/v1/business-expenses/{id}/receipt/{file}' => 'get',
		'/restplus/v1/accounting/journal-entries' => 'get',
		'/restplus/v1/accounting/journal-entries/{id}' => 'get',
		'/restplus/v1/accounting/accounts' => 'get',
		'/restplus/v1/accounting/accounts/{id}' => 'get',
		'/restplus/v1/accounting/accounts/{id}/balance' => 'get',
		'/restplus/v1/accounting/trial-balance' => 'get',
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
		$paths = $spec['paths'] ?? [];
		foreach (self::EXPECTED_OPERATIONS as $path => $methods) {
			$this->assertArrayHasKey($path, $paths, "Missing path $path");
			foreach (explode(',', $methods) as $method) {
				$this->assertArrayHasKey($method, $paths[$path], "Missing $method on $path");
			}
		}
		// No undocumented extra operations either: the spec mirrors the routes exactly.
		$documented = 0;
		foreach ($paths as $operations) {
			$documented += count(array_intersect(array_keys($operations), ['get', 'post', 'put', 'delete']));
		}
		$expected = 0;
		foreach (self::EXPECTED_OPERATIONS as $methods) {
			$expected += count(explode(',', $methods));
		}
		$this->assertSame($expected, $documented, 'Spec documents operations that no route serves');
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
		foreach (['Invoice', 'InvoiceLine', 'Thirdparty', 'Contact', 'RecurringInvoice', 'Order', 'OrderLine', 'Proposal', 'ProposalLine', 'Payment', 'Product', 'Expense', 'ExpenseLine', 'TaxRate', 'BusinessExpense', 'BusinessExpenseInput', 'JournalEntry', 'AccountingAccount', 'AccountBalance', 'TrialBalanceRow', 'Error', 'WebhookEvent'] as $name) {
			$this->assertArrayHasKey($name, $schemas, "Missing component schema $name");
		}
	}
}
