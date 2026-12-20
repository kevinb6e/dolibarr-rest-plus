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
 * Unit tests for the receipt filename guard.
 */
final class ReceiptStoreTest extends TestCase
{
	public function testSafeFilenameSurvives(): void
	{
		$this->assertSame('receipt-2026_01.pdf', RestplusReceiptStore::sanitizeFilename('receipt-2026_01.pdf'));
	}

	public function testTraversalIsReducedToBasename(): void
	{
		$this->assertSame('passwd', RestplusReceiptStore::sanitizeFilename('../../etc/passwd'));
		$this->assertSame('evil.pdf', RestplusReceiptStore::sanitizeFilename('..\\..\\evil.pdf'));
	}

	public function testHiddenAndEmptyNamesAreRejected(): void
	{
		foreach (['', '...', '/'] as $name) {
			try {
				RestplusReceiptStore::sanitizeFilename($name);
				$this->fail('Expected RestException for '.$name);
			} catch (RestException $e) {
				$this->assertSame(400, $e->getCode());
			}
		}
	}
}
