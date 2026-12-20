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
 * Unit tests for RestplusWebhookEnqueue.
 *
 * No database. No Dolibarr. Business objects are stdClass mocks carrying an
 * element property, because the enqueue helper dispatches on that string
 * rather than on core class names.
 */
final class WebhookEnqueueTest extends TestCase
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

	public function testAllTriggerCodesMapToDotNotationEventTypes(): void
	{
		$expected = [
			'BILL_CREATE' => 'invoice.created',
			'BILL_MODIFY' => 'invoice.updated',
			'BILL_DELETE' => 'invoice.deleted',
			'BILL_VALIDATE' => 'invoice.validated',
			'BILL_UNVALIDATE' => 'invoice.unvalidated',
			'BILL_CANCEL' => 'invoice.cancelled',
			'BILL_PAYED' => 'invoice.paid',
			'BILL_UNPAYED' => 'invoice.unpaid',
			'COMPANY_CREATE' => 'thirdparty.created',
			'COMPANY_MODIFY' => 'thirdparty.updated',
			'COMPANY_DELETE' => 'thirdparty.deleted',
			'COMPANY_LINK' => 'thirdparty.linked',
			'COMPANY_UNLINK' => 'thirdparty.unlinked',
			'CONTACT_CREATE' => 'contact.created',
			'CONTACT_MODIFY' => 'contact.updated',
			'CONTACT_DELETE' => 'contact.deleted',
			'CONTACT_ENABLEDISABLE' => 'contact.status-changed',
			'BILLREC_CREATE' => 'recurringinvoice.created',
			'BILLREC_MODIFY' => 'recurringinvoice.updated',
			'BILLREC_DELETE' => 'recurringinvoice.deleted',
			'ORDER_CREATE' => 'order.created',
			'ORDER_MODIFY' => 'order.updated',
			'ORDER_DELETE' => 'order.deleted',
			'ORDER_VALIDATE' => 'order.validated',
			'ORDER_UNVALIDATE' => 'order.unvalidated',
			'ORDER_REOPEN' => 'order.reopened',
			'ORDER_CLOSE' => 'order.closed',
			'ORDER_CANCEL' => 'order.cancelled',
			'ORDER_CLASSIFY_BILLED' => 'order.billed',
		];

		$this->assertCount(29, RestplusWebhookEnqueue::TRIGGER_EVENT_MAP);
		foreach ($expected as $code => $eventType) {
			$this->assertSame($eventType, $this->enqueue->eventTypeForTrigger($code), 'Mapping for '.$code);
		}
	}

	public function testUnknownTriggerCodeReturnsNull(): void
	{
		// An unmapped code must produce no event. Guessing a type would emit wrong webhooks.
		$this->assertNull($this->enqueue->eventTypeForTrigger('PROPAL_CREATE'));
		$this->assertNull($this->enqueue->eventTypeForTrigger(''));
	}

	public function testEnvelopeShapeMatchesStripeStyleContract(): void
	{
		$invoice = $this->mock([
			'element' => 'facture',
			'id' => 42,
			'ref' => 'FA2612-0042',
			'total_ttc' => 1200.0,
			'date' => '2026-12-20 14:30:00',
		]);

		$envelope = $this->enqueue->buildEnvelope('invoice.created', $invoice, 'evt_abc123', 1797777000);

		$this->assertSame(['id', 'type', 'created', 'data'], array_keys($envelope));
		$this->assertSame('evt_abc123', $envelope['id']);
		$this->assertSame('invoice.created', $envelope['type']);
		$this->assertSame('2026-12-20T14:30:00Z', $envelope['created']);
		$this->assertSame(['object'], array_keys($envelope['data']));
		$object = $envelope['data']['object'];
		$this->assertSame(42, $object['id']);
		$this->assertSame('FA2612-0042', $object['ref']);
		// Money leaves as integer cents because the serializer is the single conversion boundary.
		$this->assertSame(120000, $object['total_ttc']);
		$this->assertSame('2026-12-20T14:30:00Z', $object['date']);
	}

	public function testEnvelopeGeneratesEventIdWhenAbsent(): void
	{
		$invoice = $this->mock(['element' => 'facture', 'id' => 1]);

		$envelope = $this->enqueue->buildEnvelope('invoice.created', $invoice);

		// Receivers deduplicate on this id, so it must look like a unique token, not a sequence.
		$this->assertMatchesRegularExpression(
			'/^evt_[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$envelope['id']
		);
	}

	public function testGeneratedEventIdsAreUnique(): void
	{
		$first = $this->enqueue->generateEventId();
		$second = $this->enqueue->generateEventId();

		$this->assertNotSame($first, $second);
	}

	public function testDeleteEventCarriesIdentityOnly(): void
	{
		// A delete payload must not publish business data. Receivers only need to find their local copy.
		$invoice = $this->mock([
			'element' => 'facture',
			'id' => 42,
			'ref' => 'FA2612-0042',
			'total_ttc' => 1200.0,
			'note_private' => 'internal',
		]);

		$envelope = $this->enqueue->buildEnvelope('invoice.deleted', $invoice, 'evt_abc123', 1797777000);

		$this->assertSame(
			['id' => 42, 'ref' => 'FA2612-0042', 'type' => 'facture'],
			$envelope['data']['object']
		);
	}

	public function testIsDeleteEventDetectsOnlyDeletedSuffix(): void
	{
		$this->assertTrue($this->enqueue->isDeleteEvent('invoice.deleted'));
		$this->assertTrue($this->enqueue->isDeleteEvent('thirdparty.deleted'));
		$this->assertTrue($this->enqueue->isDeleteEvent('contact.deleted'));
		$this->assertFalse($this->enqueue->isDeleteEvent('invoice.created'));
		$this->assertFalse($this->enqueue->isDeleteEvent('contact.status-changed'));
		$this->assertFalse($this->enqueue->isDeleteEvent('thirdparty.unlinked'));
	}

	public function testSerializeForEventDispatchesOnElementString(): void
	{
		$thirdparty = $this->mock(['element' => 'societe', 'id' => 7, 'nom' => 'ACME Corp']);
		$contact = $this->mock(['element' => 'contact', 'id' => 11, 'lastname' => 'Doe']);

		$thirdpartyOut = $this->enqueue->serializeForEvent('thirdparty.created', $thirdparty);
		$contactOut = $this->enqueue->serializeForEvent('contact.updated', $contact);

		$this->assertSame('ACME Corp', $thirdpartyOut['nom']);
		$this->assertArrayNotHasKey('element', $thirdpartyOut);
		$this->assertSame('Doe', $contactOut['lastname']);
		$this->assertArrayNotHasKey('element', $contactOut);
	}

	public function testSerializeForEventRejectsUnknownElement(): void
	{
		// A silent empty payload would reach receivers as a broken event. Fail loud instead.
		$this->expectException(InvalidArgumentException::class);
		$this->enqueue->serializeForEvent('invoice.created', $this->mock(['element' => 'unknown', 'id' => 1]));
	}

	public function testLinkedAndStatusEventsSerializeFullObject(): void
	{
		// Only deleted suffix events shrink to identity. Linked and status events carry the full resource.
		$thirdparty = $this->mock(['element' => 'societe', 'id' => 7, 'nom' => 'ACME Corp']);
		$contact = $this->mock(['element' => 'contact', 'id' => 11, 'lastname' => 'Doe']);

		$linked = $this->enqueue->serializeForEvent('thirdparty.linked', $thirdparty);
		$status = $this->enqueue->serializeForEvent('contact.status-changed', $contact);

		$this->assertSame('ACME Corp', $linked['nom']);
		$this->assertSame('Doe', $status['lastname']);
	}

	public function testPingEnvelopeShapeMatchesEventContract(): void
	{
		$envelope = $this->enqueue->buildPingEnvelope('evt_ping123', 1797777000);

		$this->assertSame(['id', 'type', 'created', 'data'], array_keys($envelope));
		$this->assertSame('evt_ping123', $envelope['id']);
		$this->assertSame('ping', $envelope['type']);
		$this->assertSame('2026-12-20T14:30:00Z', $envelope['created']);
		$this->assertSame(['object'], array_keys($envelope['data']));
		// A ping carries no business data, receivers only verify signature and connectivity.
		$this->assertSame(['message' => 'Restplus test ping'], $envelope['data']['object']);
	}

	public function testPingEnvelopeGeneratesEventIdWhenAbsent(): void
	{
		$envelope = $this->enqueue->buildPingEnvelope();

		$this->assertMatchesRegularExpression(
			'/^evt_[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$envelope['id']
		);
		$this->assertSame('ping', $envelope['type']);
	}

	public function testPingIsNotATriggerDerivedEventType(): void
	{
		// ping comes from the admin test button only, receivers never subscribe to it.
		$this->assertSame('ping', RestplusWebhookEnqueue::EVENT_PING);
		$this->assertNotContains('ping', array_values(RestplusWebhookEnqueue::TRIGGER_EVENT_MAP));
		foreach (array_keys(RestplusWebhookEnqueue::TRIGGER_EVENT_MAP) as $code) {
			$this->assertNotSame('ping', $this->enqueue->eventTypeForTrigger($code), 'Mapping for '.$code);
		}
	}
}
