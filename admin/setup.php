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
 * \file    restplus/admin/setup.php
 * \ingroup restplus
 * \brief   Setup page for the Restplus module.
 *
 * Entry point of the admin UI: links to the target management and the
 * delivery log, plus module information.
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
require_once __DIR__.'/../core/modules/modRestplus.class.php';
require_once __DIR__.'/../class/settings.class.php';

$langs->loadLangs(array("admin", "restplus@restplus"));

// Access control: admin only
if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');

// Escaped once for every printed URL. Header redirects keep the raw value.
$phpSelf = dol_escape_htmltag($_SERVER['PHP_SELF']);

/*
 * Actions
 */

if ($action === 'update_settings') {
	$retrySchedule = RestplusSettings::sanitizeRetryScheduleInput(GETPOST('retry_schedule', 'alphanohtml'));
	if ($retrySchedule === null) {
		setEventMessages($langs->trans('RestplusErrorBadRetrySchedule'), null, 'errors');
		$action = '';
	} else {
		try {
			// An empty field reads as 0 and falls back to the code default on sanitize.
			$cronFrequency = RestplusSettings::sanitizeCronFrequency(GETPOSTINT('cron_frequency'));
			dolibarr_set_const($db, RestplusSettings::CRON_FREQUENCY, $cronFrequency, 'chaine', 0, '', $conf->entity);
			dolibarr_set_const($db, RestplusSettings::RETRY_SCHEDULE, $retrySchedule, 'chaine', 0, '', $conf->entity);
			dolibarr_set_const($db, RestplusSettings::TIMEOUT, RestplusSettings::sanitizeTimeout(GETPOSTINT('timeout')), 'chaine', 0, '', $conf->entity);
			dolibarr_set_const($db, RestplusSettings::IDEMPOTENCY_TTL, RestplusSettings::sanitizeIdempotencyTtl(GETPOSTINT('idempotency_ttl')), 'chaine', 0, '', $conf->entity);
			dolibarr_set_const($db, RestplusSettings::SIGNATURE_TOLERANCE, RestplusSettings::sanitizeSignatureTolerance(GETPOSTINT('signature_tolerance')), 'chaine', 0, '', $conf->entity);
			dolibarr_set_const($db, RestplusSettings::RATE_LIMIT_PER_MINUTE, RestplusSettings::sanitizeRateLimitPerMinute(GETPOSTINT('rate_limit')), 'chaine', 0, '', $conf->entity);

			// The descriptor reads its frequency only at activation, so the cron
			// row is updated too for the change to apply without reactivation.
			$settings = new RestplusSettings($db);
			$settings->applyCronFrequency($cronFrequency, $conf->entity);

			setEventMessages($langs->trans('RestplusSettingsSaved'), null, 'mesgs');
		} catch (RuntimeException $e) {
			setEventMessages(dol_escape_htmltag($e->getMessage()), null, 'errors');
		}
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
}

/*
 * View
 */

$form = new Form($db);
$help_url = '';
$page_name = "RestplusSetup";

llxHeader('', $langs->trans($page_name), $help_url);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

print '<span class="opacitymedium">'.$langs->trans("RestplusSetupDescription").'</span><br><br>';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('RestplusSetup').'</td><td>'.$langs->trans('Description').'</td></tr>';

print '<tr class="oddeven">';
print '<td><a href="targets.php">'.$langs->trans('RestplusTargets').'</a></td>';
print '<td class="opacitymedium">'.$langs->trans('RestplusSetupTargetsLink').'</td>';
print '</tr>'."\n";

print '<tr class="oddeven">';
print '<td><a href="deliveries.php">'.$langs->trans('RestplusDeliveries').'</a></td>';
print '<td class="opacitymedium">'.$langs->trans('RestplusSetupDeliveriesLink').'</td>';
print '</tr>'."\n";

print '<tr class="oddeven">';
print '<td><a href="../api-doc.php" target="_blank">'.$langs->trans('RestplusApiDoc').'</a></td>';
print '<td class="opacitymedium">'.$langs->trans('RestplusApiDocLink').'</td>';
print '</tr>'."\n";

print '</table>';

/*
 * Settings section
 */

// Effective values are shown, so an unset constant displays its code default.
$settingsCronFrequency = RestplusSettings::sanitizeCronFrequency(RestplusSettings::globalInt(RestplusSettings::CRON_FREQUENCY, 0));
$settingsRetrySchedule = implode(',', RestplusSettings::parseRetrySchedule(RestplusSettings::globalString(RestplusSettings::RETRY_SCHEDULE, '')));
$settingsTimeout = RestplusSettings::sanitizeTimeout(RestplusSettings::globalInt(RestplusSettings::TIMEOUT, 0));
$settingsIdempotencyTtl = RestplusSettings::sanitizeIdempotencyTtl(RestplusSettings::globalInt(RestplusSettings::IDEMPOTENCY_TTL, 0));
$settingsSignatureTolerance = RestplusSettings::sanitizeSignatureTolerance(RestplusSettings::globalInt(RestplusSettings::SIGNATURE_TOLERANCE, 0));
$settingsRateLimit = RestplusSettings::sanitizeRateLimitPerMinute(RestplusSettings::globalInt(RestplusSettings::RATE_LIMIT_PER_MINUTE, 0));

print '<br>';
print load_fiche_titre($langs->trans('RestplusSettings'), '', '');

print '<form action="'.$phpSelf.'" method="POST">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update_settings">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('RestplusSettingCronFrequency').'</td><td>';
print '<input type="text" name="cron_frequency" size="6" value="'.((int) $settingsCronFrequency).'">';
print ' <span class="opacitymedium">'.$langs->trans('RestplusSettingCronFrequencyHelp').'</span>';
print '</td></tr>'."\n";

print '<tr class="oddeven"><td>'.$langs->trans('RestplusSettingRetrySchedule').'</td><td>';
print '<input type="text" name="retry_schedule" class="minwidth400" value="'.dol_escape_htmltag($settingsRetrySchedule).'">';
print ' <span class="opacitymedium">'.$langs->trans('RestplusSettingRetryScheduleHelp').'</span>';
print '</td></tr>'."\n";

print '<tr class="oddeven"><td>'.$langs->trans('RestplusSettingTimeout').'</td><td>';
print '<input type="text" name="timeout" size="6" value="'.((int) $settingsTimeout).'">';
print ' <span class="opacitymedium">'.$langs->trans('RestplusSettingTimeoutHelp').'</span>';
print '</td></tr>'."\n";

print '<tr class="oddeven"><td>'.$langs->trans('RestplusSettingIdempotencyTtl').'</td><td>';
print '<input type="text" name="idempotency_ttl" size="8" value="'.((int) $settingsIdempotencyTtl).'">';
print ' <span class="opacitymedium">'.$langs->trans('RestplusSettingIdempotencyTtlHelp').'</span>';
print '</td></tr>'."\n";

print '<tr class="oddeven"><td>'.$langs->trans('RestplusSettingSignatureTolerance').'</td><td>';
print '<input type="text" name="signature_tolerance" size="6" value="'.((int) $settingsSignatureTolerance).'">';
print ' <span class="opacitymedium">'.$langs->trans('RestplusSettingSignatureToleranceHelp').'</span>';
print '</td></tr>'."\n";

print '<tr class="oddeven"><td>'.$langs->trans('RestplusSettingRateLimit').'</td><td>';
print '<input type="text" name="rate_limit" size="6" value="'.((int) $settingsRateLimit).'">';
print ' <span class="opacitymedium">'.$langs->trans('RestplusSettingRateLimitHelp').'</span>';
print '</td></tr>'."\n";

print '</table>';

print '<div class="center">';
print '<input type="submit" class="button button-save" value="'.$langs->trans('Save').'">';
print '</div>';
print '</form>';

// Version is read from the descriptor so the page never drifts from the code.
$module = new modRestplus($db);
print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('ModuleRestplusName').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('RestplusModuleVersion').'</td><td>'.dol_escape_htmltag($module->getVersion()).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('Description').'</td><td class="opacitymedium">'.dol_escape_htmltag($module->getDescLong()).'</td></tr>';
print '</table>';

llxFooter();
$db->close();
