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
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the document build decisions of RestplusDocumentDownload.
 *
 * No database. No Dolibarr. The ref-directory class map feeds the build
 * endpoint, so every supported alias and every refusal is pinned here.
 */
final class DocumentBuildTest extends TestCase
{
	public function testInvoiceAliasesResolveToFacture(): void
	{
		foreach (['facture', 'invoice'] as $alias) {
			$map = RestplusDocumentDownload::refDirectoryDocumentClass($alias);
			$this->assertNotNull($map, 'Alias '.$alias);
			$this->assertSame('Facture', $map['class']);
			$this->assertSame('facture', $map['element']);
			$this->assertSame(['facture', 'creer'], $map['write_rights']);
			$this->assertStringContainsString('facture.class.php', $map['file']);
		}
	}

	public function testOrderAndProposalAliasesResolve(): void
	{
		$this->assertSame('Commande', RestplusDocumentDownload::refDirectoryDocumentClass('order')['class']);
		$this->assertSame('Commande', RestplusDocumentDownload::refDirectoryDocumentClass('commande')['class']);
		$this->assertSame('Propal', RestplusDocumentDownload::refDirectoryDocumentClass('proposal')['class']);
		$this->assertSame('Propal', RestplusDocumentDownload::refDirectoryDocumentClass('propal')['class']);
	}

	public function testSupplierInvoiceAliasCarriesItsOwnRights(): void
	{
		$map = RestplusDocumentDownload::refDirectoryDocumentClass('supplier_invoice');
		$this->assertNotNull($map);
		$this->assertSame('FactureFournisseur', $map['class']);
		$this->assertSame(['fournisseur', 'facture', 'creer'], $map['write_rights']);
	}

	public function testUnsupportedModulepartsAreRefused(): void
	{
		foreach (['mrp', 'holiday', 'product', 'stock', 'societe', 'mycompany', ''] as $modulepart) {
			$this->assertNull(RestplusDocumentDownload::refDirectoryDocumentClass($modulepart), 'Modulepart '.$modulepart);
		}
	}

	public function testTraversalOnRawRelativePathIsRefused(): void
	{
		// The build endpoint checks the raw relative path, before the core
		// access lookup strips the dot segments.
		foreach (['../secret.pdf', 'FA2412-0001/../../secret.pdf', 'FA2412-0001/..'] as $path) {
			try {
				RestplusDocumentDownload::assertSafePath($path);
				$this->fail('Expected RestException for '.$path);
			} catch (RestException $e) {
				$this->assertSame(403, $e->getCode());
			}
		}
	}

	public function testPipesAndAngleBracketsAreRefused(): void
	{
		foreach (['a|b.pdf', 'a<b.pdf', 'a>b.pdf'] as $path) {
			try {
				RestplusDocumentDownload::assertSafePath($path);
				$this->fail('Expected RestException for '.$path);
			} catch (RestException $e) {
				$this->assertSame(403, $e->getCode());
			}
		}
	}

	public function testCleanRelativePathPasses(): void
	{
		RestplusDocumentDownload::assertSafePath('FA2412-0001/FA2412-0001.pdf');
		$this->addToAssertionCount(1);
	}
}
