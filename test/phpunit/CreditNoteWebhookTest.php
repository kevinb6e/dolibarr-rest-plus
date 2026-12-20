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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the creditnote.* webhook event derivation.
 *
 * Core fires the BILL_* triggers for credit notes too (type=2 invoices),
 * so the mapper relabels the event type from the observed object. These
 * tests pin the relabeling, the standard invoice path and the
 * subscribable list exposed to the admin page.
 */
final class CreditNoteWebhookTest extends TestCase
{
	private RestplusWebhookEnqueue $enqueue;

	protected function setUp(): void
	{
		$this->enqueue = new RestplusWebhookEnqueue(null);
	}

	private function facture(int $type): object
	{
		$object = new stdClass();
		$object->element = 'facture';
		$object->type = $type;
		return $object;
	}

	public function testBillTriggersRelabelToCreditnoteForType2(): void
	{
		$map = [
			'BILL_CREATE' => 'creditnote.created',
			'BILL_MODIFY' => 'creditnote.updated',
			'BILL_DELETE' => 'creditnote.deleted',
			'BILL_VALIDATE' => 'creditnote.validated',
			'BILL_UNVALIDATE' => 'creditnote.unvalidated',
			'BILL_CANCEL' => 'creditnote.cancelled',
			'BILL_PAYED' => 'creditnote.paid',
			'BILL_UNPAYED' => 'creditnote.unpaid',
			'BILL_SENTBYMAIL' => 'creditnote.sent',
		];
		foreach ($map as $code => $eventType) {
			$this->assertSame($eventType, $this->enqueue->eventTypeForTrigger($code, $this->facture(2)), 'Mapping for '.$code);
		}
	}

	public function testBillTriggersKeepInvoiceTypeForStandardInvoices(): void
	{
		$this->assertSame('invoice.created', $this->enqueue->eventTypeForTrigger('BILL_CREATE', $this->facture(0)));
		$this->assertSame('invoice.validated', $this->enqueue->eventTypeForTrigger('BILL_VALIDATE', $this->facture(0)));
		$this->assertSame('invoice.sent', $this->enqueue->eventTypeForTrigger('BILL_SENTBYMAIL', $this->facture(0)));
	}

	public function testMissingObjectContextKeepsTheInvoiceType(): void
	{
		// Backward compatible for callers that only know the trigger code.
		$this->assertSame('invoice.created', $this->enqueue->eventTypeForTrigger('BILL_CREATE'));
	}

	public function testRecurringInvoiceTriggersAreNeverRelabeled(): void
	{
		$object = $this->facture(2);
		$object->element = 'facturerec';
		$this->assertSame('recurringinvoice.created', $this->enqueue->eventTypeForTrigger('BILLREC_CREATE', $object));
	}

	public function testUnknownTriggerStaysNull(): void
	{
		$this->assertNull($this->enqueue->eventTypeForTrigger('BOGUS_EVENT', $this->facture(2)));
	}

	public function testCreditnoteDeleteShrinksToIdentity(): void
	{
		$this->assertTrue($this->enqueue->isDeleteEvent('creditnote.deleted'));
		$this->assertFalse($this->enqueue->isDeleteEvent('creditnote.created'));
	}

	public function testCreditnoteTypesAreSubscribable(): void
	{
		$admin = new RestplusTargetAdmin(null);
		$types = $admin->eventTypes();
		foreach (RestplusWebhookEnqueue::CREDITNOTE_EVENT_TYPES as $eventType) {
			$this->assertContains($eventType, $types);
		}
		// The derived types must not collide with the trigger-mapped ones.
		$this->assertCount(count($types), array_unique($types));
	}

	public function testCreditnoteTypesGroupUnderTheirOwnResource(): void
	{
		$admin = new RestplusTargetAdmin(null);
		$groups = $admin->eventTypesGroupedByResource();
		$this->assertArrayHasKey('creditnote', $groups);
		$this->assertContains('creditnote.created', $groups['creditnote']);
	}
}
