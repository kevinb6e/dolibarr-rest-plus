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

/**
 * Per-install secret pepper for the keyed hashes of the module.
 *
 * The API key and idempotency key hashes must resist a database leak,
 * so they are HMACed with a secret that never reaches the database.
 * The pepper lives in a file under DOL_DATA_ROOT, generated on first
 * use. Losing the file orphans every stored hash, which only costs
 * rate limit buckets and idempotency rows, never credentials.
 */
final class RestplusPepper
{
	/** @var array<string,string> Resolved peppers, cached per file */
	private static $cache = array();

	/**
	 * The per-install pepper, generated on first call.
	 *
	 * @param string|null $file Pepper file, defaults to DOL_DATA_ROOT/restplus/pepper.bin. Injected in tests.
	 * @return string 64 lowercase hex characters
	 * @throws RuntimeException When the pepper file exists but is empty or unreadable
	 */
	public static function get(?string $file = null): string
	{
		$file = $file ?? self::defaultFile();
		if (isset(self::$cache[$file])) {
			return self::$cache[$file];
		}

		if (!is_file($file)) {
			$dir = dirname($file);
			if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
				throw new RuntimeException('Cannot create the restplus pepper directory: '.$dir);
			}
			// Exclusive create, so two concurrent first requests cannot generate different peppers.
			$fp = @fopen($file, 'x');
			if ($fp !== false) {
				$pepper = bin2hex(random_bytes(32));
				fwrite($fp, $pepper);
				fclose($fp);
				chmod($file, 0600);

				return self::$cache[$file] = $pepper;
			}
			// Another process won the create race, its pepper is read below.
		}

		$pepper = trim((string) @file_get_contents($file));
		if ($pepper === '') {
			// shortcut: a crash between create and write leaves an empty file, delete it to regenerate
			throw new RuntimeException('Restplus pepper file is empty or unreadable: '.$file);
		}

		return self::$cache[$file] = $pepper;
	}

	/**
	 * The default pepper file path, outside the database.
	 *
	 * @return string Absolute path
	 */
	private static function defaultFile(): string
	{
		$root = defined('DOL_DATA_ROOT') ? rtrim((string) DOL_DATA_ROOT, '/\\') : sys_get_temp_dir();

		return $root.'/restplus/pepper.bin';
	}
}
