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
 * Pure decision logic for the invoice delete endpoint.
 *
 * The rules live here rather than inline in the API class so they run
 * under PHPUnit without a Dolibarr install, like RestplusCreditNote
 * does for the credit note endpoints.
 */
class RestplusInvoiceDelete
{
	/**
	 * @var int Facture::STATUS_DRAFT, duplicated so the unit suite never loads core
	 */
	public const STATUS_DRAFT = 0;

	/**
	 * Refuse the delete of any non draft invoice.
	 *
	 * A validated invoice carries a legal number and possibly payments.
	 * Erasing it would break the numbering sequence and the ledger, so
	 * only the draft status is deletable.
	 *
	 * @param int $statut Core invoice status
	 * @return void
	 * @throws RestException 409 When the invoice is not a draft
	 */
	public static function assertDraftStatus(int $statut): void
	{
		if ($statut !== self::STATUS_DRAFT) {
			throw new RestException(409, 'Only draft invoices can be deleted');
		}
	}

	/**
	 * Answer 409 when the core delete refused the operation.
	 *
	 * Facture::delete answers 0 when the invoice is not erasable and a
	 * negative value on error. Both mean the invoice still exists, so
	 * neither is a success.
	 *
	 * @param int    $result Core delete result
	 * @param string $error  Core error message carried by the object
	 * @return void
	 * @throws RestException 409 When the delete did not happen
	 */
	public static function assertDeleteSucceeded(int $result, string $error): void
	{
		if ($result <= 0) {
			throw new RestException(409, 'Invoice could not be deleted. '.$error);
		}
	}
}
