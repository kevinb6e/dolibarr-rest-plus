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
 * \file    dolibridge/admin/setup.php
 * \ingroup dolibridge
 * \brief   Setup page for the Dolibridge module.
 *
 * Full admin UI (targets CRUD, delivery log, settings) lands in tickets #09 and #11.
 * This is a stub so the module's config page resolves without error.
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

$langs->loadLangs(array("admin", "dolibridge@dolibridge"));

// Access control: admin only
if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');

/*
 * Actions
 */

// None yet — full CRUD lands in ticket #09.

/*
 * View
 */

$form = new Form($db);
$help_url = '';
$page_name = "DolibridgeSetup";

llxHeader('', $langs->trans($page_name), $help_url);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

print '<span class="opacitymedium">'.$langs->trans("DolibridgeSetupDescription").'</span><br><br>';

print '<div class="info">'.$langs->trans("DolibridgeSetupStub").'</div>';

llxFooter();
$db->close();
