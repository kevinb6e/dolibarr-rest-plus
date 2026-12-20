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

require_once __DIR__.'/datenormalizer.class.php';

/**
 * Shared whitelist serializer for Dolibridge resources.
 *
 * One whitelist feeds both REST responses and webhook payloads, so the two
 * surfaces cannot drift apart. Only listed properties are read, which keeps
 * internal Dolibarr properties out of the output by construction.
 * Money leaves as integer cents because this class is the single conversion boundary.
 */
class DolibridgeSerializer
{
	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const INVOICE_WHITELIST = [
		'id' => 'int',
		'ref' => 'string',
		'ref_ext' => 'string',
		'socid' => 'int',
		'statut' => 'int',
		'date' => 'date',
		'date_lim_reglement' => 'date',
		'total_ht' => 'money',
		'total_vat' => 'money',
		'total_ttc' => 'money',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const THIRDPARTY_WHITELIST = [
		'id' => 'int',
		'nom' => 'string',
		'name_alias' => 'string',
		'email' => 'string',
		'phone' => 'string',
		'client' => 'int',
		'fournisseur' => 'int',
		'datec' => 'date',
	];

	/**
	 * @var array<string,string> Map of source property to conversion type
	 */
	private const CONTACT_WHITELIST = [
		'id' => 'int',
		'lastname' => 'string',
		'firstname' => 'string',
		'email' => 'string',
		'phone_pro' => 'string',
		'phone_perso' => 'string',
		'phone_mobile' => 'string',
		'socid' => 'int',
		'datec' => 'date',
	];

	/**
	 * Serialize an invoice business object.
	 *
	 * @param object $invoice Facture instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned resource, money in integer cents, dates in ISO 8601 UTC
	 */
	public function serializeInvoice(object $invoice): array
	{
		return $this->serializeWithWhitelist($invoice, self::INVOICE_WHITELIST);
	}

	/**
	 * Serialize a thirdparty business object.
	 *
	 * @param object $thirdparty Societe instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned resource, dates in ISO 8601 UTC
	 */
	public function serializeThirdparty(object $thirdparty): array
	{
		return $this->serializeWithWhitelist($thirdparty, self::THIRDPARTY_WHITELIST);
	}

	/**
	 * Serialize a contact business object.
	 *
	 * @param object $contact Contact instance, or a stdClass mock with the same properties in tests
	 * @return array<string,mixed> Cleaned resource, dates in ISO 8601 UTC
	 */
	public function serializeContact(object $contact): array
	{
		return $this->serializeWithWhitelist($contact, self::CONTACT_WHITELIST);
	}

	/**
	 * Build the output array from a whitelist.
	 *
	 * @param object $source Business object or mock
	 * @param array<string,string> $whitelist Map of source property to conversion type
	 * @return array<string,mixed>
	 */
	private function serializeWithWhitelist(object $source, array $whitelist): array
	{
		$result = [];
		foreach ($whitelist as $property => $type) {
			// Absent properties are omitted. Inventing keys would break strict consumers.
			if (!property_exists($source, $property)) {
				continue;
			}
			$result[$property] = $this->convert($source->$property, $type);
		}
		return $result;
	}

	/**
	 * Convert one property value according to its whitelist type.
	 *
	 * @param mixed $value Raw property value
	 * @param string $type Conversion type: int, string, date, money
	 * @return mixed
	 */
	private function convert(mixed $value, string $type): mixed
	{
		if ($value === null || $value === '') {
			return null;
		}
		return match ($type) {
			'int' => (int) $value,
			'string' => (string) $value,
			'date' => DolibridgeDateNormalizer::toIso8601($value),
			'money' => (int) round(((float) $value) * 100),
		};
	}
}
