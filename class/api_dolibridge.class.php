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

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

require_once __DIR__.'/serializer.class.php';
require_once __DIR__.'/invoiceinput.class.php';
require_once __DIR__.'/documentdownload.class.php';
require_once __DIR__.'/idempotency.class.php';
require_once __DIR__.'/listquery.class.php';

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
	/** @var string Route identifier scoping idempotency keys for invoice creation */
	private const IDEMPOTENCY_ENDPOINT_INVOICE = 'v1/invoices';

	/** @var array<string,string> Invoice list sort whitelist, public name to SQL column */
	private const INVOICE_SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'date' => 't.date',
		'total_ht' => 't.total_ht',
		'total_ttc' => 't.total_ttc',
	];

	/** @var array<string,string> Thirdparty list sort whitelist, public name to SQL column */
	private const THIRDPARTY_SORTFIELDS = [
		'rowid' => 't.rowid',
		'nom' => 't.nom',
		'name_alias' => 't.name_alias',
		'email' => 't.email',
		'datec' => 't.datec',
	];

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

	/**
	 * Download a document as raw bytes with proper headers.
	 *
	 * Query parameters mirror the core download endpoint: modulepart,
	 * original_file and an optional subdir joined ahead of original_file.
	 * Access checks mirror core as well, so a consumer switches by changing
	 * one path segment only. Parameters are read with GETPOST because the
	 * module convention forbids raw superglobals.
	 *
	 * @url GET v1/documents/download
	 *
	 * @throws RestException 400 Bad value for parameter modulepart or original_file
	 * @throws RestException 403 Access denied
	 * @throws RestException 404 File not found
	 */
	public function getDocumentDownload()
	{
		global $conf;

		// The nohtml filter keeps traversal sequences intact on purpose.
		// The path safety check below rejects them with a 403 like core does.
		// A stricter filter would silently rewrite traversal attempts into other paths.
		$modulepart = GETPOST('modulepart', 'alpha');
		$original_file = GETPOST('original_file', 'nohtml');
		$subdir = GETPOST('subdir', 'nohtml');

		DolibridgeDocumentDownload::assertRequiredParams($modulepart, $original_file);
		$modulepart = DolibridgeDocumentDownload::normalizeModulepart($modulepart, !empty(DolibarrApiAccess::$user->admin));

		$relativefile = DolibridgeDocumentDownload::buildRelativeFile($original_file, $subdir);

		$entity = $conf->entity;
		$check_access = dol_check_secure_access_document($modulepart, $relativefile, $entity, DolibarrApiAccess::$user, '', 'read');
		$accessallowed = $check_access['accessallowed'];
		$sqlprotectagainstexternals = $check_access['sqlprotectagainstexternals'];
		$original_file = $check_access['original_file'];

		DolibridgeDocumentDownload::assertSafePath($original_file);
		if (!$accessallowed) {
			throw new RestException(403);
		}
		if (!checkUserAccessToDocumentObject(DolibarrApiAccess::$user, $modulepart, $relativefile, 'read')) {
			throw new RestException(403, 'Access not allowed to the object of this document');
		}

		// External users only receive documents of their own thirdparty.
		// The core lookup returns the SQL that enforces this restriction.
		if (DolibarrApiAccess::$user->socid > 0) {
			if ($sqlprotectagainstexternals) {
				$resql = $this->db->query($sqlprotectagainstexternals);
				if ($resql) {
					$num = $this->db->num_rows($resql);
					$i = 0;
					while ($i < $num) {
						$obj = $this->db->fetch_object($resql);
						if (DolibarrApiAccess::$user->socid != $obj->fk_soc) {
							throw new RestException(403, 'Not allowed to download documents with such a ref');
						}
						$i++;
					}
				}
			}
		}

		$filename = basename($original_file);
		$original_file_osencoded = dol_osencode($original_file);

		if (!dol_is_file($original_file)) {
			dol_syslog("Try to download not found file ".$original_file_osencoded, LOG_WARNING);
			throw new RestException(404, 'File not found');
		}

		// The connection is released before streaming so a slow consumer
		// does not hold a database slot for the whole transfer.
		if (is_object($this->db)) {
			$this->db->close();
		}

		// Restler would JSON encode any returned value. The bytes therefore
		// leave through direct headers and a streamed read. This mirrors the
		// PassThrough helper Restler uses for files outside the web root.
		// The exit stops the serializer from replacing the Content-Type header.
		header('Content-Type: '.dol_mimetype($filename));
		header('Content-Disposition: '.DolibridgeDocumentDownload::buildContentDisposition($filename));
		header('Content-Length: '.((int) dol_filesize($original_file)));
		readfileLowMemory($original_file_osencoded);
		exit;
	}

	/**
	 * List invoices with paging, filtering, sorting and on demand embeds.
	 *
	 * The paging block carries absolute navigation URLs, so a consumer walks
	 * the list without building query strings. Rights mirror the core list:
	 * an external user only sees their own thirdparty, and an internal user
	 * without the client voir right only sees their own sales perimeter.
	 * A zero match list answers 200 with an empty data array, because a list
	 * endpoint reports a collection, not a missing resource.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/invoices
	 *
	 * @throws RestException 400 Bad value for parameter status, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 */
	public function getInvoiceList()
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = DolibridgeListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = DolibridgeListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = GETPOST('status', 'nohtml');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = DolibridgeListQuery::normalizeSortfield(GETPOST('sortfield', 'nohtml'), self::INVOICE_SORTFIELDS, 'rowid');
		$sortorder = DolibridgeListQuery::normalizeSortorder(GETPOST('sortorder', 'nohtml'));
		$include = DolibridgeListQuery::parseInclude(GETPOST('include', 'nohtml'), array('lines', 'thirdparty'));

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'facture AS t';
		$sql .= ' INNER JOIN '.$this->db->prefix().'societe AS s ON (s.rowid = t.fk_soc)';
		$sql .= ' WHERE t.entity IN ('.getEntity('invoice').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			// External users only see their own thirdparty, like the core list does.
			$sql .= ' AND t.fk_soc = '.((int) DolibarrApiAccess::$user->socid);
		} elseif ($thirdpartyId > 0) {
			$sql .= ' AND t.fk_soc = '.((int) $thirdpartyId);
		}
		if (!DolibarrApiAccess::$user->socid && !DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.fk_soc', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= DolibridgeListQuery::invoiceStatusSql($status);

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving invoice list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving invoice list');
		}

		$invoices = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$invoice = new Facture($this->db);
			if ($invoice->fetch($obj->rowid) > 0) {
				$this->applyInvoiceLinesInclude($invoice, $include);
				$invoices[] = $invoice;
			}
		}
		$this->db->free($resql);

		// One query for every thirdparty of the page, instead of one per invoice.
		$thirdpartyBySocid = array();
		if (in_array('thirdparty', $include, true)) {
			$socids = array();
			foreach ($invoices as $invoice) {
				$socids[(int) $invoice->socid] = (int) $invoice->socid;
			}
			$thirdpartyBySocid = $this->fetchThirdpartiesBySocid(array_values($socids));
		}

		$total = 0;
		$resqlTotals = $this->db->query($sqlTotals);
		if ($resqlTotals) {
			$totalObj = $this->db->fetch_object($resqlTotals);
			$total = $totalObj ? (int) $totalObj->total : 0;
			$this->db->free($resqlTotals);
		}

		return array(
			'data' => $this->serializer->serializeInvoiceList($invoices, $thirdpartyBySocid),
			'meta' => array(
				'paging' => DolibridgeListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/invoices'),
					$this->currentListParams(array('status', 'thirdparty_id', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one invoice with on demand embeds.
	 *
	 * @param int $id Invoice rowid
	 * @return array<string,mixed> Serialized invoice resource
	 *
	 * @url GET v1/invoices/{id}
	 *
	 * @throws RestException 400 Bad value for parameter include
	 * @throws RestException 403 Rights missing or access denied on the invoice
	 * @throws RestException 404 Invoice not found
	 */
	public function getInvoice($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$invoice = new Facture($this->db);
		if ($invoice->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
		}

		$include = DolibridgeListQuery::parseInclude(GETPOST('include', 'nohtml'), array('lines', 'thirdparty'));
		$this->applyInvoiceLinesInclude($invoice, $include);

		$thirdparty = null;
		if (in_array('thirdparty', $include, true) && $invoice->socid > 0) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($invoice->socid) <= 0) {
				$thirdparty = null;
			}
		}

		return $this->serializer->serializeInvoice($invoice, $thirdparty);
	}

	/**
	 * List thirdparties with paging, filtering and sorting.
	 *
	 * The list supports no include parameter. Embedding contacts would cost
	 * one query per row, and the single thirdparty endpoint covers that need.
	 * Rights mirror the core list, including the external user restriction.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/thirdparties
	 *
	 * @throws RestException 400 Bad value for parameter status, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 */
	public function getThirdpartyList()
	{
		if (!DolibarrApiAccess::$user->hasRight('societe', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = DolibridgeListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = DolibridgeListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = GETPOST('status', 'nohtml');
		$sortfield = DolibridgeListQuery::normalizeSortfield(GETPOST('sortfield', 'nohtml'), self::THIRDPARTY_SORTFIELDS, 'rowid');
		$sortorder = DolibridgeListQuery::normalizeSortorder(GETPOST('sortorder', 'nohtml'));
		DolibridgeListQuery::parseInclude(GETPOST('include', 'nohtml'), array());

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'societe AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('societe').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			$sql .= ' AND t.rowid = '.((int) DolibarrApiAccess::$user->socid);
		} elseif (!DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.rowid', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= DolibridgeListQuery::thirdpartyStatusSql($status);

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving thirdparty list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving thirdparty list');
		}

		$thirdparties = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($obj->rowid) > 0) {
				$thirdparties[] = $thirdparty;
			}
		}
		$this->db->free($resql);

		$total = 0;
		$resqlTotals = $this->db->query($sqlTotals);
		if ($resqlTotals) {
			$totalObj = $this->db->fetch_object($resqlTotals);
			$total = $totalObj ? (int) $totalObj->total : 0;
			$this->db->free($resqlTotals);
		}

		return array(
			'data' => $this->serializer->serializeThirdpartyList($thirdparties),
			'meta' => array(
				'paging' => DolibridgeListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/thirdparties'),
					$this->currentListParams(array('status', 'sortfield', 'sortorder', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one thirdparty with on demand embeds.
	 *
	 * @param int $id Thirdparty rowid
	 * @return array<string,mixed> Serialized thirdparty resource
	 *
	 * @url GET v1/thirdparties/{id}
	 *
	 * @throws RestException 400 Bad value for parameter include
	 * @throws RestException 403 Rights missing or access denied on the thirdparty
	 * @throws RestException 404 Thirdparty not found
	 */
	public function getThirdparty($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('societe', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}

		$include = DolibridgeListQuery::parseInclude(GETPOST('include', 'nohtml'), array('contacts'));

		$contacts = null;
		if (in_array('contacts', $include, true)) {
			$contacts = $this->fetchThirdpartyContacts((int) $thirdparty->id);
		}

		return $this->serializer->serializeThirdparty($thirdparty, $contacts);
	}

	/**
	 * Create an invoice with its lines in one call.
	 *
	 * Core drops nested lines and returns only the rowid, which forces N+1
	 * round trips and leaves partial invoices behind on failure. This endpoint
	 * validates strictly, collects every error, and creates header plus lines
	 * inside one database transaction. The core business methods do the work,
	 * so core triggers like BILL_CREATE fire normally.
	 *
	 * An Idempotency-Key header makes the create safe to retry. The key is
	 * claimed through a unique index before any work starts, so a concurrent
	 * retry reads as 409 and a reused key with another payload reads as 422.
	 * A replayed request returns the stored response with the header
	 * X-Dolibridge-Idempotent-Replay set to true.
	 *
	 * @param array<string,mixed>|null $request_data Core header field names plus an optional lines array
	 * @return array<string,mixed> Full serialized invoice resource, money in integer minor units
	 *
	 * @url POST v1/invoices
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed, unknown field, or rejected line
	 * @throws RestException 401 Authentication required
	 * @throws RestException 403 Rights missing or thirdparty access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 */
	public function postInvoice($request_data = null)
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		$data = is_array($request_data) ? $request_data : array();

		// GETPOST reads request parameters only, so the header arrives through
		// $_SERVER like the core API reads DOLAPIKEY in api_access.
		$idempotencyKey = isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) ? trim((string) $_SERVER['HTTP_IDEMPOTENCY_KEY']) : '';

		$idempotency = null;
		$requestHash = '';
		$userId = (int) DolibarrApiAccess::$user->id;
		if ($idempotencyKey !== '') {
			$idempotency = new DolibridgeIdempotency($this->db);
			$requestHash = DolibridgeIdempotency::hashRequest($data);
			$decision = $idempotency->check($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_INVOICE, $userId, $requestHash);
			if ($decision['status'] === DolibridgeIdempotency::STATUS_MISMATCH) {
				throw new RestException(422, 'Idempotency key was already used with a different payload');
			}
			if ($decision['status'] === DolibridgeIdempotency::STATUS_CONCURRENT) {
				throw new RestException(409, 'Idempotency key is already being processed');
			}
			if ($decision['status'] === DolibridgeIdempotency::STATUS_REPLAY) {
				// The stored body is the exact resource the first request returned.
				header('X-Dolibridge-Idempotent-Replay: true');
				return json_decode((string) $decision['response_body'], true);
			}
		}

		try {
			$response = $this->createInvoice($data);
		} catch (\Throwable $e) {
			// A failed request releases the claim so a retry can run again.
			if ($idempotency !== null) {
				$idempotency->release($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_INVOICE, $userId);
			}
			throw $e;
		}

		if ($idempotency !== null) {
			// The store is best effort because the invoice already exists.
			// A store failure must not turn a created invoice into an error response.
			$idempotency->store($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_INVOICE, $userId, $requestHash, 201, (string) json_encode($response));
		}

		return $response;
	}

	/**
	 * Build and persist the invoice behind postInvoice.
	 *
	 * The idempotency wrapper owns the key lifecycle, so this method only
	 * validates and creates. Keeping the creation flow in its own method
	 * avoids wrapping every statement inside the retry handling.
	 *
	 * @param array<string,mixed> $data Boundary payload, already checked as an array
	 * @return array<string,mixed> Full serialized invoice resource
	 * @throws RestException When validation or creation fails
	 */
	private function createInvoice(array $data): array
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$input = new DolibridgeInvoiceInput();

		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			// One response lists every error so the consumer fixes the payload in a single iteration.
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}

		$socid = (int) $data['socid'];
		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch($socid) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.$socid.' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}

		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$invoice = new Facture($this->db);
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				// Trigger code filters on this mention to avoid sync loops, same as core create.
				$invoice->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue; // Already checked against the API user entity above.
			}
			if ($input->headerType($field) === DolibridgeInvoiceInput::TYPE_STRING) {
				// Core sanitization remains the reference for text fields.
				$value = $this->_checkValForAPI($field, $value, $invoice);
			}
			$invoice->$field = $value;
		}
		if (empty($data['date'])) {
			$invoice->date = dol_now();
		}

		// DoliDB counts nested begin() calls, so the core methods join this transaction
		// instead of committing early. Any failure below reaches our own rollback.
		$this->db->begin();

		$forceduedate = empty($data['date_lim_reglement']) ? 0 : (int) DolibridgeDateNormalizer::fromInput($data['date_lim_reglement']);
		$result = $invoice->create(DolibarrApiAccess::$user, 0, $forceduedate);
		if ($result < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error creating invoice', array_merge(array($invoice->error), $invoice->errors));
		}

		$lines = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : array();
		foreach ($lines as $index => $lineData) {
			$result = $this->addInvoiceLine($invoice, $input->normalizeLine($lineData));
			if ($result < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to insert line '.$index.'. '.$invoice->errorsToString());
			}
		}

		$this->db->commit();

		// Reload from the database so the response reflects what the lines actually computed.
		$invoice->fetch($invoice->id);
		$invoice->getLinesArray();

		return $this->serializer->serializeInvoice($invoice);
	}

	/**
	 * Add one validated line to a draft invoice.
	 *
	 * The argument order mirrors core postLine. The purchase price passes
	 * through explicitly because the core margin computation depends on global
	 * margin configuration, which would make the boundary unpredictable.
	 *
	 * @param Facture $invoice Draft invoice being built
	 * @param array<string,mixed> $line Normalized line values
	 * @return int Line id, or a negative value on failure
	 */
	private function addInvoiceLine(Facture $invoice, array $line): int
	{
		// Free text is sanitized before it reaches the database, like core postLine does.
		$desc = sanitizeVal(isset($line['desc']) ? (string) $line['desc'] : '', 'restricthtml');
		$label = sanitizeVal(isset($line['label']) ? (string) $line['label'] : '');
		$productType = isset($line['product_type']) ? (int) $line['product_type'] : 0;
		$fkParentLine = isset($line['fk_parent_line']) ? (int) $line['fk_parent_line'] : 0;
		if (($productType != 9 && empty($fkParentLine)) || $productType == 9) {
			$fkParentLine = 0; // Same reset as core postLine for child and title lines.
		}
		$subprice = isset($line['subprice']) ? $line['subprice'] : 0;

		$result = $invoice->addline(
			$desc,
			$subprice,
			isset($line['qty']) ? $line['qty'] : 0,
			isset($line['tva_tx']) ? $line['tva_tx'] : 0,
			isset($line['localtax1_tx']) ? $line['localtax1_tx'] : 0,
			isset($line['localtax2_tx']) ? $line['localtax2_tx'] : 0,
			isset($line['fk_product']) ? $line['fk_product'] : 0,
			isset($line['remise_percent']) ? $line['remise_percent'] : 0,
			isset($line['date_start']) ? $line['date_start'] : '',
			isset($line['date_end']) ? $line['date_end'] : '',
			isset($line['fk_code_ventilation']) ? $line['fk_code_ventilation'] : 0,
			isset($line['info_bits']) ? $line['info_bits'] : 0,
			isset($line['fk_remise_except']) ? $line['fk_remise_except'] : 0,
			isset($line['price_base_type']) ? $line['price_base_type'] : 'HT',
			$subprice, // Core postLine passes subprice as pu_ttc here too.
			$productType,
			isset($line['rang']) ? $line['rang'] : -1,
			isset($line['special_code']) ? $line['special_code'] : 0,
			isset($line['origin']) ? $line['origin'] : '',
			isset($line['origin_id']) ? $line['origin_id'] : 0,
			$fkParentLine,
			empty($line['fk_fournprice']) ? null : $line['fk_fournprice'],
			isset($line['pa_ht']) ? $line['pa_ht'] : 0,
			$label,
			isset($line['array_options']) ? $line['array_options'] : array(),
			isset($line['situation_percent']) ? $line['situation_percent'] : 100,
			isset($line['fk_prev_id']) ? $line['fk_prev_id'] : 0,
			isset($line['fk_unit']) ? $line['fk_unit'] : null,
			0,
			isset($line['ref_ext']) ? $line['ref_ext'] : ''
		);

		return $result;
	}

	/**
	 * Apply the lines include decision on one invoice.
	 *
	 * Facture::fetch loads the lines already, so an unrequested lines embed is
	 * dropped here instead of being sent.
	 *
	 * @param Facture           $invoice Invoice to complete
	 * @param array<int,string> $include Requested relationship names
	 * @return void
	 */
	private function applyInvoiceLinesInclude(Facture $invoice, array $include): void
	{
		if (in_array('lines', $include, true)) {
			// The guard covers versions where fetch would not load the lines.
			if (!isset($invoice->lines)) {
				$invoice->getLinesArray();
			}
		} else {
			unset($invoice->lines);
		}
	}

	/**
	 * Load thirdparties in one query, mapped by rowid.
	 *
	 * @param array<int,int> $socids Thirdparty rowids
	 * @return array<int,Societe> Map of socid to Societe instance
	 */
	private function fetchThirdpartiesBySocid(array $socids): array
	{
		$thirdparties = array();
		if (empty($socids)) {
			return $thirdparties;
		}

		$sql = 'SELECT rowid FROM '.$this->db->prefix().'societe';
		$sql .= ' WHERE rowid IN ('.implode(',', array_map('intval', $socids)).')';

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$thirdparty = new Societe($this->db);
				if ($thirdparty->fetch($obj->rowid) > 0) {
					$thirdparties[(int) $thirdparty->id] = $thirdparty;
				}
			}
			$this->db->free($resql);
		}

		return $thirdparties;
	}

	/**
	 * Load the contacts of one thirdparty.
	 *
	 * @param int $socid Thirdparty rowid
	 * @return array<int,Contact> Contact instances ordered by rowid
	 */
	private function fetchThirdpartyContacts(int $socid): array
	{
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';

		$sql = 'SELECT rowid FROM '.$this->db->prefix().'socpeople';
		$sql .= ' WHERE fk_soc = '.((int) $socid);
		$sql .= ' AND entity IN ('.getEntity('socpeople').')';
		$sql .= $this->db->order('rowid', 'ASC');

		$contacts = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$contact = new Contact($this->db);
				if ($contact->fetch($obj->rowid) > 0) {
					$contacts[] = $contact;
				}
			}
			$this->db->free($resql);
		}

		return $contacts;
	}

	/**
	 * Absolute URL of a list endpoint, used as the base of paging links.
	 *
	 * dol_buildpath type 2 prefixes the main URL root with protocol and host,
	 * so the links resolve from any consumer location.
	 *
	 * @param string $route Route inside the dolibridge root, like v1/invoices
	 * @return string Absolute URL without query string
	 */
	private function listBaseUrl(string $route): string
	{
		return dol_buildpath('api/index.php/dolibridge/'.$route, 2);
	}

	/**
	 * Read the current list query parameters for the paging URLs.
	 *
	 * A paging link that dropped the active filters would silently widen the
	 * list, so every sent parameter is carried over. Only sent parameters are
	 * kept, to keep the URLs short.
	 *
	 * @param array<int,string> $names Parameter names to preserve
	 * @return array<string,string> Map of name to raw value
	 */
	private function currentListParams(array $names): array
	{
		$params = array();
		foreach ($names as $name) {
			$value = GETPOST($name, 'nohtml');
			if ($value !== '' && $value !== null && !is_array($value)) {
				$params[$name] = $value;
			}
		}
		return $params;
	}
}
