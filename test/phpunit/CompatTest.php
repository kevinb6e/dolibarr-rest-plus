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
 * Unit tests for RestplusCompat.
 *
 * No database. No Dolibarr. The version is injected, so every supported
 * Dolibarr version is checked against the columns it actually carries.
 */
final class CompatTest extends TestCase
{
	public function testFkSocieteRibIsAbsentBefore21(): void
	{
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('fk_societe_rib', '20.0.0'));
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('fk_societe_rib', '20.0.3'));
	}

	public function testFkSocieteRibExistsSince21(): void
	{
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('fk_societe_rib', '21.0.0'));
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('fk_societe_rib', '21.0.0-beta'));
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('fk_societe_rib', '24.0.0'));
	}

	public function testRuleForLinesDatesIsAbsentBefore22(): void
	{
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('rule_for_lines_dates', '20.0.0'));
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('rule_for_lines_dates', '21.0.0'));
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('rule_for_lines_dates', '21.0.2'));
	}

	public function testRuleForLinesDatesExistsSince22(): void
	{
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('rule_for_lines_dates', '22.0.0'));
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('rule_for_lines_dates', '24.0.0'));
	}

	public function testColumnPresentOnEverySupportedVersionIsAlwaysWritable(): void
	{
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('titre', '20.0.0'));
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('fk_cond_reglement', '20.0.0'));
	}

	public function testUnreadableVersionRefusesEveryColumn(): void
	{
		// Without a readable version the safe answer is no for every column, mapped or not.
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('fk_societe_rib', ''));
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('rule_for_lines_dates', ''));
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('titre', ''));
	}

	public function testVersionBelowTheOldestSupportedRefusesEveryColumn(): void
	{
		// The module supports 20.0 and up, an older schema must never receive the insert.
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('titre', '19.0.0'));
		$this->assertFalse(RestplusCompat::factureRecSupportsColumn('fk_societe_rib', '19.0.0'));
		$this->assertTrue(RestplusCompat::factureRecSupportsColumn('titre', '20.0.0'));
	}

	public function testGetUrlContentTimeoutsAreSupportedSince22(): void
	{
		// The per-call timeout arguments of getURLContent appeared in 22.0.
		$this->assertFalse(RestplusCompat::getUrlContentSupportsTimeouts('20.0.0'));
		$this->assertFalse(RestplusCompat::getUrlContentSupportsTimeouts('20.0.4'));
		$this->assertFalse(RestplusCompat::getUrlContentSupportsTimeouts('21.0.2'));
		$this->assertTrue(RestplusCompat::getUrlContentSupportsTimeouts('22.0.0'));
		$this->assertTrue(RestplusCompat::getUrlContentSupportsTimeouts('24.0.0'));
	}

	public function testGetUrlContentTimeoutsRefuseUnreadableVersions(): void
	{
		// Without a readable version the safe answer is no, extra arguments
		// would be silently ignored on an unknown signature.
		$this->assertFalse(RestplusCompat::getUrlContentSupportsTimeouts(''));
		$this->assertFalse(RestplusCompat::getUrlContentSupportsTimeouts('19.0.0'));
	}
}
