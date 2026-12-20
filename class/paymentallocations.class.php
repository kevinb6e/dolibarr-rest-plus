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

/**
 * Reads the payment to invoice allocations of llx_paiement_facture.
 *
 * A payment splits across one or more invoices, and only this table knows
 * how much of the payment total belongs to each invoice. The table carries
 * no entity column, so every query joins llx_paiement for the entity scope.
 * Amounts stay in major units here, the serializer converts them at the edge.
 */
class RestplusPaymentAllocations
{
	/**
	 * @var DoliDB Database handler
	 */
	private $db;

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Fetch the allocations of one payment.
	 *
	 * @param int $paymentId Payment rowid
	 * @return array<int,object> Rows with invoice_id and amount in major units
	 * @throws RestException 503 Database error
	 */
	public function fetchForPayment(int $paymentId): array
	{
		$map = $this->fetchForPayments(array($paymentId));
		return $map[$paymentId] ?? array();
	}

	/**
	 * Fetch the allocations of several payments in one query.
	 *
	 * @param array<int,int> $paymentIds Payment rowids
	 * @return array<int,array<int,object>> Map of payment id to allocation rows
	 * @throws RestException 503 Database error
	 */
	public function fetchForPayments(array $paymentIds): array
	{
		$ids = array();
		foreach ($paymentIds as $paymentId) {
			$ids[] = (int) $paymentId;
		}
		if (empty($ids)) {
			return array();
		}
		// getEntity returns a core built list of ints, cast again before
		// interpolation so no raw string ever reaches the SQL.
		$entities = array();
		foreach (explode(',', getEntity('invoice')) as $entity) {
			$entities[] = (int) $entity;
		}
		$sql = 'SELECT pf.fk_paiement, pf.fk_facture AS invoice_id, pf.amount';
		$sql .= ' FROM '.$this->db->prefix().'paiement_facture AS pf';
		$sql .= ' INNER JOIN '.$this->db->prefix().'paiement AS p ON p.rowid = pf.fk_paiement';
		$sql .= ' WHERE pf.fk_paiement IN ('.implode(',', $ids).')';
		$sql .= ' AND p.entity IN ('.implode(',', $entities).')';
		// Insertion order keeps the allocation list stable for consumers.
		$sql .= ' ORDER BY pf.rowid ASC';
		$resql = $this->db->query($sql);
		if (!$resql) {
			// The SQL error stays in the log: the client gets a generic message.
			dol_syslog(__METHOD__.' SQL error when retrieving payment allocations: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving payment allocations');
		}
		$map = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$map[(int) $obj->fk_paiement][] = $obj;
		}
		$this->db->free($resql);
		return $map;
	}
}
