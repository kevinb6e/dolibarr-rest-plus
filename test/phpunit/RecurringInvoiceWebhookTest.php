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
 * Unit tests for the recurring invoice webhook events of DolibridgeWebhookEnqueue.
 *
 * No database. No Dolibarr. Business objects are stdClass mocks carrying an
 * element property, because the enqueue helper dispatches on that string
 * rather than on core class names.
 */
final class RecurringInvoiceWebhookTest extends TestCase
{
	private DolibridgeWebhookEnqueue $enqueue;

	protected function setUp(): void
	{
		$this->enqueue = new DolibridgeWebhookEnqueue(null);
	}

	/**
	 * Build a stdClass mock with the given properties.
	 *
	 * @param array<string,mixed> $properties
	 */
	private function mock(array $properties): stdClass
	{
		$object = new stdClass();
		foreach ($properties as $name => $value) {
			$object->$name = $value;
		}
		return $object;
	}

	public function testBillrecTriggerCodesMapToRecurringInvoiceEventTypes(): void
	{
		$this->assertSame('recurringinvoice.created', $this->enqueue->eventTypeForTrigger('BILLREC_CREATE'));
		$this->assertSame('recurringinvoice.updated', $this->enqueue->eventTypeForTrigger('BILLREC_MODIFY'));
		$this->assertSame('recurringinvoice.deleted', $this->enqueue->eventTypeForTrigger('BILLREC_DELETE'));
	}

	public function testEventTypeConstantsExist(): void
	{
		$this->assertSame('recurringinvoice.created', DolibridgeWebhookEnqueue::EVENT_RECURRINGINVOICE_CREATED);
		$this->assertSame('recurringinvoice.updated', DolibridgeWebhookEnqueue::EVENT_RECURRINGINVOICE_UPDATED);
		$this->assertSame('recurringinvoice.deleted', DolibridgeWebhookEnqueue::EVENT_RECURRINGINVOICE_DELETED);
	}

	public function testUnmappedTriggerCodeStillReturnsNull(): void
	{
		$this->assertNull($this->enqueue->eventTypeForTrigger('BILLREC_VALIDATE'));
		$this->assertNull($this->enqueue->eventTypeForTrigger('UNKNOWN_CODE'));
	}

	public function testFactureRecElementUsesRecurringInvoiceSerializer(): void
	{
		// Dispatch reads the element string. A mock without the whitelist properties
		// would pass with the wrong serializer, so the shape is asserted fully.
		$rec = $this->mock([
			'element' => 'facturerec',
			'id' => 42,
			'title' => 'Monthly retainer',
			'socid' => 7,
			'frequency' => 1,
			'unit_frequency' => 'm',
			'total_ttc' => 1200.0,
			'db' => new stdClass(),
		]);

		$out = $this->enqueue->serializeForEvent('recurringinvoice.created', $rec);

		$this->assertSame(42, $out['id']);
		$this->assertSame('Monthly retainer', $out['title']);
		$this->assertSame(120000, $out['total_ttc']);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertArrayNotHasKey('element', $out);
	}

	public function testDeleteEventShrinksToIdentity(): void
	{
		// A removed object must not publish its business data to receivers.
		$rec = $this->mock([
			'element' => 'facturerec',
			'id' => 42,
			'ref' => 'Monthly retainer',
			'total_ttc' => 1200.0,
		]);

		$out = $this->enqueue->serializeForEvent('recurringinvoice.deleted', $rec);

		$this->assertSame(['id', 'ref', 'type'], array_keys($out));
		$this->assertSame(42, $out['id']);
		$this->assertSame('Monthly retainer', $out['ref']);
		$this->assertSame('facturerec', $out['type']);
	}

	public function testEnvelopeCarriesRecurringInvoiceEventType(): void
	{
		$rec = $this->mock([
			'element' => 'facturerec',
			'id' => 42,
			'title' => 'Monthly retainer',
		]);

		$envelope = $this->enqueue->buildEnvelope('recurringinvoice.created', $rec, 'evt_123', 1766000000);

		$this->assertSame('evt_123', $envelope['id']);
		$this->assertSame('recurringinvoice.created', $envelope['type']);
		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', 1766000000), $envelope['created']);
		$this->assertSame(42, $envelope['data']['object']['id']);
	}
}
