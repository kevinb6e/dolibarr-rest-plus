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

/**
 * Receipt file storage for expense reports.
 *
 * Files live under the module data directory, never under a path supplied
 * by the caller. Names are reduced to a safe basename so traversal and
 * hidden files cannot escape the per report directory.
 */
class RestplusReceiptStore
{
	/** @var int Maximum decoded receipt size in bytes */
	public const MAX_BYTES = 10485760;

	/**
	 * Reduce a caller supplied filename to a safe basename.
	 *
	 * @param string $filename Raw filename
	 * @return string Safe basename without traversal or control characters
	 * @throws RestException 400 When the name is empty after sanitizing
	 */
	public static function sanitizeFilename(string $filename): string
	{
		$name = basename(str_replace('\\', '/', $filename));
		$name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? '';
		$name = ltrim($name, '.');
		if ($name === '' || $name === '.' || $name === '..') {
			throw new RestException(400, 'Invalid receipt filename');
		}
		return $name;
	}

	/**
	 * Reduce a storage namespace to a safe directory segment.
	 *
	 * @param string $namespace Caller supplied namespace
	 * @return string Safe segment, empty when neither letters nor digits remain
	 */
	private static function sanitizeNamespace(string $namespace): string
	{
		return (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($namespace));
	}

	/**
	 * Directory holding the receipts of one resource.
	 *
	 * The default namespace keeps the historical path for employee expense
	 * reports; other resources use their own segment so equal rowids never share files.
	 *
	 * @param int    $expenseId Resource rowid
	 * @param string $namespace Resource namespace, defaults to expenses
	 * @return string Absolute directory path
	 */
	public static function directory(int $expenseId, string $namespace = 'expenses'): string
	{
		$safe = self::sanitizeNamespace($namespace);
		if ($safe === '' || $safe === 'expenses') {
			return DOL_DATA_ROOT.'/restplus/receipts/'.((int) $expenseId);
		}
		return DOL_DATA_ROOT.'/restplus/receipts/'.$safe.'/'.((int) $expenseId);
	}

	/**
	 * Decode and persist a base64 receipt.
	 *
	 * @param int    $expenseId Resource rowid
	 * @param string $filename  Caller filename
	 * @param string $content   Base64 encoded content
	 * @param string $namespace Storage namespace
	 * @return array{filename: string, size: int}
	 * @throws RestException 400 On invalid base64 or oversized content
	 * @throws RestException 500 When the directory or file cannot be written
	 */
	public static function save(int $expenseId, string $filename, string $content, string $namespace = 'expenses'): array
	{
		$safeName = self::sanitizeFilename($filename);
		$bytes = base64_decode($content, true);
		if ($bytes === false) {
			throw new RestException(400, 'Receipt content must be valid base64');
		}
		if (strlen($bytes) > self::MAX_BYTES) {
			throw new RestException(400, 'Receipt exceeds the maximum allowed size');
		}

		$directory = self::directory($expenseId, $namespace);
		if (!is_dir($directory) && !dol_mkdir($directory)) {
			throw new RestException(500, 'Unable to create the receipt directory');
		}
		$path = $directory.'/'.$safeName;
		if (file_put_contents($path, $bytes) === false) {
			throw new RestException(500, 'Unable to store the receipt');
		}

		return array('filename' => $safeName, 'size' => strlen($bytes));
	}

	/**
	 * Resolve a receipt path inside the report directory.
	 *
	 * @param int    $expenseId Resource rowid
	 * @param string $filename  Caller filename
	 * @param string $namespace Storage namespace
	 * @return string Absolute path of an existing file
	 * @throws RestException 404 When the file does not exist
	 */
	public static function path(int $expenseId, string $filename, string $namespace = 'expenses'): string
	{
		$safeName = self::sanitizeFilename($filename);
		$path = self::directory($expenseId, $namespace).'/'.$safeName;
		if (!is_file($path)) {
			throw new RestException(404, 'Receipt not found');
		}
		return $path;
	}

	/**
	 * List stored receipt names of one expense report.
	 *
	 * @param int    $expenseId Resource rowid
	 * @param string $namespace Storage namespace
	 * @return array<int,string> Safe filenames
	 */
	public static function listFiles(int $expenseId, string $namespace = 'expenses'): array
	{
		$directory = self::directory($expenseId, $namespace);
		if (!is_dir($directory)) {
			return array();
		}
		$files = array();
		foreach ((array) scandir($directory) as $entry) {
			if (is_string($entry) && $entry !== '.' && $entry !== '..' && is_file($directory.'/'.$entry)) {
				$files[] = $entry;
			}
		}
		sort($files);
		return $files;
	}

	/**
	 * Remove every stored receipt of one resource.
	 *
	 * Names come from the directory itself, never from a request, so only
	 * files created by save() are unlinked.
	 *
	 * @param int    $expenseId Resource rowid
	 * @param string $namespace Storage namespace
	 * @return void
	 */
	public static function remove(int $expenseId, string $namespace = 'expenses'): void
	{
		$directory = self::directory($expenseId, $namespace);
		if (!is_dir($directory)) {
			return;
		}
		foreach ((array) scandir($directory) as $entry) {
			if (is_string($entry) && $entry !== '.' && $entry !== '..' && is_file($directory.'/'.$entry)) {
				@unlink($directory.'/'.$entry);
			}
		}
		@rmdir($directory);
	}
}
