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
require_once __DIR__.'/documentdownload.class.php';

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
}
