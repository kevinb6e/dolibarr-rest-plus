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
 * Pure decision logic for the raw document download endpoint.
 *
 * The rules live here rather than inline in the API class so they run
 * under PHPUnit without a Dolibarr install. Every check mirrors the core
 * download endpoint, because consumers switch on identical behavior.
 * The class name carries the module prefix because Dolibarr loads module
 * code in the shared global namespace, where a generic name could collide.
 */
class RestplusDocumentDownload
{
	/**
	 * Reject empty required parameters with the core error messages.
	 *
	 * Core refuses an empty modulepart or original_file before any access
	 * check. Reusing the same messages keeps consumer error handling identical.
	 *
	 * @param string $modulepart   Name of module or area concerned by the file
	 * @param string $originalFile Relative path with filename, relative to modulepart
	 * @return void
	 * @throws RestException 400 When a required parameter is empty
	 */
	public static function assertRequiredParams(string $modulepart, string $originalFile): void
	{
		if ($modulepart === '') {
			throw new RestException(400, 'bad value for parameter modulepart');
		}
		if ($originalFile === '') {
			throw new RestException(400, 'bad value for parameter original_file');
		}
	}

	/**
	 * Normalize modulepart aliases the same way core does before access checks.
	 *
	 * Core serves task documents under the project_task area only. The agenda
	 * area is admin only in core, so other users are mapped to actions.
	 *
	 * @param string $modulepart Name of module or area concerned by the file
	 * @param bool   $isAdmin    Whether the current user is an administrator
	 * @return string Normalized modulepart
	 */
	public static function normalizeModulepart(string $modulepart, bool $isAdmin): string
	{
		if ($modulepart === 'task' || $modulepart === 'project_task') {
			return 'project_task';
		}
		if ($modulepart === 'agenda' && !$isAdmin) {
			return 'actions';
		}
		return $modulepart;
	}

	/**
	 * Join the optional subdir prefix ahead of the original file path.
	 *
	 * Core callers pass the full relative path and leave subdir empty, so the
	 * empty case returns the path unchanged. A non empty subdir prefixes the
	 * path for callers that split directory and filename into two parameters.
	 *
	 * @param string $originalFile Relative path with filename, relative to modulepart
	 * @param string $subdir       Optional directory prefix, relative to modulepart
	 * @return string Relative file path used for the access check
	 */
	public static function buildRelativeFile(string $originalFile, string $subdir = ''): string
	{
		$subdir = trim($subdir, '/');
		if ($subdir === '') {
			return $originalFile;
		}
		return $subdir.'/'.ltrim($originalFile, '/');
	}

	/**
	 * Refuse traversal sequences, pipes and angle brackets with a 403.
	 *
	 * The download endpoint runs this on the resolved path, after the secure
	 * access lookup, like core does. The build endpoint runs it on the raw
	 * relative path before the access check, because core strips the dot
	 * segments during that lookup: checking the resolved path only would
	 * make the traversal branch dead code.
	 *
	 * @param string $path Filesystem path or raw relative path of the requested document
	 * @return void
	 * @throws RestException 403 When the path carries a forbidden sequence
	 */
	public static function assertSafePath(string $path): void
	{
		if (preg_match('/\.\./', $path) || preg_match('/[<>|]/', $path)) {
			throw new RestException(403);
		}
	}

	/**
	 * Build the Content-Disposition value for an attachment download.
	 *
	 * The filename reaches a header line, so quotes, backslashes and line
	 * breaks are removed. A crafted name must not inject headers or break
	 * out of the quoted value.
	 *
	 * @param string $filename Base name of the downloaded file
	 * @return string Header value like attachment; filename="FA2026-0042.pdf"
	 */
	public static function buildContentDisposition(string $filename): string
	{
		$safe = str_replace(["\r", "\n", '"', '\\'], '', $filename);
		return 'attachment; filename="'.$safe.'"';
	}

	/**
	 * Check the object level access the way the running core does.
	 *
	 * Core added checkUserAccessToDocumentObject after 20.0, so the
	 * function does not exist on the oldest supported version. Core 20.0
	 * relies on dol_check_secure_access_document alone, and this helper
	 * mirrors that by answering true when the function is missing. The
	 * version difference stays isolated here instead of spreading
	 * through the API class.
	 *
	 * @param User   $user         Current user, untyped so the unit tests need no Dolibarr stub
	 * @param string $modulepart   Normalized modulepart
	 * @param string $relativefile Relative file path used for the access check
	 * @param string $mode         Access mode: read for downloads, write for generation
	 * @return bool True when the access is allowed
	 */
	public static function checkObjectAccess($user, string $modulepart, string $relativefile, string $mode = 'read'): bool
	{
		if (!function_exists('checkUserAccessToDocumentObject')) {
			return true;
		}
		return (bool) checkUserAccessToDocumentObject($user, $modulepart, $relativefile, $mode);
	}

	/**
	 * Resolve the business class that generates documents for a modulepart.
	 *
	 * Generation goes through the business layer (the object generateDocument
	 * method), never through the core API class, per the module invariant.
	 * The map mirrors the moduleparts the core builddoc endpoint supports,
	 * minus the ones whose documents are not ref-directory based (mrp,
	 * holiday, product, stock): those answer 403 like core answers for an
	 * unknown modulepart. Aliases are resolved here so the API class never
	 * carries a second copy of the list.
	 *
	 * @param string $modulepart Raw or normalized modulepart
	 * @return array{file: string, class: string, element: string, rights: array<int,string>}|null
	 *         Class file relative to DOL_DOCUMENT_ROOT, class name, element
	 *         name for access checks and the hasRight arguments, null when
	 *         generation is not available for this modulepart
	 */
	public static function generableDocumentClass(string $modulepart): ?array
	{
		$map = [
			'facture' => ['file' => '/compta/facture/class/facture.class.php', 'class' => 'Facture', 'element' => 'facture', 'rights' => ['facture', 'creer']],
			'invoice' => ['file' => '/compta/facture/class/facture.class.php', 'class' => 'Facture', 'element' => 'facture', 'rights' => ['facture', 'creer']],
			'facture_fournisseur' => ['file' => '/fourn/class/fournisseur.facture.class.php', 'class' => 'FactureFournisseur', 'element' => 'invoice_supplier', 'rights' => ['fournisseur', 'facture', 'creer']],
			'invoice_supplier' => ['file' => '/fourn/class/fournisseur.facture.class.php', 'class' => 'FactureFournisseur', 'element' => 'invoice_supplier', 'rights' => ['fournisseur', 'facture', 'creer']],
			'supplier_invoice' => ['file' => '/fourn/class/fournisseur.facture.class.php', 'class' => 'FactureFournisseur', 'element' => 'invoice_supplier', 'rights' => ['fournisseur', 'facture', 'creer']],
			'commande' => ['file' => '/commande/class/commande.class.php', 'class' => 'Commande', 'element' => 'commande', 'rights' => ['commande', 'creer']],
			'order' => ['file' => '/commande/class/commande.class.php', 'class' => 'Commande', 'element' => 'commande', 'rights' => ['commande', 'creer']],
			'propal' => ['file' => '/comm/propal/class/propal.class.php', 'class' => 'Propal', 'element' => 'propal', 'rights' => ['propal', 'creer']],
			'proposal' => ['file' => '/comm/propal/class/propal.class.php', 'class' => 'Propal', 'element' => 'propal', 'rights' => ['propal', 'creer']],
			'contrat' => ['file' => '/contrat/class/contrat.class.php', 'class' => 'Contrat', 'element' => 'contrat', 'rights' => ['contrat', 'creer']],
			'contract' => ['file' => '/contrat/class/contrat.class.php', 'class' => 'Contrat', 'element' => 'contrat', 'rights' => ['contrat', 'creer']],
			'expedition' => ['file' => '/expedition/class/expedition.class.php', 'class' => 'Expedition', 'element' => 'expedition', 'rights' => ['expedition', 'creer']],
			'shipment' => ['file' => '/expedition/class/expedition.class.php', 'class' => 'Expedition', 'element' => 'expedition', 'rights' => ['expedition', 'creer']],
			'expensereport' => ['file' => '/expensereport/class/expensereport.class.php', 'class' => 'ExpenseReport', 'element' => 'expensereport', 'rights' => ['expensereport', 'creer']],
			'fichinter' => ['file' => '/fichinter/class/fichinter.class.php', 'class' => 'Fichinter', 'element' => 'fichinter', 'rights' => ['fichinter', 'creer']],
			'ficheinter' => ['file' => '/fichinter/class/fichinter.class.php', 'class' => 'Fichinter', 'element' => 'fichinter', 'rights' => ['fichinter', 'creer']],
			'intervention' => ['file' => '/fichinter/class/fichinter.class.php', 'class' => 'Fichinter', 'element' => 'fichinter', 'rights' => ['fichinter', 'creer']],
		];
		return $map[$modulepart] ?? null;
	}
}
