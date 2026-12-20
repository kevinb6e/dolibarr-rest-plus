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

// The bootstrap is shared with other tickets, so this test loads its own subject.
// A missing require there must never break this suite.
require_once __DIR__.'/../../class/deliveryworker.class.php';

/**
 * Unit tests for DolibridgeDeliveryWorker.
 *
 * No database. No network. Only the pure decision methods are covered here.
 * The HTTP loop itself is exercised by the capture script seam later.
 */
final class DeliveryWorkerTest extends TestCase
{
	private DolibridgeDeliveryWorker $worker;

	protected function setUp(): void
	{
		$this->worker = new DolibridgeDeliveryWorker(null);
	}

	public function testSignatureHeaderMatchesKnownHmacVector(): void
	{
		// Vector computed once with hash_hmac outside the suite, so the test
		// pins the algorithm instead of mirroring the implementation.
		$header = $this->worker->computeSignatureHeader(
			'whsec_MockSecret123',
			1797777000,
			'{"id":"evt_abc123","type":"invoice.created"}'
		);

		$this->assertSame(
			't=1797777000,v1=9a153de5ddde76b1647fe8ce09e3333ffbf8b2ce9118b6e7e0ba42ff3b2eab28',
			$header
		);
	}

	public function testSignatureHeaderFormatIsStripeStyle(): void
	{
		$header = $this->worker->computeSignatureHeader('secret', 1797777000, 'payload');

		// Receivers parse this header with a split on comma then on equals.
		$this->assertMatchesRegularExpression('/^t=\d+,v1=[0-9a-f]{64}$/', $header);
	}

	public function testSignatureChangesWithTimestamp(): void
	{
		// A captured request must not verify at a later time, so the timestamp
		// feeds the HMAC instead of being appended after it.
		$first = $this->worker->computeSignatureHeader('secret', 1000, 'payload');
		$second = $this->worker->computeSignatureHeader('secret', 2000, 'payload');

		$this->assertNotSame($first, $second);
	}

	public function testSignatureChangesWithPayload(): void
	{
		$first = $this->worker->computeSignatureHeader('secret', 1000, 'payloadA');
		$second = $this->worker->computeSignatureHeader('secret', 1000, 'payloadB');

		$this->assertNotSame($first, $second);
	}

	public function testDelayBeforeAttemptFollowsBackoffSchedule(): void
	{
		// Attempt 1 goes out immediately because the enqueue sets next_attempt_at
		// to the creation date. Later attempts wait on a fixed schedule so a
		// short receiver outage does not lose the event.
		$this->assertSame(0, $this->worker->delayBeforeAttempt(1));
		$this->assertSame(30, $this->worker->delayBeforeAttempt(2));
		$this->assertSame(300, $this->worker->delayBeforeAttempt(3));
		$this->assertSame(1800, $this->worker->delayBeforeAttempt(4));
		$this->assertSame(7200, $this->worker->delayBeforeAttempt(5));
		$this->assertSame(7200, $this->worker->delayBeforeAttempt(10));
	}

	public function testSuccessMarksDeliverySentAtAnyAttempt(): void
	{
		$this->assertSame('sent', $this->worker->nextStatusForAttempt(true, 1));
		$this->assertSame('sent', $this->worker->nextStatusForAttempt(true, 7));
	}

	public function testFailureKeepsDeliveryPendingBelowMaxAttempts(): void
	{
		for ($attempts = 1; $attempts < DolibridgeDeliveryWorker::MAX_ATTEMPTS; $attempts++) {
			$this->assertSame('pending', $this->worker->nextStatusForAttempt(false, $attempts), 'Attempts '.$attempts);
		}
	}

	public function testFailureAtMaxAttemptsMarksDeliveryFailed(): void
	{
		// A delivery that exhausts its attempts must leave the queue, otherwise
		// the cron would retry it forever and hide the loss from the admin.
		$this->assertSame('failed', $this->worker->nextStatusForAttempt(false, DolibridgeDeliveryWorker::MAX_ATTEMPTS));
		$this->assertSame('failed', $this->worker->nextStatusForAttempt(false, DolibridgeDeliveryWorker::MAX_ATTEMPTS + 1));
	}

	public function testSuccessCodeAcceptsOnly2xxWithoutCurlError(): void
	{
		$this->assertTrue($this->worker->isSuccessCode(200, 0));
		$this->assertTrue($this->worker->isSuccessCode(201, 0));
		$this->assertTrue($this->worker->isSuccessCode(204, 0));
		$this->assertFalse($this->worker->isSuccessCode(301, 0));
		$this->assertFalse($this->worker->isSuccessCode(404, 0));
		$this->assertFalse($this->worker->isSuccessCode(500, 0));
		// A curl failure can come back with an http code of 0, never trust the code alone.
		$this->assertFalse($this->worker->isSuccessCode(0, 7));
		$this->assertFalse($this->worker->isSuccessCode(200, 7));
	}
}
