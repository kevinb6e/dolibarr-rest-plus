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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

use Luracast\Restler\RestException;

/**
 * Pure decision logic for the credit note endpoints.
 *
 * The rules live here rather than inline in the API class so they run
 * under PHPUnit without a Dolibarr install, like RestplusDocumentDownload
 * does for the document endpoints. The class name carries the module
 * prefix because Dolibarr loads module code in the shared global namespace.
 */
class RestplusCreditNote
{
	/**
	 * @var int Facture::TYPE_CREDIT_NOTE, duplicated so the unit suite never loads core
	 */
	public const TYPE_CREDIT_NOTE = 2;

	/**
	 * Refuse external users (socid > 0) on every credit note endpoint.
	 *
	 * Credit notes consume deposit credits at validation time, a company
	 * level operation an external user must never trigger.
	 *
	 * @param int $socid Thirdparty id of the calling user, 0 for internal users
	 * @return void
	 * @throws RestException 403 When the caller is an external user
	 */
	public static function assertInternalUser(int $socid): void
	{
		if ($socid > 0) {
			throw new RestException(403, 'Credit notes are not accessible to external users');
		}
	}

	/**
	 * Refuse credit note fields on the standard invoice creation payload.
	 *
	 * POST /v1/invoices must not stay a back door around the dedicated
	 * credit note endpoints, which validate the source invoice.
	 *
	 * @param array<string,mixed> $data Boundary payload of POST /v1/invoices
	 * @return void
	 * @throws RestException 400 When the payload asks for a credit note
	 */
	public static function assertStandardInvoicePayload(array $data): void
	{
		if (isset($data['type']) && (int) $data['type'] === self::TYPE_CREDIT_NOTE) {
			throw new RestException(400, 'Credit notes are created through POST /v1/credit-notes, not POST /v1/invoices');
		}
		if (!empty($data['fk_facture_source'])) {
			throw new RestException(400, 'fk_facture_source is only accepted on POST /v1/credit-notes');
		}
	}

	/**
	 * Enforce that the source invoice of a credit note is usable.
	 *
	 * Core inserts fk_facture_source raw and consumes deposit credits on
	 * validation with no entity filter, so an unvalidated source is a
	 * cross-entity write primitive. Every rule below closes one hole:
	 * nonexistent reference, cross-entity source, credit note of a credit
	 * note, source of another thirdparty, source the caller cannot see.
	 *
	 * @param object|null $source        Fetched source Facture, null when the fetch found nothing
	 * @param int         $payloadSocid  Thirdparty id of the payload, 0 when absent (input validation reports it)
	 * @param int         $currentEntity Entity of the API user
	 * @param bool        $accessAllowed Result of the caller access check on the source
	 * @return void
	 * @throws RestException 400 or 403 When the source is unusable
	 */
	public static function assertSourceUsable(?object $source, int $payloadSocid, int $currentEntity, bool $accessAllowed): void
	{
		if ($source === null) {
			throw new RestException(400, 'fk_facture_source references a nonexistent invoice');
		}
		if (isset($source->entity) && (int) $source->entity !== $currentEntity) {
			throw new RestException(403, 'fk_facture_source belongs to another entity');
		}
		if (isset($source->type) && (int) $source->type === self::TYPE_CREDIT_NOTE) {
			throw new RestException(400, 'fk_facture_source must reference a standard invoice, not a credit note');
		}
		if ($payloadSocid > 0 && isset($source->socid) && (int) $source->socid !== $payloadSocid) {
			throw new RestException(400, 'fk_facture_source belongs to another thirdparty than the payload socid');
		}
		if (!$accessAllowed) {
			throw new RestException(403, 'Access not allowed on the source invoice');
		}
	}

	/**
	 * Answer 409 when the core delete refused the operation.
	 *
	 * Facture::delete answers 0 when the invoice is not erasable (validated
	 * invoice, consumed credit note...) and a negative value on error. Both
	 * mean the credit note still exists, so neither is a success.
	 *
	 * @param int    $result Core delete result
	 * @param string $error  Core error message carried by the object
	 * @return void
	 * @throws RestException 409 When the delete did not happen
	 */
	public static function assertDeleteSucceeded(int $result, string $error): void
	{
		if ($result <= 0) {
			throw new RestException(409, 'Credit note could not be deleted. '.$error);
		}
	}
}
