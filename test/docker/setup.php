<?php
/* Copyright (C) 2026		Kevin Bataille		<kevin.bataille@cyanet.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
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

/**
 * CLI setup script for the Docker integration harness (ticket #12).
 *
 * Runs inside the Dolibarr web container once the auto install finished.
 * It activates the restplus module, sets the admin API key and creates
 * the fixtures the hurl suite needs. The last stdout lines are the
 * DOLAPIKEY and SOCID variables that run.sh passes to hurl. Progress
 * messages go to STDERR so run.sh can capture stdout cleanly.
 *
 * Usage:
 *   docker exec -u www-data <webcontainer> \
 *     php /var/www/html/custom/restplus/test/docker/setup.php
 */

declare(strict_types=1);

// CLI context. No session, login, CSRF or IP check is wanted here.
// The constants must be defined before master.inc.php is loaded.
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

/**
 * Print a progress message on STDERR.
 *
 * @param string $msg Message to print
 * @return void
 */
function setupLog(string $msg): void
{
	fwrite(STDERR, "[setup] ".$msg."\n");
}

/**
 * Stop the setup with an error message.
 *
 * @param string $msg Reason of the failure
 * @return void
 */
function setupFail(string $msg): void
{
	fwrite(STDERR, "[setup] ERROR: ".$msg."\n");
	exit(1);
}

$adminLogin = getenv('DOLI_ADMIN_LOGIN') ?: 'admin';
$apiKey = getenv('RESTPLUS_API_KEY') ?: 'restplus-ci-api-key';

// Load the admin user. Several Dolibarr APIs read the global $user, so
// the global is set even though this script runs without a session.
$user = new User($db);
if ($user->fetch(0, $adminLogin) <= 0) {
	setupFail("admin user '".$adminLogin."' not found");
}
$GLOBALS['user'] = $user;

// Activate the core modules the suite exercises. A fresh install only
// enables modUser, and User::hasRight returns 0 while the module is off,
// so every bridge endpoint would answer 403 without this step.
// Recurring invoices are part of modFacture, no separate module needed.
foreach (array('modSociete', 'modFacture', 'modCommande') as $coreModule) {
	setupLog('activating core module '.$coreModule);
	try {
		$coreresult = activateModule($coreModule);
	} catch (Throwable $e) {
		setupFail($coreModule.' activation threw: '.$e->getMessage());
	}
	if (!is_array($coreresult) || !empty($coreresult['errors'])) {
		setupFail($coreModule.' activation returned errors: '.print_r($coreresult, true));
	}
}

// Activate the module. activateModule loads the descriptor from the
// custom directory, runs init() which creates the module tables, and
// inserts the activation constant.
setupLog('activating module modRestplus');
try {
	$result = activateModule('modRestplus');
} catch (Throwable $e) {
	setupFail('activation threw: '.$e->getMessage());
}
if (!is_array($result) || !empty($result['errors'])) {
	setupFail('activation returned errors: '.print_r($result, true));
}

// Set the API key on the admin user. The value is fixed so the hurl
// files can be replayed locally with the same variable.
setupLog('setting API key for user '.$adminLogin);
$sql = "UPDATE ".MAIN_DB_PREFIX."user SET api_key = '".$db->escape($apiKey)."'";
$sql .= " WHERE login = '".$db->escape($adminLogin)."'";
if (!$db->query($sql)) {
	setupFail('failed to set the API key: '.$db->lasterror());
}

// Create the thirdparty fixture. The hurl files reference it through
// the socid variable. An existing fixture is reused so the setup can
// run twice on the same instance.
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

$fixtureName = 'Restplus CI Customer';
$socid = 0;
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE nom = '".$db->escape($fixtureName)."'";
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	$obj = $db->fetch_object($resql);
	$socid = (int) $obj->rowid;
	setupLog('reusing existing thirdparty '.$socid);
} else {
	$thirdparty = new Societe($db);
	$thirdparty->name = $fixtureName;
	$thirdparty->client = 1;
	$thirdparty->country_code = 'FR';
	$socid = $thirdparty->create($user);
	if ($socid <= 0) {
		setupFail('failed to create the thirdparty fixture: '.$thirdparty->error);
	}
	setupLog('created thirdparty '.$socid);
}

// Drop the download fixture file into the mycompany document area.
// Core grants read access on that area to any authenticated user, so
// the hurl suite can pin a 200 raw download without building a PDF.
$fixtureDir = $conf->mycompany->dir_output;
if (empty($fixtureDir)) {
	setupFail('conf->mycompany->dir_output is empty');
}
if (!is_dir($fixtureDir)) {
	dol_mkdir($fixtureDir);
}
$fixtureContent = "restplus ci download fixture\n";
if (file_put_contents($fixtureDir.'/ci-fixture.txt', $fixtureContent) === false) {
	setupFail('failed to write the download fixture file');
}
setupLog('wrote download fixture in '.$fixtureDir);

// Create the invoice fixture. Single read pins need an existing invoice,
// and a fresh instance has none. A draft header without lines is enough.
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

$invoiceId = 0;
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture WHERE note_public = '".$db->escape('Restplus CI fixture')."'";
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	$obj = $db->fetch_object($resql);
	$invoiceId = (int) $obj->rowid;
	setupLog('reusing existing invoice fixture '.$invoiceId);
} else {
	$invoice = new Facture($db);
	$invoice->socid = $socid;
	$invoice->type = 0;
	$invoice->date = dol_now();
	$invoice->note_public = 'Restplus CI fixture';
	$invoiceId = $invoice->create($user);
	if ($invoiceId <= 0) {
		setupFail('failed to create the invoice fixture: '.$invoice->error);
	}
	setupLog('created invoice fixture '.$invoiceId);
}

// Pin the external reference on the fixture invoice, so the hurl suite
// can filter the invoice list on ref_ext. Done as an UPDATE so a fixture
// reused from an earlier run gets the value too.
$sql = "UPDATE ".MAIN_DB_PREFIX."facture SET ref_ext = '".$db->escape('RESTPLUS-CI-EXT-001')."'";
$sql .= " WHERE rowid = ".((int) $invoiceId);
if (!$db->query($sql)) {
	setupFail('failed to set the invoice fixture ref_ext: '.$db->lasterror());
}

// Create the credit note fixture. The ref_ext list filter pins need a
// credit note carrying an external reference, linked to the invoice
// fixture so the combined source_invoice_id filter has a match.
$creditNoteId = 0;
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture WHERE note_public = '".$db->escape('Restplus CI credit note fixture')."'";
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	$obj = $db->fetch_object($resql);
	$creditNoteId = (int) $obj->rowid;
	setupLog('reusing existing credit note fixture '.$creditNoteId);
} else {
	$creditNote = new Facture($db);
	$creditNote->socid = $socid;
	$creditNote->type = Facture::TYPE_CREDIT_NOTE;
	$creditNote->date = dol_now();
	$creditNote->note_public = 'Restplus CI credit note fixture';
	$creditNote->fk_facture_source = $invoiceId;
	$creditNoteId = $creditNote->create($user);
	if ($creditNoteId <= 0) {
		setupFail('failed to create the credit note fixture: '.$creditNote->error);
	}
	setupLog('created credit note fixture '.$creditNoteId);
}
$sql = "UPDATE ".MAIN_DB_PREFIX."facture SET ref_ext = '".$db->escape('RESTPLUS-CI-CN-001')."'";
$sql .= " WHERE rowid = ".((int) $creditNoteId);
if (!$db->query($sql)) {
	setupFail('failed to set the credit note fixture ref_ext: '.$db->lasterror());
}

// Create the restricted user. It carries an API key but no module right,
// so the suite can pin the 403 answers. The password is irrelevant
// because API authentication only reads the API key.
$restrictedLogin = 'restplus-ci-restricted';
$restrictedKey = 'restplus-ci-restricted-key';
$restrictedId = 0;
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE login = '".$db->escape($restrictedLogin)."'";
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	$obj = $db->fetch_object($resql);
	$restrictedId = (int) $obj->rowid;
	setupLog('reusing existing restricted user '.$restrictedId);
} else {
	$restricted = new User($db);
	$restricted->login = $restrictedLogin;
	$restricted->lastname = 'CI';
	$restricted->firstname = 'Restricted';
	$restricted->pass_crypted = md5('restplus-ci-restricted');
	$restricted->statut = 1;
	$restricted->admin = 0;
	$restrictedId = $restricted->create($user);
	if ($restrictedId <= 0) {
		setupFail('failed to create the restricted user: '.$restricted->error);
	}
	setupLog('created restricted user '.$restrictedId);
}
$sql = "UPDATE ".MAIN_DB_PREFIX."user SET api_key = '".$db->escape($restrictedKey)."'";
$sql .= " WHERE rowid = ".((int) $restrictedId);
if (!$db->query($sql)) {
	setupFail('failed to set the restricted API key: '.$db->lasterror());
}

// Variables for run.sh. Keep this as the last stdout output.
echo 'DOLAPIKEY='.$apiKey."\n";
echo 'DOLAPIKEY_RESTRICTED='.$restrictedKey."\n";
echo 'SOCID='.$socid."\n";
echo 'INVOICEID='.$invoiceId."\n";
echo 'CREDITNOTEID='.$creditNoteId."\n";
