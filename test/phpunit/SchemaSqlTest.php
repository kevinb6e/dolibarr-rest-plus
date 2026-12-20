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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Schema tests on the individual SQL files (the single source of truth,
 * loaded at activation by _load_tables).
 *
 * The index size test guards the InnoDB 767 byte key limit that old MySQL
 * and MariaDB configurations enforce, with utf8mb4 worst case bytes per
 * character.
 */
final class SchemaSqlTest extends TestCase
{
	private const SQL_DIR = __DIR__.'/../../sql';
	// InnoDB configurations without large prefix support reject keys over 767 bytes.
	private const INNODB_KEY_LIMIT = 767;

	/**
	 * @return array<string,array<string,string>> Table name => column name => type declaration
	 */
	private function columnsFromFile(string $file): array
	{
		$sql = $this->normalize((string) file_get_contents($file));
		$tables = array();
		if (preg_match_all('/create table (if not exists )?(\w+)\s*\((.*?)\)\s*engine=/s', $sql, $matches, PREG_SET_ORDER) === false) {
			return $tables;
		}
		foreach ($matches as $match) {
			$columns = array();
			foreach ($this->splitTopLevel($match[3]) as $definition) {
				if (preg_match('/^(\w+)\s+(\w+)(\s*\(\s*(\d+)\s*\))?/', $definition, $column) !== 1) {
					continue;
				}
				$columns[$column[1]] = $column[2].(isset($column[4]) ? '('.$column[4].')' : '');
			}
			ksort($columns);
			$tables[$match[2]] = $columns;
		}
		ksort($tables);
		return $tables;
	}

	/**
	 * @return array<string,array{unique: bool, columns: array<int,string>}> Index name => definition
	 */
	private function indexesFromFile(string $file): array
	{
		$sql = $this->normalize((string) file_get_contents($file));
		$indexes = array();
		if (preg_match_all('/alter table (\w+) add (unique )?index (\w+)\s*\(([^)]+)\)/s', $sql, $matches, PREG_SET_ORDER) === false) {
			return $indexes;
		}
		foreach ($matches as $match) {
			$columns = array_map('trim', explode(',', $match[4]));
			$indexes[$match[1].'.'.$match[3]] = array('unique' => $match[2] !== '', 'columns' => $columns);
		}
		ksort($indexes);
		return $indexes;
	}

	private function normalize(string $sql): string
	{
		$sql = preg_replace('/--[^\n]*/', ' ', $sql);
		return strtolower((string) preg_replace('/\s+/', ' ', (string) $sql));
	}

	/**
	 * @return array<int,string>
	 */
	private function splitTopLevel(string $list): array
	{
		$parts = array();
		$depth = 0;
		$current = '';
		foreach (str_split($list) as $char) {
			if ($char === '(') {
				$depth++;
			} elseif ($char === ')') {
				$depth--;
			}
			if ($char === ',' && $depth === 0) {
				$parts[] = trim($current);
				$current = '';
				continue;
			}
			$current .= $char;
		}
		if (trim($current) !== '') {
			$parts[] = trim($current);
		}
		return $parts;
	}

	/**
	 * Worst case bytes of one index column under utf8mb4.
	 */
	private function columnBytes(string $type): int
	{
		if (preg_match('/^varchar\((\d+)\)$/', $type, $match) === 1) {
			return 4 * (int) $match[1];
		}
		$fixed = array('integer' => 4, 'int' => 4, 'datetime' => 8, 'double' => 8, 'timestamp' => 4);
		if (isset($fixed[$type])) {
			return $fixed[$type];
		}
		// A type this test cannot size must not silent-pass the limit check.
		throw new RuntimeException('Unknown column type to size: '.$type);
	}

	public function testIndexesFitTheInnoDBKeyByteLimit(): void
	{
		$tables = array();
		foreach (glob(self::SQL_DIR.'/llx_restplus_*.sql') as $file) {
			if (str_ends_with($file, '.key.sql')) {
				continue;
			}
			$tables = array_merge($tables, $this->columnsFromFile($file));
		}

		foreach (glob(self::SQL_DIR.'/llx_restplus_*.key.sql') as $file) {
			foreach ($this->indexesFromFile($file) as $name => $index) {
				$table = strstr($name, '.', true);
				$bytes = 0;
				foreach ($index['columns'] as $column) {
					$this->assertArrayHasKey($column, $tables[$table], 'Index '.$name.' references unknown column '.$column);
					$bytes += $this->columnBytes($tables[$table][$column]);
				}
				$this->assertLessThanOrEqual(
					self::INNODB_KEY_LIMIT,
					$bytes,
					'Index '.$name.' needs '.$bytes.' bytes, over the '.self::INNODB_KEY_LIMIT.' byte InnoDB limit'
				);
			}
		}
	}
}
