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
 * \file    core/triggers/interface_95_modDolibridge_DolibridgeTriggers.class.php
 * \ingroup dolibridge
 * \brief   Trigger that enqueues webhook events for Dolibarr business events.
 */

declare(strict_types=1);

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
require_once __DIR__.'/../../class/webhookenqueue.class.php';

/**
 * Class of triggers for the Dolibridge module.
 *
 * The handler only inserts event and delivery rows. It never performs HTTP
 * because triggers run inside the business object transaction, and provider
 * IO inside a transaction would hold database locks during network calls.
 */
class InterfaceDolibridgeTriggers extends DolibarrTriggers
{
	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		parent::__construct($db);

		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = 'dolibridge';
		$this->description = 'Enqueue signed webhook events on Dolibarr business events.';
		$this->version = self::VERSIONS['prod'];
		$this->picto = 'technic';
	}

	/**
	 * Function called when a Dolibarr business event is done.
	 *
	 * @param string       $action Event action code
	 * @param CommonObject $object Object
	 * @param User         $user   Object user
	 * @param Translate    $langs  Object langs
	 * @param Conf         $conf   Object conf
	 * @return int Return integer <0 if KO, 0 if no triggered ran, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('dolibridge')) {
			return 0;
		}

		$enqueue = new DolibridgeWebhookEnqueue($this->db);
		$eventType = $enqueue->eventTypeForTrigger((string) $action);
		if ($eventType === null) {
			return 0;
		}

		try {
			$eventId = $enqueue->enqueueEvent($eventType, $object);
		} catch (Throwable $e) {
			// A webhook failure must never block the Dolibarr action it observes.
			// The dispatcher treats a negative return as blocking, so failures return 0.
			dol_syslog('Dolibridge trigger '.$action.' enqueue failed: '.$e->getMessage(), LOG_ERR);
			return 0;
		}

		return $eventId === null ? 0 : 1;
	}
}
