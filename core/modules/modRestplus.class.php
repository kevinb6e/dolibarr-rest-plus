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
 * \defgroup   restplus     Module Restplus
 * \brief      Restplus module descriptor.
 *
 * \file       htdocs/custom/restplus/core/modules/modRestplus.class.php
 * \ingroup    restplus
 * \brief      Description and activation file for module Restplus
 */

declare(strict_types=1);

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/functions.lib.php';

/**
 * Description and activation class for module Restplus
 */
class modRestplus extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf, $langs;

		$this->db = $db;

		// Id for module (must be unique).
		// Reserved on https://wiki.dolibarr.org/index.php/List_of_modules_id
		// Range 145330-145349. See issue #02 for reservation status.
		$this->numero = 145330;

		// Key text used to identify module (for permissions, menus, etc...)
		$this->rights_class = 'restplus';

		// Family can be 'base' (core modules),'crm','financial','hr','projects','products','ecm','technic' (transverse modules),'interface' (link with external tools),'other','...'
		$this->family = "interface";

		// Module position in the family on 2 digits ('01', '10', '20', ...)
		$this->module_position = '90';

		// Module label (no space allowed), used if translation string 'ModuleRestplusName' not found
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		// Module description, used if translation string 'ModuleRestplusDesc' not found
		$this->description = "Signed webhooks, atomic create-with-lines, idempotency keys, rate limiting, and raw document download for the Dolibarr REST API";
		$this->descriptionlong = "Restplus v1.0.0 — Dolibarr REST API extension module. Features: signed webhooks (HMAC-SHA256, Stripe-style events, retry with backoff), atomic create-with-lines for invoices and orders (single POST with nested lines), idempotency keys (24h TTL, prevents duplicate creation on retries), rate limiting (100 req/min on write endpoints), raw document download (returns bytes instead of base64 JSON), recurring invoices CRUD, orders CRUD, OpenAPI 3.1 spec with interactive Swagger UI at /custom/restplus/api-doc.php. Module ID: 145330. License: GPL-3.0. Documentation: https://github.com/kevinb6e/dolibarr-rest-plus";

		// Author
		$this->editor_name = 'Kevin Bataille';
		$this->editor_url = 'https://github.com/kevinb6e/dolibarr-rest-plus';

		// Possible values for version are: 'development', 'experimental', 'dolibarr', 'dolibarr_deprecated', 'experimental_deprecated' or a version string like 'x.y.z'
		$this->version = '1.0.0';

		// Key used in llx_const table to save module status enabled/disabled
		$this->const_name = 'MAIN_MODULE_'.dol_strtoupper($this->name);

		// Name of image file used for this module
		$this->picto = 'generic';

		// Define some features supported by module
		$this->module_parts = array(
			'triggers' => 1,       // Module has its own trigger directory (core/triggers)
			'login' => 0,
			'substitutions' => 0,
			'menus' => 1,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'printing' => 0,
			'theme' => 0,
			'css' => array(),
			'js' => array(),
			'hooks' => array(),
			'moduleforexternal' => 0,
			'websitetemplates' => 0,
			'captcha' => 0
		);

		// Data directories to create when module is enabled
		$this->dirs = array(
			"/restplus/temp",
		);

		// Config pages (admin setup). Full path required for external modules:
		// the 'page@module' syntax resolves to /module/admin/page which is
		// wrong for modules installed under custom/.
		$this->config_page_url = array("/custom/restplus/admin/setup.php");

		// Dependencies
		$this->hidden = false;
		$this->depends = array('modApi'); // Requires Dolibarr API module
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array("restplus@restplus");
		$this->phpmin = array(8, 1);
		$this->need_dolibarr_version = array(20, 0);
		$this->lastupdates = '2026-12-20';
		$this->forcelangdir = array('restplus');

		// Constants deployed at module enable
		$this->const = array();

		// Cron jobs (registered at module enable)
		// The descriptor key is 'method', not 'methodename'. insert_cronjobs()
		// reads 'method', so the wrong key would silently register no method.
		$this->cronjobs = array(
			0 => array(
				'label' => 'RestplusWebhookDelivery',
				'jobtype' => 'method',
				'class' => '/restplus/class/deliveryworker.class.php',
				'objectname' => 'RestplusDeliveryWorker',
				'method' => 'processDeliveries',
				'frequency' => 5,
				'unitfrequency' => 60, // every 5 minutes
				'status' => 1,
				'test' => 'isModEnabled("restplus")',
				'priority' => 50,
			),
			1 => array(
				'label' => 'RestplusPurgeOldData',
				'jobtype' => 'method',
				'class' => '/restplus/class/purge.class.php',
				'objectname' => 'RestplusPurge',
				'method' => 'run',
				'frequency' => 1,
				'unitfrequency' => 86400, // every day
				'status' => 1,
				'test' => 'isModEnabled("restplus")',
				'priority' => 60,
			),
		);

		// Module rights (permissions)
		$this->rights = array();
		// Bridge endpoints reuse core rights (facture->creer, etc.).
		// Business expenses own their table, so they declare module rights
		// instead of depending on a core module being enabled. ADR 0008.
		$this->rights[0] = array(1453301, 'Read business expenses', 0, 0, 'read', '');
		$this->rights[1] = array(1453302, 'Create business expenses', 0, 0, 'create', '');
		$this->rights[2] = array(1453303, 'Update business expenses', 0, 0, 'update', '');
		$this->rights[3] = array(1453304, 'Delete business expenses', 0, 0, 'delete', '');
		// Admin UI is gated by $user->admin.

		// Menu entries
		$this->menu = array();
		$r = 0;
		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=tools',
			'type' => 'left',
			'titre' => 'RestplusMenuApiDoc',
			'mainmenu' => 'tools',
			'leftmenu' => 'restplus',
			'url' => '/custom/restplus/api-doc.php',
			'langs' => 'restplus@restplus',
			'position' => 100,
			'enabled' => '$conf->restplus->enabled',
			'perms' => '1',
			'target' => '_blank',
			'user' => 2,
		);
		$r++;
	}

	/**
	 * Function called when module is enabled.
	 * Creates tables, directories, and constants.
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int             1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		// Create module data directories. DOL_DATA_ROOT is the constant core
		// defines for the documents directory. The conf property of the same
		// name does not exist, so reading it warned and targeted the
		// filesystem root instead of the documents directory.
		if (!is_dir(DOL_DATA_ROOT . '/restplus')) {
			dol_mkdir(DOL_DATA_ROOT . '/restplus');
		}
		if (!is_dir(DOL_DATA_ROOT . '/restplus/temp')) {
			dol_mkdir(DOL_DATA_ROOT . '/restplus/temp');
		}

		// Table creation is delegated to _load_tables so future tickets only add SQL files.
		// It runs llx_*.sql files then llx_*.key.sql files from sql/.
		// The idempotency table of ticket #07 lands in the same directory later.
		$result = $this->_load_tables('/restplus/sql/');
		if ($result < 0) {
			return -1; // Do not activate module if error 'not allowed' returned when loading module SQL queries
		}

		return $this->_init(array(), $options);
	}

	/**
	 * Function called when module is disabled.
	 * Removes data directories and constants. Never drops tables.
	 *
	 * @param string $options Options when disabling module ('', 'noboxes')
	 * @return int             1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		global $conf;

		// Never drop tables on disable — data preservation invariant.
		// Directories are left in place; they carry no behavioral trace.

		return $this->_remove(array(), $options);
	}

	/**
	 * Return long description as plain text, without HTML wrapper.
	 *
	 * The parent DolibarrModules::getDescLong() wraps content in
	 * <div class="moduledesclong"> and parses README*.md as markdown.
	 * admin/modulehelp.php then wraps the result in ANOTHER
	 * <div class="moduledesclong">, producing nested divs with parsed
	 * HTML that some renderers display as escaped text with literal \n.
	 *
	 * This override returns the descriptionlong property as plain text.
	 * modulehelp.php provides the single <div> wrapper. README files
	 * remain in the repo for GitHub but are ignored by Dolibarr.
	 *
	 * @return string Plain text long description
	 */
	public function getDescLong()
	{
		global $langs;

		if (is_array($this->langfiles)) {
			foreach ($this->langfiles as $val) {
				if ($val) {
					$langs->load($val);
				}
			}
		}

		return $langs->transnoentitiesnoconv($this->descriptionlong);
	}
}
