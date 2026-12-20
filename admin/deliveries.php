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
 * \file    dolibridge/admin/deliveries.php
 * \ingroup dolibridge
 * \brief   Webhook delivery log with filters and manual replay of failed deliveries.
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

$langs->loadLangs(array("admin", "dolibridge@dolibridge"));

// Access control: admin only
if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$id = GETPOSTINT('id');

$targetAdmin = new DolibridgeTargetAdmin($db);

// Filters are request input, unknown values drop back to "no filter".
$filterTarget = GETPOSTINT('filter_target') > 0 ? GETPOSTINT('filter_target') : null;
$filterStatus = $targetAdmin->sanitizeStatusFilter(GETPOST('filter_status', 'alphanohtml'));
$filterEventType = $targetAdmin->sanitizeEventTypeFilter(GETPOST('filter_event_type', 'alphanohtml'));

/*
 * Actions
 */

if ($action === 'replay' && $id > 0) {
	$replayed = $targetAdmin->replayDelivery($id, $conf->entity);
	if ($replayed) {
		setEventMessages($langs->trans('DolibridgeDeliveryReplayed'), null, 'mesgs');
	} else {
		// The status guard in the query refuses replays of sent or pending rows.
		setEventMessages($langs->trans('DolibridgeDeliveryNotReplayable'), null, 'errors');
	}
	$redirect = $_SERVER['PHP_SELF'];
	$query = array();
	if ($filterTarget !== null) {
		$query['filter_target'] = $filterTarget;
	}
	if ($filterStatus !== null) {
		$query['filter_status'] = $filterStatus;
	}
	if ($filterEventType !== null) {
		$query['filter_event_type'] = $filterEventType;
	}
	if (!empty($query)) {
		$redirect .= '?'.http_build_query($query);
	}
	header('Location: '.$redirect);
	exit;
}

/*
 * View
 */

$form = new Form($db);

$help_url = '';
$page_name = 'DolibridgeDeliveries';

llxHeader('', $langs->trans($page_name), $help_url);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

print '<a href="setup.php">'.$langs->trans('DolibridgeSetup').'</a> &nbsp; | &nbsp; ';
print '<a href="targets.php">'.$langs->trans('DolibridgeTargets').'</a><br><br>';

// Filter form, GET so filtered views stay bookmarkable.
print '<form action="'.$_SERVER['PHP_SELF'].'" method="GET">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('DolibridgeFilterTarget').'</td>';
print '<td>'.$langs->trans('DolibridgeFilterStatus').'</td>';
print '<td>'.$langs->trans('DolibridgeFilterEventType').'</td>';
print '<td></td>';
print '</tr>';
print '<tr class="oddeven">';

print '<td>';
print '<select name="filter_target" class="flat minwidth200">';
print '<option value="0">-- '.$langs->trans('All').' --</option>';
foreach ($targetAdmin->listTargets($conf->entity) as $target) {
	print '<option value="'.((int) $target->rowid).'"'.($filterTarget === (int) $target->rowid ? ' selected' : '').'>';
	print dol_escape_htmltag($target->label).'</option>';
}
print '</select>';
print '</td>';

print '<td>';
print '<select name="filter_status" class="flat minwidth150">';
print '<option value="">-- '.$langs->trans('All').' --</option>';
foreach (array('pending', 'sent', 'failed') as $status) {
	print '<option value="'.$status.'"'.($filterStatus === $status ? ' selected' : '').'>';
	print $langs->trans('DolibridgeStatus'.ucfirst($status)).'</option>';
}
print '</select>';
print '</td>';

print '<td>';
print '<select name="filter_event_type" class="flat minwidth200">';
print '<option value="">-- '.$langs->trans('All').' --</option>';
foreach ($targetAdmin->eventTypes() as $eventType) {
	print '<option value="'.dol_escape_htmltag($eventType).'"'.($filterEventType === $eventType ? ' selected' : '').'>';
	print dol_escape_htmltag($eventType).'</option>';
}
print '</select>';
print '</td>';

print '<td class="center">';
print '<input type="submit" class="button" value="'.$langs->trans('Search').'">';
print ' <a href="'.$_SERVER['PHP_SELF'].'">'.$langs->trans('Reset').'</a>';
print '</td>';

print '</tr>';
print '</table>';
print '</form>';

$deliveries = $targetAdmin->listDeliveries($conf->entity, $filterTarget, $filterStatus, $filterEventType, 100);

print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans('Date').'</th>';
print '<th>'.$langs->trans('DolibridgeDeliveryEvent').'</th>';
print '<th>'.$langs->trans('DolibridgeFilterEventType').'</th>';
print '<th>'.$langs->trans('DolibridgeTarget').'</th>';
print '<th class="center">'.$langs->trans('DolibridgeDeliveryStatus').'</th>';
print '<th class="center">'.$langs->trans('DolibridgeDeliveryAttempts').'</th>';
print '<th class="center">'.$langs->trans('DolibridgeDeliveryLastHttpCode').'</th>';
print '<th>'.$langs->trans('DolibridgeDeliveryLastError').'</th>';
print '<th class="center">'.$langs->trans('Action').'</th>';
print '</tr>'."\n";

if (empty($deliveries)) {
	print '<tr class="oddeven"><td colspan="9" class="opacitymedium">'.$langs->trans('DolibridgeNoDelivery').'</td></tr>'."\n";
}

foreach ($deliveries as $delivery) {
	print '<tr class="oddeven">';
	print '<td>'.dol_print_date($db->jdate($delivery->date_creation), 'dayhour').'</td>';
	print '<td><span class="opacitymedium">'.dol_escape_htmltag($delivery->fk_event).'</span></td>';
	print '<td>'.dol_escape_htmltag($delivery->event_type).'</td>';
	// The target may be deleted, the log keeps the last known label or the id.
	print '<td>'.($delivery->target_label !== null ? dol_escape_htmltag($delivery->target_label) : '#'.((int) $delivery->fk_target)).'</td>';
	print '<td class="center">'.$langs->trans('DolibridgeStatus'.ucfirst($delivery->status)).'</td>';
	print '<td class="center">'.((int) $delivery->attempts).'</td>';
	print '<td class="center">'.($delivery->last_http_code !== null ? ((int) $delivery->last_http_code) : '').'</td>';
	print '<td class="opacitymedium">'.dol_escape_htmltag((string) $delivery->last_error).'</td>';
	print '<td class="center">';
	if ($targetAdmin->isReplayableStatus($delivery->status)) {
		// Replay is a POST so a crawler or prefetch never re-queues a delivery.
		print '<form action="'.$_SERVER['PHP_SELF'].'" method="POST" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="replay">';
		print '<input type="hidden" name="id" value="'.((int) $delivery->rowid).'">';
		if ($filterTarget !== null) {
			print '<input type="hidden" name="filter_target" value="'.((int) $filterTarget).'">';
		}
		if ($filterStatus !== null) {
			print '<input type="hidden" name="filter_status" value="'.dol_escape_htmltag($filterStatus).'">';
		}
		if ($filterEventType !== null) {
			print '<input type="hidden" name="filter_event_type" value="'.dol_escape_htmltag($filterEventType).'">';
		}
		print '<input type="submit" class="button small" value="'.$langs->trans('DolibridgeDeliveryReplay').'">';
		print '</form>';
	}
	print '</td>';
	print '</tr>'."\n";
}
print '</table>';

llxFooter();
$db->close();
