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
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DolibridgeDocumentDownload.
 *
 * No database. No Dolibarr. The class under test holds the pure decision
 * logic of the raw download endpoint, so every rule the endpoint applies
 * before touching the filesystem is verified here.
 */
final class DocumentDownloadTest extends TestCase
{
	public function testEmptyModulepartIsRejectedWith400(): void
	{
		try {
			DolibridgeDocumentDownload::assertRequiredParams('', 'FA2026-0042/FA2026-0042.pdf');
			$this->fail('An empty modulepart must throw');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertSame('bad value for parameter modulepart', $e->getMessage());
		}
	}

	public function testEmptyOriginalFileIsRejectedWith400(): void
	{
		try {
			DolibridgeDocumentDownload::assertRequiredParams('facture', '');
			$this->fail('An empty original_file must throw');
		} catch (RestException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertSame('bad value for parameter original_file', $e->getMessage());
		}
	}

	public function testValidParamsPassRequiredCheck(): void
	{
		DolibridgeDocumentDownload::assertRequiredParams('facture', 'FA2026-0042/FA2026-0042.pdf');
		$this->addToAssertionCount(1);
	}

	public function testTaskAliasNormalizesToProjectTask(): void
	{
		// Core serves task documents under the project_task area only.
		$this->assertSame('project_task', DolibridgeDocumentDownload::normalizeModulepart('task', false));
		$this->assertSame('project_task', DolibridgeDocumentDownload::normalizeModulepart('project_task', false));
	}

	public function testAgendaMapsToActionsForNonAdmin(): void
	{
		// The agenda area is admin only in core, so other users read actions instead.
		$this->assertSame('actions', DolibridgeDocumentDownload::normalizeModulepart('agenda', false));
		$this->assertSame('agenda', DolibridgeDocumentDownload::normalizeModulepart('agenda', true));
	}

	public function testOtherModulepartsPassThroughUnchanged(): void
	{
		$this->assertSame('facture', DolibridgeDocumentDownload::normalizeModulepart('facture', false));
		$this->assertSame('supplier_invoice', DolibridgeDocumentDownload::normalizeModulepart('supplier_invoice', true));
	}

	public function testRelativeFileWithoutSubdirIsUnchanged(): void
	{
		// Core callers pass the full relative path and leave subdir empty.
		$this->assertSame(
			'FA2026-0042/FA2026-0042.pdf',
			DolibridgeDocumentDownload::buildRelativeFile('FA2026-0042/FA2026-0042.pdf', '')
		);
	}

	public function testSubdirPrefixesTheOriginalFile(): void
	{
		$this->assertSame(
			'tmp/FA2026-0042.pdf',
			DolibridgeDocumentDownload::buildRelativeFile('FA2026-0042.pdf', 'tmp')
		);
	}

	public function testSubdirJoiningNormalizesSlashes(): void
	{
		// Double slashes would reach the filesystem path unresolved on some systems.
		$this->assertSame(
			'tmp/FA2026-0042.pdf',
			DolibridgeDocumentDownload::buildRelativeFile('/FA2026-0042.pdf', '/tmp/')
		);
	}

	public function testPathTraversalIsRejectedWith403(): void
	{
		// Core refuses any resolved path containing a dot dot sequence.
		foreach (['../secret.pdf', 'a/../../b.pdf', 'a..b/..', '..'] as $path) {
			try {
				DolibridgeDocumentDownload::assertSafePath($path);
				$this->fail('Path '.$path.' must throw');
			} catch (RestException $e) {
				$this->assertSame(403, $e->getCode(), 'Path '.$path);
			}
		}
	}

	public function testPipeAndAngleBracketsAreRejectedWith403(): void
	{
		// Pipes and brackets are refused because they feed shell and HTML contexts downstream.
		foreach (['a|b.pdf', 'a<b.pdf', 'a>b.pdf'] as $path) {
			try {
				DolibridgeDocumentDownload::assertSafePath($path);
				$this->fail('Path '.$path.' must throw');
			} catch (RestException $e) {
				$this->assertSame(403, $e->getCode(), 'Path '.$path);
			}
		}
	}

	public function testLegitimatePathsPassSafetyCheck(): void
	{
		foreach ([
			'/var/lib/dolibarr/documents/facture/FA2026-0042/FA2026-0042.pdf',
			'FA2026-0042/FA2026-0042.pdf',
			'my file (copy).pdf',
		] as $path) {
			DolibridgeDocumentDownload::assertSafePath($path);
		}
		$this->addToAssertionCount(1);
	}

	public function testContentDispositionIsAnAttachmentWithQuotedFilename(): void
	{
		$this->assertSame(
			'attachment; filename="FA2026-0042.pdf"',
			DolibridgeDocumentDownload::buildContentDisposition('FA2026-0042.pdf')
		);
	}

	public function testContentDispositionNeutralizesHeaderInjection(): void
	{
		// A filename reaches a header line, so quotes, backslashes and line
		// breaks must never survive into the value.
		$this->assertSame(
			'attachment; filename="FA2026X-Evil: 1.pdf"',
			DolibridgeDocumentDownload::buildContentDisposition("FA\"2026\r\nX-Evil: 1\\.pdf")
		);
	}

	public function testObjectAccessIsAllowedWhenCoreFunctionIsMissing(): void
	{
		// The unit environment has no Dolibarr, so
		// checkUserAccessToDocumentObject does not exist here. That is the
		// Dolibarr 20.0 situation, where the helper must answer true.
		$this->assertFalse(function_exists('checkUserAccessToDocumentObject'));
		$user = new \stdClass();
		$this->assertTrue(DolibridgeDocumentDownload::checkObjectAccess($user, 'mycompany', 'ci-fixture.txt'));
	}
}
