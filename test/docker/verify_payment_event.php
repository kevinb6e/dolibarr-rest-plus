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

/**
 * Verify that the queued payment.created webhook payload carries the
 * invoice allocations (issue #49).
 *
 * Runs inside the Dolibarr web container after the hurl suite. The suite
 * subscribes a target to payment.created in setup.php, so every payment
 * creation enqueues an event row. This script reads the newest events and
 * checks that data.object.allocations contains the expected invoice share
 * with strict integer types.
 *
 * Usage:
 *   docker exec -u www-data <webcontainer> \
 *     php /var/www/html/custom/restplus/test/docker/verify_payment_event.php <invoice_id> <amount_minor_units>
 */

declare(strict_types=1);

// CLI context. No session, login, CSRF or IP check is wanted here.
if (!defined('NOSESSION')) {
	define('NOSESSION', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOIPCHECK')) {
	define('NOIPCHECK', '1');
}
if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}

// The module directory is <htdocs>/custom/restplus, so the htdocs root
// is four levels above this script.
require_once dirname(__DIR__, 4).'/master.inc.php';

/**
 * Stop the verification with an error message.
 *
 * @param string $msg Reason of the failure
 * @return void
 */
function verifyFail(string $msg): void
{
	fwrite(STDERR, "[verify] ERROR: ".$msg."\n");
	exit(1);
}

if ($argc < 3) {
	verifyFail('usage: verify_payment_event.php <invoice_id> <amount_minor_units>');
}
$expectedInvoiceId = (int) $argv[1];
$expectedAmount = (int) $argv[2];

// The event table has no auto-increment rowid, so the newest second is
// read as a set. Any row of it may carry the expected allocation.
$sql = "SELECT payload FROM ".MAIN_DB_PREFIX."restplus_event";
$sql .= " WHERE type = 'payment.created'";
$sql .= " AND date_creation = (SELECT MAX(date_creation) FROM ".MAIN_DB_PREFIX."restplus_event WHERE type = 'payment.created')";
$resql = $db->query($sql);
if (!$resql) {
	verifyFail('failed to read the event queue: '.$db->lasterror());
}

$rows = array();
while ($obj = $db->fetch_object($resql)) {
	$rows[] = (string) $obj->payload;
}
if (empty($rows)) {
	verifyFail('no payment.created event was enqueued');
}

// Strict comparison: a float or string amount would fail the identical check.
$found = false;
foreach ($rows as $raw) {
	$payload = json_decode($raw, true);
	if (!is_array($payload)) {
		continue;
	}
	$object = isset($payload['data']['object']) && is_array($payload['data']['object']) ? $payload['data']['object'] : array();
	$allocations = isset($object['allocations']) && is_array($object['allocations']) ? $object['allocations'] : array();
	foreach ($allocations as $allocation) {
		if (is_array($allocation)
			&& array_key_exists('invoice_id', $allocation) && $allocation['invoice_id'] === $expectedInvoiceId
			&& array_key_exists('amount', $allocation) && $allocation['amount'] === $expectedAmount
		) {
			$found = true;
			break 2;
		}
	}
}
if (!$found) {
	verifyFail('no allocation {invoice_id: '.$expectedInvoiceId.', amount: '.$expectedAmount.'} in the newest payment.created events');
}

echo "[verify] OK: payment.created payload carries allocation invoice_id=".$expectedInvoiceId.' amount='.$expectedAmount."\n";
