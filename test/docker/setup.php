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
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once dirname(__DIR__, 2).'/class/targetadmin.class.php';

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
// CLI context loads no rights, and Facture::validate checks them.
$user->getrights();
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

// This process activated the modules mid-run, so Conf::setValues ran
// before they were enabled and their output directories stay
// uninitialized. Core reads them on invoice validate and payment
// create. Reloading the configuration initializes them from the
// constants the activations just inserted.
$conf->setValues($db);

// Core regenerates the invoice PDF on every payment create. The
// fixtures need no PDF, so the auto update is disabled for this process.
$conf->global->MAIN_DISABLE_PDF_AUTOUPDATE = '1';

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

// Payment fixtures for the allocation tests (issue #49). Payments need
// validated invoices with a remainder to pay. The split case needs one
// payment shared across two invoices, which the create input cannot express.

/**
 * Create or reuse a validated invoice carrying one VAT free line.
 *
 * @param DoliDB $db Database handler
 * @param User $user Admin user
 * @param int $socid Thirdparty id
 * @param string $marker note_public marker used for reuse
 * @param float $amount Line amount in major units
 * @return int Invoice rowid
 */
function setupPayableInvoice($db, $user, int $socid, string $marker, float $amount): int
{
	// The status guard skips draft husks a previous interrupted run left
	// behind with the same marker.
	$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture WHERE note_public = '".$db->escape($marker)."' AND statut = 1";
	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		$obj = $db->fetch_object($resql);
		setupLog('reusing payable invoice '.$obj->rowid);
		return (int) $obj->rowid;
	}
	$invoice = new Facture($db);
	$invoice->socid = $socid;
	$invoice->type = 0;
	$invoice->date = dol_now();
	$invoice->note_public = $marker;
	$invoiceId = $invoice->create($user);
	if ($invoiceId <= 0) {
		setupFail('failed to create payable invoice '.$marker.': '.$invoice->error);
	}
	if ($invoice->addline('CI payable line', $amount, 1, 0) < 0) {
		setupFail('failed to add the payable invoice line: '.$invoice->error);
	}
	if ($invoice->validate($user) < 0) {
		setupFail('failed to validate payable invoice '.$marker.': '.$invoice->error);
	}
	setupLog('created validated payable invoice '.$invoiceId);
	return $invoiceId;
}

$payableAId = setupPayableInvoice($db, $user, $socid, 'Restplus CI payable A', 100.0);
$payableBId = setupPayableInvoice($db, $user, $socid, 'Restplus CI payable B', 60.0);

// Payment mode for the create calls. A fresh install seeds c_paiement.
$paymentModeId = 0;
$paymentModeCode = '';
$sql = 'SELECT id, code FROM '.MAIN_DB_PREFIX.'c_paiement WHERE active = 1 ORDER BY id ASC';
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	$obj = $db->fetch_object($resql);
	$paymentModeId = (int) $obj->id;
	$paymentModeCode = (string) $obj->code;
}
if ($paymentModeId <= 0) {
	setupFail('no active payment mode found in c_paiement');
}

// Webhook target subscribed to payment.created, so the trigger enqueues the
// event rows the verify script reads after the hurl suite. The URL never
// answers and the delivery failure is irrelevant here.
$targetAdmin = new RestplusTargetAdmin($db);
$targetId = 0;
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."restplus_target WHERE label = '".$db->escape('Restplus CI target')."'";
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	$obj = $db->fetch_object($resql);
	$targetId = (int) $obj->rowid;
	setupLog('reusing webhook target '.$targetId);
} else {
	$targetId = $targetAdmin->createTarget((int) $conf->entity, 'Restplus CI target', 'http://127.0.0.1:9/hook', str_repeat('a', 64), true);
	if ($targetId <= 0) {
		setupFail('failed to create the webhook target fixture');
	}
	setupLog('created webhook target '.$targetId);
}
$targetAdmin->saveSubscriptions($targetId, array('payment.created'));

// Split payment fixture: 40.00 on invoice A, 20.00 on invoice B. Core fires
// the payment trigger inside create, after the allocation rows are inserted.
$splitPaymentId = 0;
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."paiement WHERE note = '".$db->escape('Restplus CI split payment')."'";
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	$obj = $db->fetch_object($resql);
	$splitPaymentId = (int) $obj->rowid;
	setupLog('reusing split payment '.$splitPaymentId);
} else {
	$payment = new Paiement($db);
	$payment->datepaye = dol_now();
	$payment->amounts = array($payableAId => 40.0, $payableBId => 20.0);
	$payment->paiementid = $paymentModeId;
	$payment->paiementcode = $paymentModeCode;
	$payment->num_payment = 'CI-SPLIT';
	$payment->note_private = 'Restplus CI split payment';
	$splitPaymentId = $payment->create($user, 0);
	if ($splitPaymentId <= 0) {
		setupFail('failed to create the split payment fixture: '.$payment->error);
	}
	setupLog('created split payment '.$splitPaymentId);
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
echo 'PAYABLEAID='.$payableAId."\n";
echo 'PAYABLEBID='.$payableBId."\n";
echo 'SPLITPAYMENTID='.$splitPaymentId."\n";
echo 'PAYMENTMODEID='.$paymentModeId."\n";
