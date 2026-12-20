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
 * Unit tests for the webhook events of the new resources.
 */
final class NewResourcesWebhookTest extends TestCase
{
	private RestplusWebhookEnqueue $enqueue;

	protected function setUp(): void
	{
		$this->enqueue = new RestplusWebhookEnqueue(null);
	}

	public function testProposalTriggerCodesMapToEventTypes(): void
	{
		$this->assertSame('proposal.created', $this->enqueue->eventTypeForTrigger('PROPAL_CREATE'));
		$this->assertSame('proposal.updated', $this->enqueue->eventTypeForTrigger('PROPAL_MODIFY'));
		$this->assertSame('proposal.deleted', $this->enqueue->eventTypeForTrigger('PROPAL_DELETE'));
		$this->assertSame('proposal.validated', $this->enqueue->eventTypeForTrigger('PROPAL_VALIDATE'));
		$this->assertSame('proposal.closed', $this->enqueue->eventTypeForTrigger('PROPAL_CLOSE_SIGNED'));
		$this->assertSame('proposal.closed', $this->enqueue->eventTypeForTrigger('PROPAL_CLOSE_REFUSED'));
		$this->assertSame('proposal.sent', $this->enqueue->eventTypeForTrigger('PROPAL_SENTBYMAIL'));
		$this->assertSame('proposal.converted', $this->enqueue->eventTypeForTrigger('PROPAL_CLASSIFY_BILLED'));
	}

	public function testPaymentProductAndExpenseTriggersMap(): void
	{
		$this->assertSame('payment.created', $this->enqueue->eventTypeForTrigger('PAYMENT_CUSTOMER_CREATE'));
		$this->assertSame('payment.updated', $this->enqueue->eventTypeForTrigger('PAYMENT_CUSTOMER_MODIFY'));
		$this->assertSame('payment.deleted', $this->enqueue->eventTypeForTrigger('PAYMENT_CUSTOMER_DELETE'));
		$this->assertSame('payment.sent', $this->enqueue->eventTypeForTrigger('PAYMENT_CUSTOMER_SENT'));
		$this->assertSame('product.created', $this->enqueue->eventTypeForTrigger('PRODUCT_CREATE'));
		$this->assertSame('product.updated', $this->enqueue->eventTypeForTrigger('PRODUCT_MODIFY'));
		$this->assertSame('product.deleted', $this->enqueue->eventTypeForTrigger('PRODUCT_DELETE'));
		$this->assertSame('expense.created', $this->enqueue->eventTypeForTrigger('EXPENSE_REPORT_CREATE'));
		$this->assertSame('expense.updated', $this->enqueue->eventTypeForTrigger('EXPENSE_REPORT_MODIFY'));
		$this->assertSame('expense.deleted', $this->enqueue->eventTypeForTrigger('EXPENSE_REPORT_DELETE'));
		$this->assertSame('expense.validated', $this->enqueue->eventTypeForTrigger('EXPENSE_REPORT_VALIDATE'));
		$this->assertSame('expense.approved', $this->enqueue->eventTypeForTrigger('EXPENSE_REPORT_APPROVE'));
		$this->assertSame('expense.paid', $this->enqueue->eventTypeForTrigger('EXPENSE_REPORT_PAID'));
		$this->assertSame('invoice.sent', $this->enqueue->eventTypeForTrigger('BILL_SENTBYMAIL'));
	}

	public function testNewElementsUseTheirSerializer(): void
	{
		$proposal = new stdClass();
		$proposal->element = 'propal';
		$proposal->id = 4;
		$proposal->ref = 'PR4';
		$proposal->total_ttc = 12.0;
		$proposal->db = new stdClass();

		$out = $this->enqueue->serializeForEvent('proposal.created', $proposal);
		$this->assertSame(4, $out['id']);
		$this->assertSame(1200, $out['total_ttc']);
		$this->assertArrayNotHasKey('db', $out);

		$payment = new stdClass();
		$payment->element = 'payment';
		$payment->id = 8;
		$payment->ref = 'PAY8';
		$payment->amount = 12.0;
		$out = $this->enqueue->serializeForEvent('payment.created', $payment);
		$this->assertSame(1200, $out['amount']);

		$product = new stdClass();
		$product->element = 'product';
		$product->id = 3;
		$product->ref = 'SKU3';
		$product->price = 5.0;
		$out = $this->enqueue->serializeForEvent('product.created', $product);
		$this->assertSame(500, $out['price']);

		$expense = new stdClass();
		$expense->element = 'expensereport';
		$expense->id = 6;
		$expense->ref = 'ER6';
		$expense->total_ttc = 20.0;
		$out = $this->enqueue->serializeForEvent('expense.created', $expense);
		$this->assertSame(2000, $out['total_ttc']);
	}

	public function testBusinessExpenseEventsAndDispatch(): void
	{
		$this->assertSame('businessexpense.created', RestplusWebhookEnqueue::EVENT_BUSINESS_EXPENSE_CREATED);
		$this->assertSame('businessexpense.updated', RestplusWebhookEnqueue::EVENT_BUSINESS_EXPENSE_UPDATED);
		$this->assertSame('businessexpense.deleted', RestplusWebhookEnqueue::EVENT_BUSINESS_EXPENSE_DELETED);

		$expense = new stdClass();
		$expense->element = 'businessexpense';
		$expense->id = 11;
		$expense->label = 'Hosting';
		$expense->amount = 12345;
		$expense->date = 1767607200;
		$expense->category = 'Infrastructure';
		$expense->project = 2;
		$expense->notes = 'Annual';
		$out = $this->enqueue->serializeForEvent('businessexpense.created', $expense);
		$this->assertSame(12345, $out['amount']);
		$this->assertSame('2026-01-05T10:00:00Z', $out['date']);
		$this->assertArrayNotHasKey('element', $out);

		$deleted = $this->enqueue->serializeForEvent('businessexpense.deleted', $expense);
		$this->assertSame(['id', 'ref', 'type'], array_keys($deleted));
		$this->assertSame('businessexpense', $deleted['type']);
	}

	public function testDeleteEventShrinksToIdentity(): void
	{
		$proposal = new stdClass();
		$proposal->element = 'propal';
		$proposal->id = 4;
		$proposal->ref = 'PR4';
		$proposal->total_ttc = 12.0;

		$this->assertSame(['id', 'ref', 'type'], array_keys($this->enqueue->serializeForEvent('proposal.deleted', $proposal)));
	}
}
