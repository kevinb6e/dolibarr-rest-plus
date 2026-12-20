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

// Required directly instead of through bootstrap.php so this suite stays
// independent of bootstrap changes made by concurrent tickets.
require_once __DIR__.'/../../class/webhookenqueue.class.php';
require_once __DIR__.'/../../class/targetadmin.class.php';

/**
 * Unit tests for the pure helpers of RestplusTargetAdmin.
 *
 * No database. No Dolibarr. The database methods of the helper are exercised
 * only through the admin pages on a real install.
 */
final class TargetAdminTest extends TestCase
{
	private RestplusTargetAdmin $admin;

	protected function setUp(): void
	{
		$this->admin = new RestplusTargetAdmin(null);
	}

	public function testGenerateSecretReturns64HexChars(): void
	{
		$secret = $this->admin->generateSecret();

		// 32 random bytes as hex. Receivers use this value as the HMAC key.
		$this->assertSame(64, strlen($secret));
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
	}

	public function testGenerateSecretProducesUniqueValues(): void
	{
		$this->assertNotSame($this->admin->generateSecret(), $this->admin->generateSecret());
	}

	public function testMaskSecretRevealsNothingAndKeepsFixedLength(): void
	{
		// A fixed length mask leaks neither the secret chars nor its length.
		$long = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

		$this->assertSame(str_repeat('*', 12), $this->admin->maskSecret($long));
		$this->assertSame(str_repeat('*', 12), $this->admin->maskSecret('abcd'));
		$this->assertSame('', $this->admin->maskSecret(''));
		$this->assertStringNotContainsString($long, $this->admin->maskSecret($long));
	}

	public function testIsValidTargetUrlAcceptsHttpAndHttps(): void
	{
		$this->assertTrue($this->admin->isValidTargetUrl('https://example.com/webhook'));
		$this->assertTrue($this->admin->isValidTargetUrl('http://example.com:8080/hook?x=1'));
		$this->assertTrue($this->admin->isValidTargetUrl('https://sub.example.co.uk/path'));
	}

	public function testIsValidTargetUrlRejectsNonHttpSchemesAndMalformedUrls(): void
	{
		// Target URLs feed getURLContent, so only http(s) is reachable. Anything
		// else would either fail at delivery time or widen the SSRF surface.
		$this->assertFalse($this->admin->isValidTargetUrl('ftp://example.com/hook'));
		$this->assertFalse($this->admin->isValidTargetUrl('file:///etc/passwd'));
		$this->assertFalse($this->admin->isValidTargetUrl('javascript:alert(1)'));
		$this->assertFalse($this->admin->isValidTargetUrl('example.com/hook'));
		$this->assertFalse($this->admin->isValidTargetUrl('https://'));
		$this->assertFalse($this->admin->isValidTargetUrl(''));
	}

	public function testIsValidTargetUrlRejectsUrlsAbove255Chars(): void
	{
		// The url column is VARCHAR(255). A longer URL would truncate silently.
		$this->assertTrue($this->admin->isValidTargetUrl('https://example.com/'.str_repeat('a', 235)));
		$this->assertFalse($this->admin->isValidTargetUrl('https://example.com/'.str_repeat('a', 236)));
	}

	public function testValidateLabelAcceptsNonEmptyShortLabels(): void
	{
		$this->assertNull($this->admin->validateLabel('Production receiver'));
		$this->assertNull($this->admin->validateLabel(str_repeat('a', 255)));
	}

	public function testValidateLabelRejectsEmptyAndTooLongLabels(): void
	{
		// The column is VARCHAR(255) NOT NULL. A silent truncation would corrupt data.
		$this->assertSame('ErrorFieldRequired', $this->admin->validateLabel(''));
		$this->assertSame('ErrorFieldRequired', $this->admin->validateLabel('   '));
		$this->assertSame('ErrorLabelTooLong', $this->admin->validateLabel(str_repeat('a', 256)));
	}

	public function testEventTypesListsTheSubscribableTypes(): void
	{
		$types = $this->admin->eventTypes();

		$this->assertCount(64, $types);
		$this->assertContains('invoice.created', $types);
		$this->assertContains('contact.status-changed', $types);
		$this->assertContains('recurringinvoice.created', $types);
		$this->assertContains('recurringinvoice.updated', $types);
		$this->assertContains('recurringinvoice.deleted', $types);
		$this->assertContains('order.created', $types);
		$this->assertContains('order.billed', $types);
		$this->assertContains('proposal.created', $types);
		$this->assertContains('payment.created', $types);
		$this->assertContains('product.created', $types);
		$this->assertContains('expense.created', $types);
		$this->assertContains('businessexpense.created', $types);
		$this->assertContains('businessexpense.deleted', $types);
		$this->assertContains('bankline.updated', $types);
		$this->assertContains('bankline.deleted', $types);
		$this->assertContains('creditnote.created', $types);
		$this->assertContains('creditnote.deleted', $types);
		$this->assertContains('creditnote.sent', $types);
		// ping is a manual test button, not a subscribable trigger-derived type.
		$this->assertNotContains('ping', $types);
		$this->assertSame($types, array_unique($types));
	}

	public function testEventTypesGroupedByResourceCoversAllTypesOnce(): void
	{
		$groups = $this->admin->eventTypesGroupedByResource();

		$this->assertSame(['invoice', 'thirdparty', 'contact', 'recurringinvoice', 'order', 'proposal', 'payment', 'product', 'expense', 'bankline', 'businessexpense', 'creditnote'], array_keys($groups));
		$this->assertCount(9, $groups['invoice']);
		$this->assertCount(5, $groups['thirdparty']);
		$this->assertCount(4, $groups['contact']);
		$this->assertCount(3, $groups['recurringinvoice']);
		$this->assertCount(9, $groups['order']);
		$this->assertCount(7, $groups['proposal']);
		$this->assertCount(4, $groups['payment']);
		$this->assertCount(3, $groups['product']);
		$this->assertCount(6, $groups['expense']);
		$this->assertCount(2, $groups['bankline']);
		$this->assertCount(3, $groups['businessexpense']);
		$this->assertCount(9, $groups['creditnote']);

		$flat = array_merge(...array_values($groups));
		sort($flat);
		$expected = $this->admin->eventTypes();
		sort($expected);
		$this->assertSame($expected, $flat);
	}

	public function testFilterValidEventTypesKeepsOnlyKnownTypes(): void
	{
		// Posted checkboxes are client input. Unknown values must never reach the table.
		$filtered = $this->admin->filterValidEventTypes([
			'invoice.created',
			'bogus.event',
			'invoice.created',
			'ping',
			'contact.deleted',
		]);

		$this->assertSame(['invoice.created', 'contact.deleted'], $filtered);
	}

	public function testFilterValidEventTypesAcceptsEmptyInput(): void
	{
		$this->assertSame([], $this->admin->filterValidEventTypes([]));
	}

	public function testIsReplayableStatusAcceptsFailedOnly(): void
	{
		// Replaying a sent delivery would duplicate a succeeded webhook.
		$this->assertTrue($this->admin->isReplayableStatus('failed'));
		$this->assertFalse($this->admin->isReplayableStatus('pending'));
		$this->assertFalse($this->admin->isReplayableStatus('sent'));
		$this->assertFalse($this->admin->isReplayableStatus(''));
	}

	public function testSanitizeStatusFilterRejectsUnknownValues(): void
	{
		$this->assertSame('failed', $this->admin->sanitizeStatusFilter('failed'));
		$this->assertSame('pending', $this->admin->sanitizeStatusFilter('pending'));
		$this->assertSame('sent', $this->admin->sanitizeStatusFilter('sent'));
		$this->assertNull($this->admin->sanitizeStatusFilter('bogus'));
		$this->assertNull($this->admin->sanitizeStatusFilter(''));
	}

	public function testSanitizeEventTypeFilterRejectsUnknownValues(): void
	{
		$this->assertSame('invoice.created', $this->admin->sanitizeEventTypeFilter('invoice.created'));
		$this->assertNull($this->admin->sanitizeEventTypeFilter('bogus'));
		$this->assertNull($this->admin->sanitizeEventTypeFilter(''));
	}
}
