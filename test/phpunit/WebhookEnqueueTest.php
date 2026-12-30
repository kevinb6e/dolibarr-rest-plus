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
		unset($GLOBALS['conf']);
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf']);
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
			'BANKACCOUNTLINE_MODIFY' => 'bankline.updated',
			'BANKACCOUNTLINE_DELETE' => 'bankline.deleted',
		];

		$this->assertCount(53, RestplusWebhookEnqueue::TRIGGER_EVENT_MAP);
		foreach ($expected as $code => $eventType) {
			$this->assertSame($eventType, $this->enqueue->eventTypeForTrigger($code), 'Mapping for '.$code);
		}
	}

	public function testUnknownTriggerCodeReturnsNull(): void
	{
		// An unmapped code must produce no event. Guessing a type would emit wrong webhooks.
		$this->assertNull($this->enqueue->eventTypeForTrigger('BOGUS_EVENT'));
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
		// Stripe carries created as epoch seconds, receivers parse it as an int.
		$this->assertSame(1797777000, $envelope['created']);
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

	public function testInvoiceAndPaymentEventObjectsExposeStatusTwin(): void
	{
		$invoice = $this->mock(['element' => 'facture', 'id' => 42, 'statut' => 1]);
		$invoiceEnvelope = $this->enqueue->buildEnvelope('invoice.created', $invoice, 'evt_status', 1797777000);

		$this->assertSame(1, $invoiceEnvelope['data']['object']['statut']);
		$this->assertSame(1, $invoiceEnvelope['data']['object']['status']);

		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7);
		$db->fetchQueue[] = false;
		$enqueue = new RestplusWebhookEnqueue($db);

		$enqueue->enqueueEvent('payment.created', $this->mock([
			'element' => 'payment',
			'id' => 5,
			'ref' => 'PAY5',
			'amount' => 500.0,
			'statut' => 2,
		]));

		$payload = $this->insertedEventPayload($db);
		$this->assertSame(2, $payload['data']['object']['statut']);
		$this->assertSame(2, $payload['data']['object']['status']);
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
		$this->assertSame(1797777000, $envelope['created']);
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

	public function testEnqueueEventRejectsAnUnencodablePayload(): void
	{
		// Invalid UTF-8 survives the serializer, the encode must fail loud
		// instead of storing false as the payload of a signed delivery.
		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7);
		$enqueue = new RestplusWebhookEnqueue($db);

		try {
			$enqueue->enqueueEvent('invoice.created', $this->mock(['element' => 'facture', 'id' => 1, 'ref' => "\xB1\x31"]));
			$this->fail('An unencodable payload must throw');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('encode', $e->getMessage());
		}
		foreach ($db->queries as $sql) {
			$this->assertStringNotContainsString('INSERT', $sql);
		}
	}

	public function testEnqueueEventDeletesPartialRowsWhenADeliveryInsertFails(): void
	{
		// The trigger swallows the exception and the business transaction
		// commits, so the rows this call already inserted must be removed first.
		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7);
		$db->fetchQueue[] = (object) array('rowid' => 8);
		// SELECT targets, INSERT event, INSERT delivery 7 succeed, delivery 8 fails.
		$db->queryResults = array(true, true, true, false);
		$enqueue = new RestplusWebhookEnqueue($db);

		try {
			$enqueue->enqueueEvent('invoice.created', $this->mock(['element' => 'facture', 'id' => 1]));
			$this->fail('A failed delivery insert must throw');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('delivery', $e->getMessage());
		}

		$deletes = array_values(array_filter($db->queries, fn (string $sql) => str_starts_with($sql, 'DELETE')));
		$this->assertCount(2, $deletes);
		$this->assertStringContainsString('restplus_delivery', $deletes[0]);
		$this->assertStringContainsString('fk_event', $deletes[0]);
		$this->assertStringContainsString('restplus_event', $deletes[1]);
		$this->assertStringContainsString('event_id', $deletes[1]);
	}

	public function testEnqueuePingDeletesPartialRowsWhenTheDeliveryInsertFails(): void
	{
		// No transaction wraps the ping, a failed delivery insert would
		// leave an event row that no delivery points to.
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7);
		// SELECT target and INSERT event succeed, INSERT delivery fails.
		$db->queryResults = array(true, true, false);
		$enqueue = new RestplusWebhookEnqueue($db);

		try {
			$enqueue->enqueuePing(7, 1);
			$this->fail('A failed delivery insert must throw');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('delivery', $e->getMessage());
		}

		$deletes = array_values(array_filter($db->queries, fn (string $sql) => str_starts_with($sql, 'DELETE')));
		$this->assertCount(2, $deletes);
		$this->assertStringContainsString('restplus_delivery', $deletes[0]);
		$this->assertStringContainsString('restplus_event', $deletes[1]);
	}

	/**
	 * Decode the payload of the recorded llx_restplus_event insert.
	 *
	 * @return array<string,mixed>
	 */
	private function insertedEventPayload(FakeDoliDB $db): array
	{
		foreach ($db->queries as $sql) {
			if (str_starts_with($sql, 'INSERT INTO llx_restplus_event')) {
				// The payload is the fourth value of the VALUES list, escaped
				// by addslashes inside the SQL string.
				preg_match("/VALUES \\('([^']*)', \\d+, '([^']*)', '((?:[^'\\\\]|\\\\.)*)',/", $sql, $matches);
				$this->assertCount(4, $matches, 'Unparseable event insert: '.$sql);
				return json_decode(stripslashes($matches[3]), true);
			}
		}
		$this->fail('No event insert recorded');
	}

	public function testPaymentEventEnvelopeCarriesTheInvoiceAllocations(): void
	{
		// A split payment must publish how much belongs to each invoice,
		// otherwise receivers cannot reconcile the event with the invoices.
		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		// The target read runs first, then the allocation rows of the payment.
		// A false entry separates the scripted result sets of each query.
		$db->fetchQueue[] = (object) array('rowid' => 7);
		$db->fetchQueue[] = false;
		$db->fetchQueue[] = (object) array('fk_paiement' => 5, 'invoice_id' => 42, 'amount' => '400.00');
		$db->fetchQueue[] = (object) array('fk_paiement' => 5, 'invoice_id' => 43, 'amount' => '100.00');
		$db->fetchQueue[] = false;
		$enqueue = new RestplusWebhookEnqueue($db);

		$enqueue->enqueueEvent('payment.created', $this->mock(['element' => 'payment', 'id' => 5, 'ref' => 'PAY5', 'amount' => 500.0]));

		$payload = $this->insertedEventPayload($db);
		$this->assertSame('payment.created', $payload['type']);
		$object = $payload['data']['object'];
		$this->assertSame(50000, $object['amount']);
		$this->assertSame(
			[['invoice_id' => 42, 'amount' => 40000], ['invoice_id' => 43, 'amount' => 10000]],
			$object['allocations']
		);
	}

	public function testPaymentEventWithoutAllocationPublishesAnEmptyArray(): void
	{
		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7);
		$db->fetchQueue[] = false;
		$enqueue = new RestplusWebhookEnqueue($db);

		$enqueue->enqueueEvent('payment.created', $this->mock(['element' => 'payment', 'id' => 5, 'ref' => 'PAY5', 'amount' => 500.0]));

		$payload = $this->insertedEventPayload($db);
		$this->assertSame([], $payload['data']['object']['allocations']);
	}

	public function testNonPaymentEventsRunNoAllocationQuery(): void
	{
		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7);
		$enqueue = new RestplusWebhookEnqueue($db);

		$enqueue->enqueueEvent('invoice.created', $this->mock(['element' => 'facture', 'id' => 1, 'ref' => 'FA1']));

		foreach ($db->queries as $sql) {
			$this->assertStringNotContainsString('paiement_facture', $sql);
		}
	}

	public function testPaymentDeletedEventRunsNoAllocationQuery(): void
	{
		// Delete events shrink to identity, the allocation read would be wasted.
		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7);
		$enqueue = new RestplusWebhookEnqueue($db);

		$enqueue->enqueueEvent('payment.deleted', $this->mock(['element' => 'payment', 'id' => 5, 'ref' => 'PAY5']));

		foreach ($db->queries as $sql) {
			$this->assertStringNotContainsString('paiement_facture', $sql);
		}
	}
}
