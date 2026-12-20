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

use Luracast\Restler\RestException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the accounting endpoint rights guard.
 */
final class AccountingAccessTest extends TestCase
{
	private function user(int $socid, bool $allowed): object
	{
		return new class ($socid, $allowed) {
			public int $socid;

			private bool $allowed;

			public function __construct(int $socid, bool $allowed)
			{
				$this->socid = $socid;
				$this->allowed = $allowed;
			}

			public function hasRight(string $module, string $permission, string $subpermission = ''): bool
			{
				return $this->allowed && $module === 'accounting' && $permission === 'mouvements' && $subpermission === 'lire';
			}
		};
	}

	public function testExternalUserIsRefusedEvenWithTheRight(): void
	{
		try {
			RestplusAccounting::requireReadRight($this->user(42, true));
			$this->fail('Expected 403 for external user');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
			$this->assertStringContainsString('External users', $e->getMessage());
		}
	}

	public function testInternalUserWithoutLedgerRightIsRefused(): void
	{
		try {
			RestplusAccounting::requireReadRight($this->user(0, false));
			$this->fail('Expected 403 without right');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
			$this->assertStringContainsString('accounting ledger', $e->getMessage());
		}
	}

	public function testInternalUserWithLedgerRightIsAllowed(): void
	{
		RestplusAccounting::requireReadRight($this->user(0, true));
		$this->assertTrue(true);
	}

	private function writeUser(int $socid, bool $allowed): object
	{
		return new class ($socid, $allowed) {
			public int $socid;

			private bool $allowed;

			public function __construct(int $socid, bool $allowed)
			{
				$this->socid = $socid;
				$this->allowed = $allowed;
			}

			public function hasRight(string $module, string $permission, string $subpermission = ''): bool
			{
				return $this->allowed && $module === 'accounting' && $permission === 'mouvements' && $subpermission === 'creer';
			}
		};
	}

	public function testWriteRefusesExternalUserEvenWithTheRight(): void
	{
		try {
			RestplusAccounting::requireWriteRight($this->writeUser(42, true));
			$this->fail('Expected 403 for external user');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
			$this->assertStringContainsString('External users', $e->getMessage());
		}
	}

	public function testWriteRefusesInternalUserWithoutWriteRight(): void
	{
		try {
			RestplusAccounting::requireWriteRight($this->writeUser(0, false));
			$this->fail('Expected 403 without right');
		} catch (RestException $e) {
			$this->assertSame(403, $e->getCode());
			$this->assertStringContainsString('write the accounting ledger', $e->getMessage());
		}
	}

	public function testWriteAllowsInternalUserWithWriteRight(): void
	{
		RestplusAccounting::requireWriteRight($this->writeUser(0, true));
		$this->assertTrue(true);
	}
}
