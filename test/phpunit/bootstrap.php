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

// Multicompany is off in the unit suite, so getEntity answers the current entity.
if (!function_exists('getEntity')) {
	function getEntity(string $element, ?int $current = null): string
	{
		return '1';
	}
}

// The suite simulates the latest supported stable for the version gates.
if (!defined('DOL_VERSION')) {
	define('DOL_VERSION', '24.0.0');
}

if (!function_exists('dol_trunc')) {
	function dol_trunc(string $value, int $length = 0): string
	{
		return $length > 0 && strlen($value) > $length ? substr($value, 0, $length) : $value;
	}
}

if (!function_exists('dol_syslog')) {
	function dol_syslog(string $message, int $level = LOG_INFO): void
	{
	}
}

// The suite runs without Dolibarr, so the filename sanitizer is stubbed.
// The stub mirrors the core contract the tests pin: the filesystem
// forbidden chars collapse into the replacement char, dot dot sequences
// are removed and parentheses survive, like core leaves them.
if (!function_exists('dol_sanitizeFileName')) {
	function dol_sanitizeFileName(string $str, string $newstr = '_', bool $unaccent = true): string
	{
		$tmp = str_replace(array('<', '>', '/', '\\', '?', '*', '|', '"', ':', '°', '$', ';', '`'), $newstr, $str);
		$tmp = (string) preg_replace('/\-\-+/', '_', $tmp);
		return str_replace('..', '', $tmp);
	}
}

// Scriptable getURLContent stand-in. Tests read the captured calls in
// $GLOBALS['restplus_geturl_calls'] and script responses in
// $GLOBALS['restplus_geturl_responses'], a 200 answers when the queue is empty.
$GLOBALS['restplus_geturl_calls'] = array();
$GLOBALS['restplus_geturl_responses'] = array();
if (!function_exists('getURLContent')) {
	function getURLContent(...$args): array
	{
		$GLOBALS['restplus_geturl_calls'][] = $args;
		if (count($GLOBALS['restplus_geturl_responses']) > 0) {
			return array_shift($GLOBALS['restplus_geturl_responses']);
		}
		return array('http_code' => 200, 'content' => '', 'curl_error_no' => 0, 'curl_error_msg' => '');
	}
}
require_once __DIR__.'/../../class/datenormalizer.class.php';
require_once __DIR__.'/../../class/settings.class.php';
require_once __DIR__.'/../../class/pepper.class.php';
require_once __DIR__.'/../../class/serializer.class.php';
require_once __DIR__.'/../../class/invoiceinput.class.php';
require_once __DIR__.'/../../class/recurringinvoiceinput.class.php';
require_once __DIR__.'/../../class/orderinput.class.php';
require_once __DIR__.'/../../class/resourceinput.class.php';
require_once __DIR__.'/../../class/receiptstore.class.php';
require_once __DIR__.'/../../class/documentdownload.class.php';
require_once __DIR__.'/../../class/creditnote.class.php';
require_once __DIR__.'/../../class/invoicedelete.class.php';
require_once __DIR__.'/../../class/journalentry.class.php';
require_once __DIR__.'/../../class/paymentallocations.class.php';
require_once __DIR__.'/../../class/idempotency.class.php';
require_once __DIR__.'/../../class/ratelimit.class.php';
require_once __DIR__.'/../../class/listquery.class.php';
require_once __DIR__.'/../../class/webhookenqueue.class.php';
require_once __DIR__.'/../../class/accounting.class.php';
require_once __DIR__.'/../../class/targetadmin.class.php';
require_once __DIR__.'/../../class/compat.class.php';
