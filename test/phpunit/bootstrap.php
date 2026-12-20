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

// The unit suite runs without a Dolibarr install and without a database.
// Only the pure logic classes load here, so a bootstrap that pulls main.inc.php would defeat the purpose.
require_once __DIR__.'/stubs/RestException.php';
require_once __DIR__.'/stubs/FakeDoliDB.php';

// The unit suite runs without Dolibarr, so the time wrapper is stubbed.
if (!function_exists('dol_now')) {
	function dol_now(): int
	{
		return time();
	}
}
require_once __DIR__.'/../../class/datenormalizer.class.php';
require_once __DIR__.'/../../class/settings.class.php';
require_once __DIR__.'/../../class/pepper.class.php';
require_once __DIR__.'/../../class/serializer.class.php';
require_once __DIR__.'/../../class/invoiceinput.class.php';
require_once __DIR__.'/../../class/recurringinvoiceinput.class.php';
require_once __DIR__.'/../../class/orderinput.class.php';
require_once __DIR__.'/../../class/documentdownload.class.php';
require_once __DIR__.'/../../class/idempotency.class.php';
require_once __DIR__.'/../../class/ratelimit.class.php';
require_once __DIR__.'/../../class/listquery.class.php';
require_once __DIR__.'/../../class/webhookenqueue.class.php';
require_once __DIR__.'/../../class/compat.class.php';
