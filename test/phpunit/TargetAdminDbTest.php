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

require_once __DIR__.'/../../class/webhookenqueue.class.php';
require_once __DIR__.'/../../class/targetadmin.class.php';

/**
 * Unit tests for the database methods of RestplusTargetAdmin.
 *
 * FakeDoliDB records the SQL and replays scripted results, so the
 * affected-row guards and the entity scoping are checked without a database.
 */
final class TargetAdminDbTest extends TestCase
{
	public function testUpdateTargetReturnsFalseWhenNoRowMatches(): void
	{
		// A zero row update means the target is missing or owned by another entity.
		$db = new FakeDoliDB();
		$db->affectedRows = 0;
		$admin = new RestplusTargetAdmin($db);

		$this->assertFalse($admin->updateTarget(7, 1, 'label', 'https://example.com/hook', true));
	}

	public function testUpdateTargetReturnsTrueWhenARowIsUpdated(): void
	{
		$db = new FakeDoliDB();
		$db->affectedRows = 1;
		$admin = new RestplusTargetAdmin($db);

		$this->assertTrue($admin->updateTarget(7, 1, 'label', 'https://example.com/hook', true));

		$sql = (string) end($db->queries);
		$this->assertStringContainsString('WHERE rowid = 7 AND entity = 1', $sql);
	}

	public function testRegenerateSecretReturnsNullWhenNoRowMatches(): void
	{
		// Returning a secret nobody stored would lock the receiver out silently.
		$db = new FakeDoliDB();
		$db->affectedRows = 0;
		$admin = new RestplusTargetAdmin($db);

		$this->assertNull($admin->regenerateSecret(7, 1));
	}

	public function testRegenerateSecretReturnsTheNewSecretOnSuccess(): void
	{
		$db = new FakeDoliDB();
		$db->affectedRows = 1;
		$admin = new RestplusTargetAdmin($db);

		$secret = $admin->regenerateSecret(7, 1);

		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $secret);
		$sql = (string) end($db->queries);
		$this->assertStringContainsString('WHERE rowid = 7 AND entity = 1', $sql);
	}

	public function testDeleteTargetAbortsWhenTargetIsNotInEntity(): void
	{
		// The subscription table has no entity column, so the target check
		// is the only guard against a cross-entity delete.
		$db = new FakeDoliDB();
		// fetchQueue stays empty: fetchTarget finds no row.
		$admin = new RestplusTargetAdmin($db);

		$this->assertFalse($admin->deleteTarget(7, 2));
		$this->assertCount(1, $db->queries);
		$this->assertStringContainsString('SELECT', $db->queries[0]);
		$this->assertSame(0, $db->begins);
	}

	public function testDeleteTargetRollsBackWhenTheDeleteMatchesNoRow(): void
	{
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7, 'label' => 'l', 'url' => 'u', 'secret' => 's', 'active' => 1, 'date_creation' => '2026-01-01');
		$db->affectedRows = 0;
		$admin = new RestplusTargetAdmin($db);

		$this->assertFalse($admin->deleteTarget(7, 1));
		$this->assertSame(1, $db->rollbacks);
		$this->assertSame(0, $db->commits);
	}

	public function testDeleteTargetCommitsOnSuccess(): void
	{
		$db = new FakeDoliDB();
		$db->fetchQueue[] = (object) array('rowid' => 7, 'label' => 'l', 'url' => 'u', 'secret' => 's', 'active' => 1, 'date_creation' => '2026-01-01');
		$db->affectedRows = 1;
		$admin = new RestplusTargetAdmin($db);

		$this->assertTrue($admin->deleteTarget(7, 1));
		$this->assertSame(1, $db->commits);
		$this->assertSame(0, $db->rollbacks);
	}

	public function testListDeliveriesAppliesTheOffset(): void
	{
		$db = new FakeDoliDB();
		$admin = new RestplusTargetAdmin($db);

		$admin->listDeliveries(1, null, null, null, 100, 100);

		$sql = (string) end($db->queries);
		$this->assertStringContainsString('LIMIT 100, 100', $sql);
	}

	public function testListDeliveriesKeepsRowsWhoseEventIsGone(): void
	{
		// An INNER JOIN hides deliveries whose event row was purged, the admin log must show them.
		$db = new FakeDoliDB();
		$admin = new RestplusTargetAdmin($db);

		$admin->listDeliveries(1);

		$sql = (string) end($db->queries);
		$this->assertStringContainsString('LEFT JOIN llx_restplus_event', $sql);
		$this->assertStringContainsString('COALESCE(e.type, d.fk_event)', $sql);
		// The entity filter must not discard the rows the LEFT JOIN just saved.
		$this->assertStringContainsString('e.event_id IS NULL', $sql);
	}

	public function testReplayDeliveryUsesAPortableExistsGuard(): void
	{
		// UPDATE with INNER JOIN is MySQL only, PostgreSQL rejects it.
		$db = new FakeDoliDB();
		$db->affectedRows = 1;
		$admin = new RestplusTargetAdmin($db);

		$this->assertTrue($admin->replayDelivery(7, 2));

		$sql = (string) end($db->queries);
		$this->assertStringNotContainsString('INNER JOIN', $sql);
		$this->assertStringContainsString('WHERE rowid = 7', $sql);
		$this->assertStringContainsString("status = 'failed'", $sql);
		$this->assertStringContainsString('EXISTS (SELECT 1 FROM llx_restplus_event', $sql);
		$this->assertStringContainsString('e.entity = 2', $sql);
	}
}
