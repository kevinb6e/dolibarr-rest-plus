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

namespace Luracast\Restler;

// The unit suite runs without Dolibarr, so the Restler class is absent.
// This stub mirrors the public constructor only. The real constructor also
// records the Restler event stage, which pure logic tests never observe.
if (!class_exists(RestException::class)) {
	class RestException extends \Exception
	{
		/**
		 * @var array<int,string> HTTP status codes, subset of the Restler map
		 */
		public static $codes = [
			400 => 'Bad Request',
			401 => 'Unauthorized',
			403 => 'Forbidden',
			404 => 'Not Found',
			409 => 'Conflict',
			422 => 'Unprocessable Entity',
			500 => 'Internal Server Error',
		];

		/**
		 * @param int         $httpStatusCode HTTP status code
		 * @param string|null $errorMessage   Error message
		 * @param array       $details        Any extra detail about the exception
		 * @param \Exception  $previous       Previous exception if any
		 */
		public function __construct($httpStatusCode, $errorMessage = null, array $details = [], ?\Exception $previous = null)
		{
			parent::__construct((string) $errorMessage, (int) $httpStatusCode, $previous);
		}
	}
}
