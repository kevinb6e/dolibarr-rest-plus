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
 * \file    restplus/admin/deliveries.php
 * \ingroup restplus
 * \brief   Webhook delivery log with filters and manual replay of failed deliveries.
 */

declare(strict_types=1);

// POST actions must carry a valid token, checked by main.inc.php.
define('CSRFCHECK_WITH_TOKEN', 1);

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
if (!$res && file_exists("../../../../main.inc.php")) {
	$res = include_once "../../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/../class/targetadmin.class.php';

$langs->loadLangs(array("admin", "restplus@restplus"));

// Access control: admin only
if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$id = GETPOSTINT('id');

// Escaped once for every printed URL. Header redirects keep the raw value.
$phpSelf = dol_escape_htmltag($_SERVER['PHP_SELF']);

$targetAdmin = new RestplusTargetAdmin($db);

// Filters are request input, unknown values drop back to "no filter".
$filterTargetId = GETPOSTINT('filter_target');
$filterTarget = $filterTargetId > 0 ? $filterTargetId : null;
$filterStatus = $targetAdmin->sanitizeStatusFilter(GETPOST('filter_status', 'alphanohtml'));
$filterEventType = $targetAdmin->sanitizeEventTypeFilter(GETPOST('filter_event_type', 'alphanohtml'));
$page = max(1, GETPOSTINT('page'));
$limit = 100;

/*
 * Actions
 */

if ($action === 'replay' && $id > 0) {
	try {
		$replayed = $targetAdmin->replayDelivery($id, $conf->entity);
		if ($replayed) {
			setEventMessages($langs->trans('RestplusDeliveryReplayed'), null, 'mesgs');
		} else {
			// The status guard in the query refuses replays of sent or pending rows.
			setEventMessages($langs->trans('RestplusDeliveryNotReplayable'), null, 'errors');
		}
	} catch (RuntimeException $e) {
		setEventMessages(dol_escape_htmltag($e->getMessage()), null, 'errors');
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
	if ($page > 1) {
		$query['page'] = $page;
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
$page_name = 'RestplusDeliveries';

llxHeader('', $langs->trans($page_name), $help_url);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

print '<a href="setup.php">'.$langs->trans('RestplusSetup').'</a> &nbsp; | &nbsp; ';
print '<a href="targets.php">'.$langs->trans('RestplusTargets').'</a><br><br>';

// Filter form, GET so filtered views stay bookmarkable.
print '<form action="'.$phpSelf.'" method="GET">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('RestplusFilterTarget').'</td>';
print '<td>'.$langs->trans('RestplusFilterStatus').'</td>';
print '<td>'.$langs->trans('RestplusFilterEventType').'</td>';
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
	print $langs->trans('RestplusStatus'.ucfirst($status)).'</option>';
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
print ' <a href="'.$phpSelf.'">'.$langs->trans('Reset').'</a>';
print '</td>';

print '</tr>';
print '</table>';
print '</form>';

// One extra row read tells whether a next page exists, without a count query.
$deliveries = $targetAdmin->listDeliveries($conf->entity, $filterTarget, $filterStatus, $filterEventType, $limit + 1, ($page - 1) * $limit);
$hasMore = count($deliveries) > $limit;
if ($hasMore) {
	$deliveries = array_slice($deliveries, 0, $limit);
}

print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans('Date').'</th>';
print '<th>'.$langs->trans('RestplusDeliveryEvent').'</th>';
print '<th>'.$langs->trans('RestplusFilterEventType').'</th>';
print '<th>'.$langs->trans('RestplusTarget').'</th>';
print '<th class="center">'.$langs->trans('RestplusDeliveryStatus').'</th>';
print '<th class="center">'.$langs->trans('RestplusDeliveryAttempts').'</th>';
print '<th class="center">'.$langs->trans('RestplusDeliveryLastHttpCode').'</th>';
print '<th>'.$langs->trans('RestplusDeliveryLastError').'</th>';
print '<th class="center">'.$langs->trans('Action').'</th>';
print '</tr>'."\n";

if (empty($deliveries)) {
	print '<tr class="oddeven"><td colspan="9" class="opacitymedium">'.$langs->trans('RestplusNoDelivery').'</td></tr>'."\n";
}

foreach ($deliveries as $delivery) {
	print '<tr class="oddeven">';
	print '<td>'.dol_print_date($db->jdate($delivery->date_creation), 'dayhour').'</td>';
	print '<td><span class="opacitymedium">'.dol_escape_htmltag($delivery->fk_event).'</span></td>';
	print '<td>'.dol_escape_htmltag($delivery->event_type).'</td>';
	// The target may be deleted, the log keeps the last known label or the id.
	print '<td>'.($delivery->target_label !== null ? dol_escape_htmltag($delivery->target_label) : '#'.((int) $delivery->fk_target)).'</td>';
	// The status comes from the database, only known keys reach the trans call.
	$statusLabel = $targetAdmin->sanitizeStatusFilter((string) $delivery->status);
	print '<td class="center">'.($statusLabel !== null ? $langs->trans('RestplusStatus'.ucfirst($statusLabel)) : dol_escape_htmltag((string) $delivery->status)).'</td>';
	print '<td class="center">'.((int) $delivery->attempts).'</td>';
	print '<td class="center">'.($delivery->last_http_code !== null ? ((int) $delivery->last_http_code) : '').'</td>';
	print '<td class="opacitymedium">'.dol_escape_htmltag((string) $delivery->last_error).'</td>';
	print '<td class="center">';
	if ($targetAdmin->isReplayableStatus($delivery->status)) {
		// Replay is a POST so a crawler or prefetch never re-queues a delivery.
		print '<form action="'.$phpSelf.'" method="POST" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="replay">';
		print '<input type="hidden" name="id" value="'.((int) $delivery->rowid).'">';
		if ($page > 1) {
			print '<input type="hidden" name="page" value="'.((int) $page).'">';
		}
		if ($filterTarget !== null) {
			print '<input type="hidden" name="filter_target" value="'.((int) $filterTarget).'">';
		}
		if ($filterStatus !== null) {
			print '<input type="hidden" name="filter_status" value="'.dol_escape_htmltag($filterStatus).'">';
		}
		if ($filterEventType !== null) {
			print '<input type="hidden" name="filter_event_type" value="'.dol_escape_htmltag($filterEventType).'">';
		}
		print '<input type="submit" class="button small" value="'.$langs->trans('RestplusDeliveryReplay').'">';
		print '</form>';
	}
	print '</td>';
	print '</tr>'."\n";
}
print '</table>';

// Pagination links keep the filters so paged views stay bookmarkable.
if ($page > 1 || $hasMore) {
	$baseQuery = array();
	if ($filterTarget !== null) {
		$baseQuery['filter_target'] = $filterTarget;
	}
	if ($filterStatus !== null) {
		$baseQuery['filter_status'] = $filterStatus;
	}
	if ($filterEventType !== null) {
		$baseQuery['filter_event_type'] = $filterEventType;
	}
	print '<div class="center">';
	if ($page > 1) {
		print '<a href="'.$phpSelf.'?'.http_build_query($baseQuery + array('page' => $page - 1)).'">&lt; '.$langs->trans('Previous').'</a>';
	}
	if ($page > 1 && $hasMore) {
		print ' &nbsp; ';
	}
	if ($hasMore) {
		print '<a href="'.$phpSelf.'?'.http_build_query($baseQuery + array('page' => $page + 1)).'">'.$langs->trans('Next').' &gt;</a>';
	}
	print '</div>';
}

llxFooter();
$db->close();
