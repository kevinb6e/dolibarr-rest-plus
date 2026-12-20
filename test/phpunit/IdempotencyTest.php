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
 * Unit tests for RestplusIdempotency pure decision logic.
 *
 * No database. No Dolibarr. The hashing, TTL, and decision rules are static
 * pure functions, so every idempotency acceptance rule is checked here.
 * The persistence methods need a real DoliDB and stay covered by the REST
 * integration layer.
 */
final class IdempotencyTest extends TestCase
{
	private const NOW = 1766000000;

	public function testTtlIsTwentyFourHours(): void
	{
		$this->assertSame(86400, RestplusIdempotency::TTL_SECONDS);
	}

	public function testHashKeyIsSha256OfRawKey(): void
	{
		$this->assertSame(hash('sha256', 'cf0b6e47-3d1a'), RestplusIdempotency::hashKey('cf0b6e47-3d1a'));
		$this->assertSame(64, strlen(RestplusIdempotency::hashKey('cf0b6e47-3d1a')));
	}

	public function testHashKeyDiffersPerKey(): void
	{
		$this->assertNotSame(RestplusIdempotency::hashKey('key-a'), RestplusIdempotency::hashKey('key-b'));
	}

	public function testHashRequestIsSha256OfJsonPayload(): void
	{
		$data = ['socid' => 7, 'lines' => [['desc' => 'x', 'subprice' => 1999]]];

		$this->assertSame(hash('sha256', json_encode($data)), RestplusIdempotency::hashRequest($data));
	}

	public function testHashRequestMatchesIdenticalPayloads(): void
	{
		// A network retry sends the same payload, so the hash must not depend on anything else.
		$first = ['socid' => 7, 'ref_client' => 'CMD-42'];
		$retry = ['socid' => 7, 'ref_client' => 'CMD-42'];

		$this->assertSame(RestplusIdempotency::hashRequest($first), RestplusIdempotency::hashRequest($retry));
	}

	public function testHashRequestDiffersOnDifferentPayload(): void
	{
		$this->assertNotSame(
			RestplusIdempotency::hashRequest(['socid' => 7]),
			RestplusIdempotency::hashRequest(['socid' => 8])
		);
	}

	public function testIsExpiredBeforeTtl(): void
	{
		$this->assertFalse(RestplusIdempotency::isExpired(self::NOW - 86399, self::NOW));
		$this->assertFalse(RestplusIdempotency::isExpired(self::NOW, self::NOW));
	}

	public function testIsExpiredAtTtlBoundary(): void
	{
		// A key exactly 24h old already counts as new, so clock skew between
		// server nodes cannot resurrect a stale key or block a legit retry.
		$this->assertTrue(RestplusIdempotency::isExpired(self::NOW - 86400, self::NOW));
		$this->assertTrue(RestplusIdempotency::isExpired(self::NOW - 90000, self::NOW));
	}

	public function testIsExpiredAcceptsAnExplicitTtl(): void
	{
		// The admin tunes the TTL through a constant, the boundary math stays the same.
		$this->assertTrue(RestplusIdempotency::isExpired(self::NOW - 60, self::NOW, 30));
		$this->assertFalse(RestplusIdempotency::isExpired(self::NOW - 60, self::NOW, 120));
		$this->assertTrue(RestplusIdempotency::isExpired(self::NOW - 120, self::NOW, 120));
	}

	public function testDecideAcceptsAnExplicitTtl(): void
	{
		$row = $this->row(['date_creation' => self::NOW - 60]);

		$this->assertSame(RestplusIdempotency::STATUS_NEW, RestplusIdempotency::decide($row, 'abc', self::NOW, 30));
		$this->assertSame(RestplusIdempotency::STATUS_REPLAY, RestplusIdempotency::decide($row, 'abc', self::NOW, 120));
	}

	public function testTtlSecondsFallsBackToCodeDefaultWithoutConf(): void
	{
		// The unit suite runs without $conf, so the code default must apply.
		$this->assertSame(86400, RestplusIdempotency::ttlSeconds());
		$this->assertSame(RestplusIdempotency::TTL_SECONDS, RestplusSettings::DEFAULT_IDEMPOTENCY_TTL);
	}

	public function testDecideUnknownKeyIsNew(): void
	{
		$this->assertSame(RestplusIdempotency::STATUS_NEW, RestplusIdempotency::decide(null, 'abc', self::NOW));
	}

	public function testDecideExpiredRowIsNewEvenWithStoredResponse(): void
	{
		// TTL wins over the stored answer, so an old key never replays stale data.
		$row = $this->row(['date_creation' => self::NOW - 90000]);

		$this->assertSame(RestplusIdempotency::STATUS_NEW, RestplusIdempotency::decide($row, 'abc', self::NOW));
	}

	public function testDecideMatchingHashWithResponseIsReplay(): void
	{
		$row = $this->row(['date_creation' => self::NOW - 60]);

		$this->assertSame(RestplusIdempotency::STATUS_REPLAY, RestplusIdempotency::decide($row, 'abc', self::NOW));
	}

	public function testDecideMatchingHashWithoutResponseIsConcurrent(): void
	{
		// A claimed key without a response means another request is still running.
		$row = $this->row(['response_code' => null, 'response_body' => null, 'date_creation' => self::NOW - 60]);

		$this->assertSame(RestplusIdempotency::STATUS_CONCURRENT, RestplusIdempotency::decide($row, 'abc', self::NOW));
	}

	public function testDecideDifferentHashIsMismatch(): void
	{
		$row = $this->row(['date_creation' => self::NOW - 60]);

		$this->assertSame(RestplusIdempotency::STATUS_MISMATCH, RestplusIdempotency::decide($row, 'def', self::NOW));
	}

	public function testDecideMismatchWinsOverConcurrent(): void
	{
		// A different payload is a client bug, not a retry, so the 422 wins
		// even while the original request is still running.
		$row = $this->row(['response_code' => null, 'response_body' => null, 'date_creation' => self::NOW - 60]);

		$this->assertSame(RestplusIdempotency::STATUS_MISMATCH, RestplusIdempotency::decide($row, 'def', self::NOW));
	}

	public function testDecideExpiredRowWithDifferentHashIsNew(): void
	{
		// Expiry is evaluated first, so a stale row never triggers a 422.
		$row = $this->row(['date_creation' => self::NOW - 90000]);

		$this->assertSame(RestplusIdempotency::STATUS_NEW, RestplusIdempotency::decide($row, 'def', self::NOW));
	}

	/**
	 * Build a stored row as fetchRow would return it, with epoch date_creation.
	 *
	 * @param array<string,mixed> $overrides Fields to override
	 * @return array<string,mixed>
	 */
	private function row(array $overrides = []): array
	{
		return array_merge([
			'rowid' => 1,
			'request_hash' => 'abc',
			'response_code' => 201,
			'response_body' => '{"id":42}',
			'date_creation' => self::NOW,
		], $overrides);
	}
}
