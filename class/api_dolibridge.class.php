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
}
