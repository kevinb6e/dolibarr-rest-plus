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
 * \file    restplus/admin/target_events.php
 * \ingroup restplus
 * \brief   Event type subscriptions of one webhook target.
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

try {
	$target = $id > 0 ? $targetAdmin->fetchTarget($id, $conf->entity) : null;
} catch (RuntimeException $e) {
	accessforbidden(dol_escape_htmltag($e->getMessage()));
}
if ($target === null) {
	accessforbidden($langs->trans('ErrorRecordNotFound'));
}

/*
 * Actions
 */

if ($action === 'save') {
	try {
		// Posted checkboxes are client input, the helper keeps known types only.
		$posted = GETPOST('event_types', 'array');
		$targetAdmin->saveSubscriptions($id, is_array($posted) ? $posted : array());
		setEventMessages($langs->trans('RestplusSubscriptionsSaved'), null, 'mesgs');
	} catch (RuntimeException $e) {
		setEventMessages(dol_escape_htmltag($e->getMessage()), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id);
	exit;
}

/*
 * View
 */

$form = new Form($db);
$subscribed = $targetAdmin->getSubscribedEventTypes($id);
$groups = $targetAdmin->eventTypesGroupedByResource();

$help_url = '';
$page_name = 'RestplusEventSubscriptions';

llxHeader('', $langs->trans($page_name), $help_url);

$linkback = '<a href="targets.php">'.$langs->trans('RestplusBackToTargets').'</a>';
print load_fiche_titre($langs->trans($page_name).' - '.dol_escape_htmltag($target->label), $linkback, 'title_setup');

print '<form action="'.$phpSelf.'" method="POST">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<input type="hidden" name="id" value="'.((int) $id).'">';

print '<table class="noborder centpercent">';

foreach ($groups as $resource => $eventTypes) {
	print '<tr class="liste_titre"><td colspan="2">'.dol_escape_htmltag(ucfirst($resource)).'</td></tr>'."\n";
	foreach ($eventTypes as $eventType) {
		print '<tr class="oddeven">';
		print '<td>'.dol_escape_htmltag($eventType).'</td>';
		print '<td class="center">';
		print '<input type="checkbox" name="event_types[]" value="'.dol_escape_htmltag($eventType).'"';
		print in_array($eventType, $subscribed, true) ? ' checked' : '';
		print '>';
		print '</td>';
		print '</tr>'."\n";
	}
}

print '</table>';

print '<div class="center">';
print '<input type="submit" class="button button-save" value="'.$langs->trans('Save').'">';
print '</div>';
print '</form>';

llxFooter();
$db->close();
