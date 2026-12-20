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

declare(strict_types=1);

use Luracast\Restler\RestException;

require_once __DIR__.'/serializer.class.php';

/**
 * API class for the Dolibridge bridge endpoints.
 *
 * Core discovery maps the first URL segment to this class through the file
 * name, so api_dolibridge.class.php becomes the /dolibridge route root.
 * Each method carries its own @url annotation with the /v1/ prefix.
 * Authentication and error serialization are the core ones, inherited from
 * DolibarrApi and Restler. Errors are thrown as RestException only.
 *
 * @access protected
 * @class DolibarrApiAccess {@requires user,external}
 */
class Dolibridge extends DolibarrApi
{
	/**
	 * @var DolibridgeSerializer Shared whitelist serializer for every resource shape
	 */
	private DolibridgeSerializer $serializer;

	/**
	 * Constructor.
	 *
	 * Core API classes take no argument here because Restler instantiates
	 * the class without parameters, so the database handler comes from the global scope.
	 */
	public function __construct()
	{
		global $db;
		$this->db = $db;
		$this->serializer = new DolibridgeSerializer();
	}
}
