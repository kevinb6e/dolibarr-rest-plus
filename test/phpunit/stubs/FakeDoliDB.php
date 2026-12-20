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
 * Minimal DoliDB stand-in for the unit suite.
 *
 * Records every query and replays scripted results, so the persistence
 * guards (compare-and-swap, affected rows, delete failures) are checked
 * without a database. Only the methods the module classes call exist.
 */
class FakeDoliDB
{
	/** @var array<int,string> Every SQL string sent to query(), in order */
	public array $queries = array();

	/** @var array<int,mixed> Queue of query() return values, true when empty */
	public array $queryResults = array();

	/** @var array<int,object|false> Queue of fetch_object() rows, false when empty */
	public array $fetchQueue = array();

	/** @var int Value returned by affected_rows() */
	public int $affectedRows = 1;

	/** @var array<int,int> Queue of affected_rows() values, the property above applies when empty */
	public array $affectedRowsQueue = array();

	/** @var int Transaction call counters */
	public int $begins = 0;
	public int $commits = 0;
	public int $rollbacks = 0;

	public function prefix(): string
	{
		return 'llx_';
	}

	public function escape(string $value): string
	{
		return addslashes($value);
	}

	/**
	 * @param string $sql SQL statement
	 * @return mixed Scripted result, true when the queue is empty
	 */
	public function query(string $sql)
	{
		$this->queries[] = $sql;

		return count($this->queryResults) > 0 ? array_shift($this->queryResults) : true;
	}

	/**
	 * @param mixed $resql Query result
	 * @return int Scripted affected row count
	 */
	public function affected_rows($resql): int
	{
		return count($this->affectedRowsQueue) > 0 ? array_shift($this->affectedRowsQueue) : $this->affectedRows;
	}

	/**
	 * @param mixed $resql Query result
	 * @return object|false Scripted row, false when the queue is empty
	 */
	public function fetch_object($resql)
	{
		return count($this->fetchQueue) > 0 ? array_shift($this->fetchQueue) : false;
	}

	/**
	 * @param mixed $resql Query result
	 */
	public function free($resql): void
	{
	}

	/**
	 * @param mixed $value Datetime or epoch
	 * @return int Epoch
	 */
	public function jdate($value): int
	{
		return is_numeric($value) ? (int) $value : (int) strtotime((string) $value);
	}

	public function idate(int $epoch): string
	{
		return date('Y-m-d H:i:s', $epoch);
	}

	public function lasterror(): string
	{
		return 'fake database error';
	}

	public function order($sortfield = '', $sortorder = ''): string
	{
		if ($sortfield === '') {
			return '';
		}
		return ' ORDER BY '.$sortfield.' '.(strtoupper((string) $sortorder) === 'DESC' ? 'DESC' : 'ASC');
	}

	public function plimit($limit = 0, $offset = 0): string
	{
		return $limit > 0 ? ' LIMIT '.((int) $limit).' OFFSET '.((int) $offset) : '';
	}

	public function begin(): void
	{
		$this->begins++;
	}

	public function commit(): void
	{
		$this->commits++;
	}

	public function rollback(): void
	{
		$this->rollbacks++;
	}

	public function last_insert_id(string $table): int
	{
		return 42;
	}
}
