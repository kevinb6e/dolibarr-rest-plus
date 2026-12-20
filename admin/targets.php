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
 * \file    dolibridge/admin/targets.php
 * \ingroup dolibridge
 * \brief   Webhook target management: list, create, edit, delete, secret rotation.
 */

declare(strict_types=1);

// Load Dolibarr environment
$res = 0;
if (!$res && file_exists("../main.inc.php")) {
	$res = include_once "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = include_once "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = include_once "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/../class/targetadmin.class.php';
require_once __DIR__.'/../class/deliveryworker.class.php';

$langs->loadLangs(array("admin", "dolibridge@dolibridge"));

// Access control: admin only, targets hold delivery secrets
if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$id = GETPOSTINT('id');

$targetAdmin = new DolibridgeTargetAdmin($db);
$form = new Form($db);

/*
 * Actions
 */

if ($action === 'add' || $action === 'update') {
	$label = trim(GETPOST('label', 'alphanohtml'));
	$url = trim(GETPOST('url', 'alphanohtml'));
	$active = GETPOST('active', 'alphanohtml') ? true : false;

	$error = $targetAdmin->validateLabel($label);
	if ($error === null && !$targetAdmin->isValidTargetUrl($url)) {
		$error = 'DolibridgeErrorBadUrl';
	}

	if ($error !== null) {
		setEventMessages($langs->trans($error), null, 'errors');
		// Redisplay the form with the posted values instead of losing them.
		$action = ($action === 'add') ? 'create' : 'edit';
	} elseif ($action === 'add') {
		$secret = GETPOST('secret', 'alphanohtml');
		if ($secret === '') {
			$secret = $targetAdmin->generateSecret();
		}
		$targetAdmin->createTarget($conf->entity, $label, $url, $secret, $active);
		setEventMessages($langs->trans('DolibridgeTargetCreated'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	} else {
		$targetAdmin->updateTarget($id, $conf->entity, $label, $url, $active);
		setEventMessages($langs->trans('DolibridgeTargetUpdated'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
}

if ($action === 'regenerate' && $id > 0) {
	$newSecret = $targetAdmin->regenerateSecret($id, $conf->entity);
	// The secret is stored masked in lists, so this message is the only
	// moment the admin can copy the new value.
	setEventMessages($langs->trans('DolibridgeSecretRegenerated', $newSecret), null, 'warnings');
	header('Location: '.$_SERVER['PHP_SELF'].'?action=edit&id='.$id);
	exit;
}

if ($action === 'delete' && GETPOST('confirm', 'alpha') === 'yes' && $id > 0) {
	$targetAdmin->deleteTarget($id, $conf->entity);
	setEventMessages($langs->trans('DolibridgeTargetDeleted'), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($action === 'ping' && $id > 0) {
	$target = $targetAdmin->fetchTarget($id, $conf->entity);
	if ($target === null) {
		setEventMessages($langs->trans('DolibridgePingTargetNotFound'), null, 'errors');
	} else {
		try {
			$enqueue = new DolibridgeWebhookEnqueue($db);
			$ping = $enqueue->enqueuePing($id, $conf->entity);
			// The worker sends the ping like any other delivery, so the
			// signature and the attempt log stay identical to real events.
			$worker = new DolibridgeDeliveryWorker($db);
			$result = $worker->sendNow($ping['delivery_rowid']);
			if ($result['status'] === DolibridgeDeliveryWorker::STATUS_SENT) {
				setEventMessages($langs->trans('DolibridgePingSent', $result['http_code']), null, 'mesgs');
			} else {
				setEventMessages($langs->trans('DolibridgePingFailed', (string) $result['error']), null, 'errors');
			}
		} catch (RuntimeException $e) {
			setEventMessages($e->getMessage(), null, 'errors');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

/*
 * View
 */

$editTarget = null;
if ($action === 'edit' && $id > 0) {
	$editTarget = $targetAdmin->fetchTarget($id, $conf->entity);
	if ($editTarget === null) {
		setEventMessages($langs->trans('ErrorRecordNotFound'), null, 'errors');
		$action = '';
	}
}

// Posted values survive a validation error so the admin fixes instead of retypes.
$posted = GETPOSTISSET('label');
$formLabel = $posted ? GETPOST('label', 'alphanohtml') : ($editTarget ? $editTarget->label : '');
$formUrl = $posted ? GETPOST('url', 'alphanohtml') : ($editTarget ? $editTarget->url : '');
$formActive = $posted ? (GETPOST('active', 'alphanohtml') ? true : false) : ($editTarget ? (bool) $editTarget->active : true);

$help_url = '';
$page_name = 'DolibridgeTargets';

llxHeader('', $langs->trans($page_name), $help_url);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

print '<a href="setup.php">'.$langs->trans('DolibridgeSetup').'</a> &nbsp; | &nbsp; ';
print '<a href="deliveries.php">'.$langs->trans('DolibridgeDeliveries').'</a><br><br>';

// Confirmation dialog for deletion, rendered before the list so the link targets it.
if ($action === 'confirm_delete' && $id > 0) {
	print $form->formconfirm(
		$_SERVER['PHP_SELF'].'?id='.$id,
		$langs->trans('DolibridgeTargetDelete'),
		$langs->trans('DolibridgeTargetDeleteConfirm'),
		'delete',
		'',
		'yes',
		1
	);
}

$targets = $targetAdmin->listTargets($conf->entity);

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans('DolibridgeTargetLabel').'</th>';
print '<th>'.$langs->trans('DolibridgeTargetUrl').'</th>';
print '<th class="center">'.$langs->trans('DolibridgeTargetActive').'</th>';
print '<th class="center">'.$langs->trans('DolibridgeTargetEvents').'</th>';
print '<th>'.$langs->trans('DolibridgeTargetSecret').'</th>';
print '<th class="center">'.$langs->trans('Action').'</th>';
print '</tr>'."\n";

if (empty($targets)) {
	print '<tr class="oddeven"><td colspan="6" class="opacitymedium">'.$langs->trans('DolibridgeNoTarget').'</td></tr>'."\n";
}

foreach ($targets as $target) {
	print '<tr class="oddeven">';
	print '<td>'.dol_escape_htmltag($target->label).'</td>';
	print '<td>'.dol_escape_htmltag($target->url).'</td>';
	print '<td class="center">'.yn($target->active).'</td>';
	print '<td class="center">';
	print '<a href="target_events.php?id='.((int) $target->rowid).'">'.((int) $target->nb_events).'</a>';
	print '</td>';
	// The secret never leaves the server in clear within a list page.
	print '<td><span class="opacitymedium">'.dol_escape_htmltag($targetAdmin->maskSecret($target->secret)).'</span></td>';
	print '<td class="center nowraponall">';
	print '<a href="'.$_SERVER['PHP_SELF'].'?action=edit&id='.((int) $target->rowid).'">'.img_edit().'</a>';
	print ' &nbsp; ';
	print '<a href="'.$_SERVER['PHP_SELF'].'?action=confirm_delete&id='.((int) $target->rowid).'&token='.newToken().'">'.img_delete().'</a>';
	// The ping is a POST so a crawler or prefetch never sends a webhook.
	print '<form action="'.$_SERVER['PHP_SELF'].'" method="POST" class="inline-block">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="ping">';
	print '<input type="hidden" name="id" value="'.((int) $target->rowid).'">';
	print '<input type="submit" class="button small" value="'.$langs->trans('DolibridgeSendTestPing').'">';
	print '</form>';
	print '</td>';
	print '</tr>'."\n";
}
print '</table>';

/*
 * Create or edit form
 */

$isEdit = ($action === 'edit' && $editTarget !== null);

print '<br>';
print load_fiche_titre($langs->trans($isEdit ? 'DolibridgeTargetEdit' : 'DolibridgeTargetNew'), '', '');

print '<form action="'.$_SERVER['PHP_SELF'].'" method="POST">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="'.($isEdit ? 'update' : 'add').'">';
if ($isEdit) {
	print '<input type="hidden" name="id" value="'.((int) $editTarget->rowid).'">';
}

print '<table class="noborder centpercent">';

print '<tr class="liste_titre"><td>'.$langs->trans('DolibridgeTargetLabel').'</td><td>';
print '<input type="text" name="label" class="minwidth400" maxlength="255" value="'.dol_escape_htmltag($formLabel).'">';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('DolibridgeTargetUrl').'</td><td>';
print '<input type="text" name="url" class="minwidth400" value="'.dol_escape_htmltag($formUrl).'">';
print '</td></tr>';

if (!$isEdit) {
	print '<tr class="oddeven"><td>'.$langs->trans('DolibridgeTargetSecret').'</td><td>';
	print '<input type="text" name="secret" class="minwidth400" value="">';
	print ' <span class="opacitymedium">'.$langs->trans('DolibridgeSecretAutoHint').'</span>';
	print '</td></tr>';
}

print '<tr class="oddeven"><td>'.$langs->trans('DolibridgeTargetActive').'</td><td>';
print '<input type="checkbox" name="active" value="1"'.($formActive ? ' checked' : '').'>';
print '</td></tr>';

print '</table>';

print '<div class="center">';
print '<input type="submit" class="button button-save" value="'.$langs->trans('Save').'">';
print '</div>';
print '</form>';

if ($isEdit) {
	// Rotation is a separate action so an accidental save never touches the secret.
	print '<br>';
	print '<form action="'.$_SERVER['PHP_SELF'].'" method="POST" class="inline-block">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="regenerate">';
	print '<input type="hidden" name="id" value="'.((int) $editTarget->rowid).'">';
	print '<input type="submit" class="button" value="'.$langs->trans('DolibridgeSecretRegenerate').'">';
	print '</form>';
	print ' <span class="opacitymedium">'.$langs->trans('DolibridgeSecretEditHint').'</span>';
	print '<br><br>';
	print '<a href="target_events.php?id='.((int) $editTarget->rowid).'">'.$langs->trans('DolibridgeEventSubscriptions').'</a>';
}

llxFooter();
$db->close();
