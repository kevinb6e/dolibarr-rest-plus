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

require_once __DIR__.'/../../class/purge.class.php';

/**
 * Unit tests for RestplusPurge.
 *
 * FakeDoliDB records the SQL, so the aged out tables and the cutoff
 * math are checked without a database.
 */
final class PurgeTest extends TestCase
{
	protected function setUp(): void
	{
		unset($GLOBALS['conf']);
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf']);
	}

	/**
	 * Find the recorded query targeting the given table.
	 *
	 * @param FakeDoliDB $db Recorded queries
	 * @param string $table Table name without prefix
	 * @return string The matching SQL, empty when none
	 */
	private function queryFor(FakeDoliDB $db, string $table): string
	{
		foreach ($db->queries as $sql) {
			if (str_contains($sql, 'llx_'.$table)) {
				return $sql;
			}
		}
		return '';
	}

	public function testRunPurgesEveryAgedOutTable(): void
	{
		$db = new FakeDoliDB();
		$purge = new RestplusPurge($db);

		$this->assertSame(0, $purge->run());

		$this->assertStringContainsString('DELETE FROM llx_restplus_event', $this->queryFor($db, 'restplus_event'));
		$this->assertStringContainsString('DELETE FROM llx_restplus_idempotencykey', $this->queryFor($db, 'restplus_idempotencykey'));
		$this->assertStringContainsString('DELETE FROM llx_restplus_ratelimit', $this->queryFor($db, 'restplus_ratelimit'));
	}

	public function testRunScansEventsOlderThanThirtyDays(): void
	{
		$db = new FakeDoliDB();
		$purge = new RestplusPurge($db);
		$purge->run();

		$sql = $this->queryFor($db, 'restplus_event');
		$this->assertMatchesRegularExpression("/date_creation < '([^']+)'/", $sql);
		preg_match("/date_creation < '([^']+)'/", $sql, $matches);
		$this->assertEqualsWithDelta(time() - 30 * 86400, strtotime($matches[1]), 5);
	}

	public function testRunScansIdempotencyKeysOlderThanTheConfiguredTtl(): void
	{
		// Without $conf the code default TTL of 86400 seconds applies.
		$db = new FakeDoliDB();
		$purge = new RestplusPurge($db);
		$purge->run();

		$sql = $this->queryFor($db, 'restplus_idempotencykey');
		$this->assertMatchesRegularExpression("/date_creation < '([^']+)'/", $sql);
		preg_match("/date_creation < '([^']+)'/", $sql, $matches);
		$this->assertEqualsWithDelta(time() - 86400, strtotime($matches[1]), 5);
	}

	public function testRunScansRatelimitBucketsIdleForThirtyDays(): void
	{
		$db = new FakeDoliDB();
		$purge = new RestplusPurge($db);
		$purge->run();

		$sql = $this->queryFor($db, 'restplus_ratelimit');
		$this->assertMatchesRegularExpression('/last_refill < (\d+)/', $sql);
		preg_match('/last_refill < (\d+)/', $sql, $matches);
		$this->assertEqualsWithDelta(time() - 30 * 86400, (int) $matches[1], 5);
	}

	public function testRunReturnsMinusOneWhenADeleteFails(): void
	{
		$db = new FakeDoliDB();
		$db->queryResults = array(false);
		$purge = new RestplusPurge($db);

		$this->assertSame(-1, $purge->run());
		$this->assertNotSame('', $purge->error);
	}
}
