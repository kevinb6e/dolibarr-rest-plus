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
 * Unit tests for RestplusRateLimit pure token bucket math.
 *
 * No database. No Dolibarr. The bucket decision is a static pure
 * function, so every rate limiting acceptance rule is checked here.
 * The persistence methods need a real DoliDB and stay covered by the
 * REST integration layer.
 */
final class RateLimitTest extends TestCase
{
	private const NOW = 1766000000;

	public function testHashKeyIsHmacWithInstallPepper(): void
	{
		// A plain SHA-256 of the key is crackable from a database leak, the pepper never reaches the database.
		$expected = hash_hmac('sha256', 'cf0b6e47-3d1a', RestplusPepper::get());

		$this->assertSame($expected, RestplusRateLimit::hashKey('cf0b6e47-3d1a'));
		$this->assertNotSame(hash('sha256', 'cf0b6e47-3d1a'), RestplusRateLimit::hashKey('cf0b6e47-3d1a'));
		$this->assertSame(64, strlen(RestplusRateLimit::hashKey('cf0b6e47-3d1a')));
	}

	public function testHashKeyDiffersPerKey(): void
	{
		$this->assertNotSame(RestplusRateLimit::hashKey('key-a'), RestplusRateLimit::hashKey('key-b'));
	}

	public function testLimitPerMinuteFallsBackToCodeDefaultWithoutConf(): void
	{
		// The unit suite runs without $conf, so the code default must apply.
		$this->assertSame(100, RestplusRateLimit::limitPerMinute());
		$this->assertSame(100, RestplusSettings::DEFAULT_RATE_LIMIT_PER_MINUTE);
	}

	public function testSanitizeRateLimitPerMinute(): void
	{
		// An unset constant reads as 0 and must fall back to the default, not disable limiting.
		$this->assertSame(100, RestplusSettings::sanitizeRateLimitPerMinute(0));
		$this->assertSame(100, RestplusSettings::sanitizeRateLimitPerMinute(-3));
		$this->assertSame(1, RestplusSettings::sanitizeRateLimitPerMinute(1));
		$this->assertSame(250, RestplusSettings::sanitizeRateLimitPerMinute(250));
	}

	public function testDecideFreshBucketAllowsAndConsumesOneToken(): void
	{
		$decision = RestplusRateLimit::decide(null, self::NOW, 100);

		$this->assertTrue($decision['allowed']);
		$this->assertSame(99.0, $decision['tokens']);
		$this->assertSame(99, $decision['remaining']);
		$this->assertSame(0, $decision['retry_after']);
	}

	public function testDecideLastTokenAllowsWithZeroRemaining(): void
	{
		$decision = RestplusRateLimit::decide($this->row(1.0, self::NOW), self::NOW, 100);

		$this->assertTrue($decision['allowed']);
		$this->assertSame(0.0, $decision['tokens']);
		$this->assertSame(0, $decision['remaining']);
		$this->assertSame(0, $decision['retry_after']);
	}

	public function testDecideEmptyBucketBlocks(): void
	{
		$decision = RestplusRateLimit::decide($this->row(0.0, self::NOW), self::NOW, 100);

		$this->assertFalse($decision['allowed']);
		$this->assertSame(0, $decision['remaining']);
		// 0.6 second until one token accrues, rounded up so a retry never arrives early.
		$this->assertSame(1, $decision['retry_after']);
	}

	public function testDecideRetryAfterScalesWithLimit(): void
	{
		// One token per second at limit 60, so an empty bucket retry waits 1 second.
		$this->assertSame(1, RestplusRateLimit::decide($this->row(0.0, self::NOW), self::NOW, 60)['retry_after']);
		// One token per minute at limit 1, so an empty bucket retry waits 60 seconds.
		$this->assertSame(60, RestplusRateLimit::decide($this->row(0.0, self::NOW), self::NOW, 1)['retry_after']);
		// Half a token missing at limit 60 still rounds up to 1 second.
		$this->assertSame(1, RestplusRateLimit::decide($this->row(0.5, self::NOW), self::NOW, 60)['retry_after']);
	}

	public function testDecideRefillsWithElapsedTime(): void
	{
		// 30 seconds at limit 100 accrues 50 tokens on an empty bucket.
		$decision = RestplusRateLimit::decide($this->row(0.0, self::NOW - 30), self::NOW, 100);

		$this->assertTrue($decision['allowed']);
		$this->assertSame(49.0, $decision['tokens']);
		$this->assertSame(49, $decision['remaining']);
	}

	public function testDecideRefillCapsAtCapacity(): void
	{
		// An idle bucket never accumulates beyond the per minute limit.
		$decision = RestplusRateLimit::decide($this->row(90.0, self::NOW - 3600), self::NOW, 100);

		$this->assertTrue($decision['allowed']);
		$this->assertSame(99.0, $decision['tokens']);
		$this->assertSame(99, $decision['remaining']);
	}

	public function testDecideBlockedKeepsRefilledTokens(): void
	{
		// A blocked decision still reports the accrued tokens, so persisting
		// them lets the fractional accrual continue instead of resetting.
		$decision = RestplusRateLimit::decide($this->row(0.0, self::NOW - 30), self::NOW, 1);

		$this->assertFalse($decision['allowed']);
		$this->assertSame(0.5, $decision['tokens']);
		$this->assertSame(0, $decision['remaining']);
		$this->assertSame(30, $decision['retry_after']);
	}

	public function testDecideClampsNegativeElapsed(): void
	{
		// Clock skew between nodes must never mint free tokens.
		$decision = RestplusRateLimit::decide($this->row(0.5, self::NOW + 10), self::NOW, 100);

		$this->assertFalse($decision['allowed']);
		$this->assertSame(0.5, $decision['tokens']);
	}

	public function testDecideRemainingFloorsFractionalTokens(): void
	{
		$decision = RestplusRateLimit::decide($this->row(50.5, self::NOW), self::NOW, 100);

		$this->assertTrue($decision['allowed']);
		$this->assertSame(49.5, $decision['tokens']);
		$this->assertSame(49, $decision['remaining']);
	}

	public function testDecideTreatsALimitBelowOneAsOne(): void
	{
		// A hand-edited constant must not divide by zero, the bucket degrades to one request per minute.
		$zero = RestplusRateLimit::decide($this->row(0.0, self::NOW), self::NOW, 0);
		$negative = RestplusRateLimit::decide($this->row(0.0, self::NOW), self::NOW, -5);

		$this->assertFalse($zero['allowed']);
		$this->assertSame(60, $zero['retry_after']);
		$this->assertFalse($negative['allowed']);
		$this->assertSame(60, $negative['retry_after']);
	}

	public function testCheckNeverMovesTheStoredRefillBackwards(): void
	{
		// Clock skew between nodes must not push the stored refill timestamp backwards and mint free tokens.
		$GLOBALS['conf'] = (object) array('entity' => 1);
		$db = new FakeDoliDB();
		$db->fetchQueue = array((object) array('tokens' => 5.0, 'last_refill' => time()));
		$rateLimit = new RestplusRateLimit($db);

		$decision = $rateLimit->check('api-key-1');

		$this->assertTrue($decision['allowed']);
		$sql = (string) end($db->queries);
		$this->assertStringContainsString('GREATEST(last_refill,', $sql);
		unset($GLOBALS['conf']);
	}

	public function testCheckScopesEveryQueryByEntity(): void
	{
		// Two entities sharing one API key must not share one bucket.
		$GLOBALS['conf'] = (object) array('entity' => 2);
		$db = new FakeDoliDB();
		$db->fetchQueue = array((object) array('tokens' => 5.0, 'last_refill' => time()));
		$rateLimit = new RestplusRateLimit($db);

		$rateLimit->check('api-key-1');

		$this->assertCount(2, $db->queries);
		foreach ($db->queries as $sql) {
			$this->assertStringContainsString('entity = 2', $sql);
		}
		unset($GLOBALS['conf']);
	}

	public function testCheckInsertCarriesTheEntity(): void
	{
		// The first claim of a bucket must land in the row of the current entity.
		$GLOBALS['conf'] = (object) array('entity' => 3);
		$db = new FakeDoliDB();
		$rateLimit = new RestplusRateLimit($db);

		$rateLimit->check('api-key-1');

		$this->assertCount(2, $db->queries);
		$insert = $db->queries[1];
		$this->assertStringContainsString('INSERT INTO llx_restplus_ratelimit', $insert);
		$this->assertStringContainsString('(entity, api_key_hash, tokens, last_refill)', $insert);
		$this->assertStringContainsString('VALUES (3,', $insert);
		unset($GLOBALS['conf']);
	}

	/**
	 * Build a stored row as fetchRow would return it.
	 *
	 * @param float $tokens     Stored token count
	 * @param int   $lastRefill Epoch of the last refill
	 * @return array{tokens: float, last_refill: int}
	 */
	private function row(float $tokens, int $lastRefill): array
	{
		return array('tokens' => $tokens, 'last_refill' => $lastRefill);
	}
}
