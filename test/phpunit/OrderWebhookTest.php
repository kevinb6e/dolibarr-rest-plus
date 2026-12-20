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
 * Unit tests for the order webhook events of RestplusWebhookEnqueue.
 *
 * No database. No Dolibarr. Business objects are stdClass mocks carrying an
 * element property, because the enqueue helper dispatches on that string
 * rather than on core class names.
 */
final class OrderWebhookTest extends TestCase
{
	private RestplusWebhookEnqueue $enqueue;

	protected function setUp(): void
	{
		$this->enqueue = new RestplusWebhookEnqueue(null);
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

	public function testOrderTriggerCodesMapToEventTypes(): void
	{
		$this->assertSame('order.created', $this->enqueue->eventTypeForTrigger('ORDER_CREATE'));
		$this->assertSame('order.updated', $this->enqueue->eventTypeForTrigger('ORDER_MODIFY'));
		$this->assertSame('order.deleted', $this->enqueue->eventTypeForTrigger('ORDER_DELETE'));
		$this->assertSame('order.validated', $this->enqueue->eventTypeForTrigger('ORDER_VALIDATE'));
		$this->assertSame('order.unvalidated', $this->enqueue->eventTypeForTrigger('ORDER_UNVALIDATE'));
		$this->assertSame('order.reopened', $this->enqueue->eventTypeForTrigger('ORDER_REOPEN'));
		$this->assertSame('order.closed', $this->enqueue->eventTypeForTrigger('ORDER_CLOSE'));
		$this->assertSame('order.cancelled', $this->enqueue->eventTypeForTrigger('ORDER_CANCEL'));
		$this->assertSame('order.billed', $this->enqueue->eventTypeForTrigger('ORDER_CLASSIFY_BILLED'));
	}

	public function testEventTypeConstantsExist(): void
	{
		$this->assertSame('order.created', RestplusWebhookEnqueue::EVENT_ORDER_CREATED);
		$this->assertSame('order.updated', RestplusWebhookEnqueue::EVENT_ORDER_UPDATED);
		$this->assertSame('order.deleted', RestplusWebhookEnqueue::EVENT_ORDER_DELETED);
		$this->assertSame('order.validated', RestplusWebhookEnqueue::EVENT_ORDER_VALIDATED);
		$this->assertSame('order.unvalidated', RestplusWebhookEnqueue::EVENT_ORDER_UNVALIDATED);
		$this->assertSame('order.reopened', RestplusWebhookEnqueue::EVENT_ORDER_REOPENED);
		$this->assertSame('order.closed', RestplusWebhookEnqueue::EVENT_ORDER_CLOSED);
		$this->assertSame('order.cancelled', RestplusWebhookEnqueue::EVENT_ORDER_CANCELLED);
		$this->assertSame('order.billed', RestplusWebhookEnqueue::EVENT_ORDER_BILLED);
	}

	public function testUnmappedOrderTriggerCodeStillReturnsNull(): void
	{
		$this->assertNull($this->enqueue->eventTypeForTrigger('ORDER_CLASSIFY_UNBILLED'));
		$this->assertNull($this->enqueue->eventTypeForTrigger('ORDER_LINEDELETE'));
		$this->assertNull($this->enqueue->eventTypeForTrigger('UNKNOWN_CODE'));
	}

	public function testCommandeElementUsesOrderSerializer(): void
	{
		// Dispatch reads the element string. A mock without the whitelist properties
		// would pass with the wrong serializer, so the shape is asserted fully.
		$order = $this->mock([
			'element' => 'commande',
			'id' => 42,
			'ref' => 'CO2612-0042',
			'socid' => 7,
			'status' => 1,
			'total_ttc' => 1200.0,
			'db' => new stdClass(),
		]);

		$out = $this->enqueue->serializeForEvent('order.created', $order);

		$this->assertSame(42, $out['id']);
		$this->assertSame('CO2612-0042', $out['ref']);
		$this->assertSame(120000, $out['total_ttc']);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertArrayNotHasKey('element', $out);
	}

	public function testDeleteEventShrinksToIdentity(): void
	{
		// A removed object must not publish its business data to receivers.
		$order = $this->mock([
			'element' => 'commande',
			'id' => 42,
			'ref' => 'CO2612-0042',
			'total_ttc' => 1200.0,
		]);

		$out = $this->enqueue->serializeForEvent('order.deleted', $order);

		$this->assertSame(['id', 'ref', 'type'], array_keys($out));
		$this->assertSame(42, $out['id']);
		$this->assertSame('CO2612-0042', $out['ref']);
		$this->assertSame('commande', $out['type']);
	}

	public function testEnvelopeCarriesOrderEventType(): void
	{
		$order = $this->mock([
			'element' => 'commande',
			'id' => 42,
			'ref' => 'CO2612-0042',
		]);

		$envelope = $this->enqueue->buildEnvelope('order.validated', $order, 'evt_123', 1797777000);

		$this->assertSame('evt_123', $envelope['id']);
		$this->assertSame('order.validated', $envelope['type']);
		$this->assertSame('2026-12-20T14:30:00Z', $envelope['created']);
		$this->assertSame(42, $envelope['data']['object']['id']);
	}
}
