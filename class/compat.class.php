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
 * Schema knowledge that depends on the Dolibarr version, isolated in one place.
 *
 * The module supports Dolibarr 20.0 to current stable. Some llx_facture_rec
 * columns were introduced after 20.0, and writing them on an older schema is
 * a SQL error. This class is the single place that knows which column
 * appeared in which version, so the API class stays free of version checks.
 */
final class RestplusCompat
{
	/**
	 * @var array<string,array{int,int}> Map of llx_facture_rec column to the first (major, minor) version carrying it
	 */
	private const FACTURE_REC_COLUMN_SINCE = [
		// Added by the migration from 20.0 to 21.0.
		'fk_societe_rib' => [21, 0],
		// Added by the migration from 21.0 to 22.0.
		'rule_for_lines_dates' => [22, 0],
	];

	/**
	 * Tell whether llx_facture_rec carries the given column on the running Dolibarr.
	 *
	 * Only the major and minor numbers decide. The mapped columns arrived with
	 * minor version migrations, so any build of that minor version carries
	 * them, beta included. A column absent from the map exists on every
	 * supported version. The version is parsed first and any version below
	 * the oldest supported one, or unreadable, refuses every column, because
	 * writing blindly could target a schema the module does not know.
	 *
	 * @param string      $column  Column name
	 * @param string|null $version Dolibarr version string, defaults to DOL_VERSION. Injected in tests.
	 * @return bool True when the column can be written
	 */
	public static function factureRecSupportsColumn(string $column, ?string $version = null): bool
	{
		$version = $version ?? (defined('DOL_VERSION') ? (string) DOL_VERSION : '');
		$parts = preg_split('/[.\-]/', $version);
		$major = (int) ($parts[0] ?? 0);
		$minor = (int) ($parts[1] ?? 0);

		// The module supports 20.0 and up, so an older or unreadable version refuses every column.
		if ($major < 20) {
			return false;
		}
		if (!isset(self::FACTURE_REC_COLUMN_SINCE[$column])) {
			return true;
		}
		[$sinceMajor, $sinceMinor] = self::FACTURE_REC_COLUMN_SINCE[$column];

		return $major > $sinceMajor || ($major === $sinceMajor && $minor >= $sinceMinor);
	}

	/**
	 * Tell whether getURLContent accepts the per-call timeout arguments.
	 *
	 * The $timeoutconnect and $timeoutresponse parameters were added in
	 * Dolibarr 22.0. Older versions ignore extra arguments silently, so
	 * the caller must drop them instead of pretending the timeout applies.
	 *
	 * @param string|null $version Dolibarr version string, defaults to DOL_VERSION. Injected in tests.
	 * @return bool True when the timeout arguments can be passed
	 */
	public static function getUrlContentSupportsTimeouts(?string $version = null): bool
	{
		$version = $version ?? (defined('DOL_VERSION') ? (string) DOL_VERSION : '');
		$parts = preg_split('/[.\-]/', $version);
		$major = (int) ($parts[0] ?? 0);

		// An unreadable or too old version refuses, same stance as the column map.
		return $major >= 22;
	}
}
