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

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DolibridgeDateNormalizer.
 *
 * No database. No Dolibarr. The class under test is pure logic.
 * Epoch expectations use gmmktime so they stay valid in any default timezone.
 */
final class DateNormalizerTest extends TestCase
{
	private string $previousTimezone;

	protected function setUp(): void
	{
		$this->previousTimezone = date_default_timezone_get();
	}

	protected function tearDown(): void
	{
		date_default_timezone_set($this->previousTimezone);
	}

	public function testFromInputAcceptsEpochInt(): void
	{
		$this->assertSame(1797777000, DolibridgeDateNormalizer::fromInput(1797777000));
		$this->assertSame(0, DolibridgeDateNormalizer::fromInput(0));
		$this->assertSame(-1, DolibridgeDateNormalizer::fromInput(-1));
	}

	public function testFromInputAcceptsNumericString(): void
	{
		$this->assertSame(1797777000, DolibridgeDateNormalizer::fromInput('1797777000'));
	}

	public function testFromInputReadsDolibarrDatetimeAsUtc(): void
	{
		// A naive datetime carries no zone. Reading it in the server timezone would shift the instant.
		date_default_timezone_set('America/New_York');
		$expected = gmmktime(14, 30, 0, 12, 20, 2026);
		$this->assertSame($expected, DolibridgeDateNormalizer::fromInput('2026-12-20 14:30:00'));
		$this->assertSame($expected, DolibridgeDateNormalizer::fromInput('2026-12-20T14:30:00'));
	}

	public function testFromInputAcceptsIso8601Utc(): void
	{
		$expected = gmmktime(14, 30, 0, 12, 20, 2026);
		$this->assertSame($expected, DolibridgeDateNormalizer::fromInput('2026-12-20T14:30:00Z'));
		$this->assertSame($expected, DolibridgeDateNormalizer::fromInput('2026-12-20T14:30:00+00:00'));
	}

	public function testFromInputConvertsIso8601OffsetToUtcInstant(): void
	{
		$expected = gmmktime(14, 30, 0, 12, 20, 2026);
		$this->assertSame($expected, DolibridgeDateNormalizer::fromInput('2026-12-20T15:30:00+01:00'));
		$this->assertSame($expected, DolibridgeDateNormalizer::fromInput('2026-12-20T09:30:00-05:00'));
	}

	public function testFromInputAcceptsDateOnly(): void
	{
		$expected = gmmktime(0, 0, 0, 12, 20, 2026);
		$this->assertSame($expected, DolibridgeDateNormalizer::fromInput('2026-12-20'));
	}

	public function testFromInputRejectsUnparseableValues(): void
	{
		$this->assertNull(DolibridgeDateNormalizer::fromInput('not a date'));
		$this->assertNull(DolibridgeDateNormalizer::fromInput('12/20/2026'));
		$this->assertNull(DolibridgeDateNormalizer::fromInput('2026-13-01'));
		$this->assertNull(DolibridgeDateNormalizer::fromInput('2026-12-20 25:00:00'));
		$this->assertNull(DolibridgeDateNormalizer::fromInput('2026-12-20T14:30:00+25:00'));
		$this->assertNull(DolibridgeDateNormalizer::fromInput([2026, 12, 20]));
		$this->assertNull(DolibridgeDateNormalizer::fromInput(true));
	}

	public function testFromInputRejectsOverflowDates(): void
	{
		// The PHP date constructor rolls 2026-02-30 over to March silently. Silent rollover corrupts instants.
		$this->assertNull(DolibridgeDateNormalizer::fromInput('2026-02-30'));
		$this->assertNull(DolibridgeDateNormalizer::fromInput('2026-02-30 10:00:00'));
		$this->assertNull(DolibridgeDateNormalizer::fromInput('2026-02-30T10:00:00Z'));
	}

	public function testFromInputRejectsEmptyValues(): void
	{
		$this->assertNull(DolibridgeDateNormalizer::fromInput(null));
		$this->assertNull(DolibridgeDateNormalizer::fromInput(''));
		$this->assertNull(DolibridgeDateNormalizer::fromInput('   '));
	}

	public function testToIso8601FromEpoch(): void
	{
		$this->assertSame('1970-01-01T00:00:00Z', DolibridgeDateNormalizer::toIso8601(0));
		$this->assertSame('2026-12-20T14:30:00Z', DolibridgeDateNormalizer::toIso8601(1797777000));
		$this->assertSame('2026-12-20T14:30:00Z', DolibridgeDateNormalizer::toIso8601('1797777000'));
	}

	public function testToIso8601FromDolibarrDatetimeIsUtc(): void
	{
		// Output must not depend on the server timezone. Consumers compare instants across servers.
		date_default_timezone_set('America/New_York');
		$this->assertSame('2026-12-20T14:30:00Z', DolibridgeDateNormalizer::toIso8601('2026-12-20 14:30:00'));
	}

	public function testToIso8601NormalizesOffsetsToUtc(): void
	{
		$this->assertSame('2026-12-20T14:30:00Z', DolibridgeDateNormalizer::toIso8601('2026-12-20T15:30:00+01:00'));
		$this->assertSame('2026-12-20T14:30:00Z', DolibridgeDateNormalizer::toIso8601('2026-12-20T09:30:00-05:00'));
	}

	public function testToIso8601RejectsUnparseableValues(): void
	{
		$this->assertNull(DolibridgeDateNormalizer::toIso8601('garbage'));
		$this->assertNull(DolibridgeDateNormalizer::toIso8601('2026-02-30'));
		$this->assertNull(DolibridgeDateNormalizer::toIso8601(null));
		$this->assertNull(DolibridgeDateNormalizer::toIso8601(''));
	}

	public function testRoundTripKeepsTheInstant(): void
	{
		$epoch = gmmktime(14, 30, 0, 12, 20, 2026);
		$iso = DolibridgeDateNormalizer::toIso8601('2026-12-20 14:30:00');
		$this->assertSame('2026-12-20T14:30:00Z', $iso);
		$this->assertSame($epoch, DolibridgeDateNormalizer::fromInput($iso));
	}
}
