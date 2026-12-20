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
 * Unit tests for bankline webhook events.
 */
final class BanklineWebhookTest extends TestCase
{
	private RestplusWebhookEnqueue $enqueue;

	protected function setUp(): void
	{
		$this->enqueue = new RestplusWebhookEnqueue(null);
	}

	public function testBankLineTriggerCodesMapToReliableEvents(): void
	{
		$this->assertSame('bankline.updated', $this->enqueue->eventTypeForTrigger('BANKACCOUNTLINE_MODIFY'));
		$this->assertSame('bankline.deleted', $this->enqueue->eventTypeForTrigger('BANKACCOUNTLINE_DELETE'));
		// Core fires no trigger on line creation and shares MODIFY between update and reconciliation.
		$this->assertNull($this->enqueue->eventTypeForTrigger('BANKACCOUNTLINE_CREATE'));
	}

	public function testEventConstantsAndAdminListing(): void
	{
		$this->assertSame('bankline.updated', RestplusWebhookEnqueue::EVENT_BANKLINE_UPDATED);
		$this->assertSame('bankline.deleted', RestplusWebhookEnqueue::EVENT_BANKLINE_DELETED);

		$admin = new RestplusTargetAdmin(null);
		$types = $admin->eventTypes();
		$this->assertContains('bankline.updated', $types);
		$this->assertContains('bankline.deleted', $types);
		// Core fires no insert trigger and shares MODIFY with reconciliation,
		// so these event types must not exist anywhere.
		$this->assertNotContains('bankline.created', $types);
		$this->assertNotContains('bankline.reconciled', $types);
		$this->assertSame(count($types), count(array_unique($types)));
	}

	public function testBankElementSerializesThroughWhitelist(): void
	{
		$line = new stdClass();
		$line->element = 'bank';
		$line->id = 21;
		$line->dateo = '2026-12-20';
		$line->amount = 99.99;
		$line->label = 'Transfer';
		$line->note = 'secret';
		$line->db = new stdClass();

		$out = $this->enqueue->serializeForEvent('bankline.updated', $line);

		$this->assertSame(21, $out['id']);
		$this->assertSame(9999, $out['amount']);
		$this->assertSame('2026-12-20T00:00:00Z', $out['dateo']);
		$this->assertArrayNotHasKey('note', $out);
		$this->assertArrayNotHasKey('db', $out);
		$this->assertArrayNotHasKey('element', $out);

		$deleted = $this->enqueue->serializeForEvent('bankline.deleted', $line);
		$this->assertSame(['id', 'ref', 'type'], array_keys($deleted));
		$this->assertSame('bank', $deleted['type']);
	}
}
