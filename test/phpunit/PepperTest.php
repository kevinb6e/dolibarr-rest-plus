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
 * Unit tests for RestplusPepper.
 *
 * No database. No Dolibarr. The pepper file path is injected, so the
 * generation, reuse, and failure rules are checked against temp files.
 */
final class PepperTest extends TestCase
{
	public function testGetCreatesAPepperFileAndReusesIt(): void
	{
		$file = $this->tempPath();

		$first = RestplusPepper::get($file);

		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
		$this->assertFileExists($file);
		$this->assertSame($first, trim((string) file_get_contents($file)));
		$this->assertSame($first, RestplusPepper::get($file));
	}

	public function testGetReadsAnExistingPepperFile(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'restplus-pepper-');
		file_put_contents($file, str_repeat('ab', 32));

		$this->assertSame(str_repeat('ab', 32), RestplusPepper::get($file));

		unlink($file);
	}

	public function testGetRejectsAnEmptyPepperFile(): void
	{
		// An empty file means a crash between create and write, hashing with an empty pepper would be worse than failing.
		$file = tempnam(sys_get_temp_dir(), 'restplus-pepper-');
		file_put_contents($file, '');

		$this->expectException(RuntimeException::class);
		RestplusPepper::get($file);
	}

	public function testDifferentInstallsGetDifferentPeppers(): void
	{
		$first = RestplusPepper::get($this->tempPath());
		$second = RestplusPepper::get($this->tempPath());

		$this->assertNotSame($first, $second);
	}

	/**
	 * Build a unique pepper file path inside a not yet existing directory.
	 *
	 * @return string Absolute path
	 */
	private function tempPath(): string
	{
		return sys_get_temp_dir().'/restplus-pepper-test-'.bin2hex(random_bytes(6)).'/pepper.bin';
	}
}
