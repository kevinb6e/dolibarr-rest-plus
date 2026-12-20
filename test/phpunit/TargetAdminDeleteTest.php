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

require_once __DIR__.'/../../class/targetadmin.class.php';

/**
 * Unit tests for the delivery cleanup of RestplusTargetAdmin::deleteTarget.
 *
 * Kept in its own file so concurrent work on the other target admin
 * tests never collides with these.
 */
final class TargetAdminDeleteTest extends TestCase
{
	private function targetRow(): object
	{
		return (object) array('rowid' => 7, 'label' => 'l', 'url' => 'u', 'secret' => 's', 'active' => 1, 'date_creation' => '2026-01-01');
	}

	public function testDeleteTargetRemovesItsDeliveryRows(): void
	{
		// A delivery without its target can never be sent, the row must
		// not linger as an orphan once the target is gone.
		$db = new FakeDoliDB();
		$db->fetchQueue[] = $this->targetRow();
		$db->affectedRows = 1;
		$admin = new RestplusTargetAdmin($db);

		$this->assertTrue($admin->deleteTarget(7, 1));

		$deletes = array_values(array_filter(
			$db->queries,
			fn (string $sql) => str_contains($sql, 'DELETE FROM llx_restplus_delivery')
		));
		$this->assertCount(1, $deletes);
		$this->assertStringContainsString('fk_target = 7', $deletes[0]);
	}

	public function testDeleteTargetRollsBackWhenTheDeliveryDeleteFails(): void
	{
		$db = new FakeDoliDB();
		$db->fetchQueue[] = $this->targetRow();
		$db->affectedRows = 1;
		// SELECT target and DELETE subscriptions succeed, DELETE deliveries fails.
		$db->queryResults = array(true, true, false);
		$admin = new RestplusTargetAdmin($db);

		try {
			$admin->deleteTarget(7, 1);
			$this->fail('A failed delivery delete must abort the target delete');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('deliveries', $e->getMessage());
		}
		$this->assertSame(1, $db->rollbacks);
		$this->assertSame(0, $db->commits);
	}
}
