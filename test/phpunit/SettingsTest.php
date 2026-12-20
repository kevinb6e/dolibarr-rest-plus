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

// The bootstrap is shared with other tickets, so this test loads its own subject.
// A missing require there must never break this suite.
require_once __DIR__.'/../../class/settings.class.php';

/**
 * Unit tests for DolibridgeSettings.
 *
 * No database. No Dolibarr. The parsing, sanitizing and schedule math are
 * pure functions, so every settings acceptance rule is checked here.
 */
final class SettingsTest extends TestCase
{
	public function testConstantNamesAndCodeDefaultsMatchSpec(): void
	{
		$this->assertSame('DOLIBRIDGE_CRON_FREQUENCY', DolibridgeSettings::CRON_FREQUENCY);
		$this->assertSame('DOLIBRIDGE_RETRY_SCHEDULE', DolibridgeSettings::RETRY_SCHEDULE);
		$this->assertSame('DOLIBRIDGE_TIMEOUT', DolibridgeSettings::TIMEOUT);
		$this->assertSame('DOLIBRIDGE_IDEMPOTENCY_TTL', DolibridgeSettings::IDEMPOTENCY_TTL);
		$this->assertSame('DOLIBRIDGE_SIGNATURE_TOLERANCE', DolibridgeSettings::SIGNATURE_TOLERANCE);

		$this->assertSame(5, DolibridgeSettings::DEFAULT_CRON_FREQUENCY);
		$this->assertSame(10, DolibridgeSettings::DEFAULT_TIMEOUT);
		$this->assertSame(86400, DolibridgeSettings::DEFAULT_IDEMPOTENCY_TTL);
		$this->assertSame(300, DolibridgeSettings::DEFAULT_SIGNATURE_TOLERANCE);
		$this->assertSame('300,1800,7200,28800,86400', DolibridgeSettings::DEFAULT_RETRY_SCHEDULE);
	}

	public function testDefaultRetryScheduleMatchesSpecString(): void
	{
		// The stored string and the runtime array must never drift apart.
		$this->assertSame(
			[300, 1800, 7200, 28800, 86400],
			DolibridgeSettings::defaultRetrySchedule()
		);
		$this->assertSame(
			DolibridgeSettings::defaultRetrySchedule(),
			DolibridgeSettings::parseRetrySchedule(DolibridgeSettings::DEFAULT_RETRY_SCHEDULE)
		);
	}

	public function testParseRetryScheduleKeepsPositiveIntegersOnly(): void
	{
		$this->assertSame(
			[300, 1800],
			DolibridgeSettings::parseRetrySchedule('300, abc, -5, 1.5, , 1800 ')
		);
		$this->assertSame([60], DolibridgeSettings::parseRetrySchedule('60'));
	}

	public function testParseRetryScheduleFallsBackToDefaultOnGarbage(): void
	{
		// A hand-edited constant must not stop deliveries, the code default takes over.
		$this->assertSame(DolibridgeSettings::defaultRetrySchedule(), DolibridgeSettings::parseRetrySchedule(''));
		$this->assertSame(DolibridgeSettings::defaultRetrySchedule(), DolibridgeSettings::parseRetrySchedule('abc,,-5,0'));
	}

	public function testSanitizeRetryScheduleInputNormalizesOrRejects(): void
	{
		$this->assertSame('300,1800', DolibridgeSettings::sanitizeRetryScheduleInput(' 300, 1800 '));
		$this->assertSame('60', DolibridgeSettings::sanitizeRetryScheduleInput('60'));
		// Admin input gets feedback instead of a silent fallback to the default.
		$this->assertNull(DolibridgeSettings::sanitizeRetryScheduleInput(''));
		$this->assertNull(DolibridgeSettings::sanitizeRetryScheduleInput('abc, -5'));
	}

	public function testDelayFromScheduleStartsAtSecondAttempt(): void
	{
		$schedule = [300, 1800];

		$this->assertSame(0, DolibridgeSettings::delayFromSchedule($schedule, 1));
		$this->assertSame(0, DolibridgeSettings::delayFromSchedule($schedule, 0));
		$this->assertSame(300, DolibridgeSettings::delayFromSchedule($schedule, 2));
		$this->assertSame(1800, DolibridgeSettings::delayFromSchedule($schedule, 3));
		// The last delay repeats, so a long outage keeps retrying at the same pace.
		$this->assertSame(1800, DolibridgeSettings::delayFromSchedule($schedule, 4));
		$this->assertSame(1800, DolibridgeSettings::delayFromSchedule($schedule, 99));
	}

	public function testDelayFromScheduleWithEmptyScheduleNeverWaits(): void
	{
		$this->assertSame(0, DolibridgeSettings::delayFromSchedule([], 1));
		$this->assertSame(0, DolibridgeSettings::delayFromSchedule([], 5));
	}

	public function testMaxAttemptsIsOneInitialAttemptPlusOnePerDelay(): void
	{
		$this->assertSame(6, DolibridgeSettings::maxAttemptsForSchedule(DolibridgeSettings::defaultRetrySchedule()));
		$this->assertSame(2, DolibridgeSettings::maxAttemptsForSchedule([300]));
		$this->assertSame(1, DolibridgeSettings::maxAttemptsForSchedule([]));
	}

	public function testSanitizeIntFallsBackBelowMinAndClampsAboveMax(): void
	{
		$this->assertSame(10, DolibridgeSettings::sanitizeInt(0, 10, 1));
		$this->assertSame(10, DolibridgeSettings::sanitizeInt(-3, 10, 1));
		$this->assertSame(25, DolibridgeSettings::sanitizeInt(25, 10, 1));
		$this->assertSame(300, DolibridgeSettings::sanitizeInt(999, 10, 1, 300));
		$this->assertSame(50, DolibridgeSettings::sanitizeInt(50, 10, 1, 300));
	}

	public function testSanitizeHelpersEnforceTheirOwnBounds(): void
	{
		$this->assertSame(5, DolibridgeSettings::sanitizeCronFrequency(0));
		$this->assertSame(15, DolibridgeSettings::sanitizeCronFrequency(15));
		$this->assertSame(1440, DolibridgeSettings::sanitizeCronFrequency(99999));

		$this->assertSame(10, DolibridgeSettings::sanitizeTimeout(0));
		$this->assertSame(30, DolibridgeSettings::sanitizeTimeout(30));
		$this->assertSame(300, DolibridgeSettings::sanitizeTimeout(999));

		$this->assertSame(86400, DolibridgeSettings::sanitizeIdempotencyTtl(0));
		$this->assertSame(86400, DolibridgeSettings::sanitizeIdempotencyTtl(30));
		$this->assertSame(3600, DolibridgeSettings::sanitizeIdempotencyTtl(3600));

		$this->assertSame(300, DolibridgeSettings::sanitizeSignatureTolerance(-1));
		$this->assertSame(0, DolibridgeSettings::sanitizeSignatureTolerance(0));
		$this->assertSame(500, DolibridgeSettings::sanitizeSignatureTolerance(500));
		$this->assertSame(86400, DolibridgeSettings::sanitizeSignatureTolerance(999999));
	}

	public function testGlobalReadsFallBackToCodeDefaultsWithoutConf(): void
	{
		// The unit suite runs without $conf, so the code defaults must apply there.
		$this->assertSame(0, DolibridgeSettings::globalInt('DOLIBRIDGE_TIMEOUT', 0));
		$this->assertSame(42, DolibridgeSettings::globalInt('DOLIBRIDGE_TIMEOUT', 42));
		$this->assertSame('fallback', DolibridgeSettings::globalString('DOLIBRIDGE_RETRY_SCHEDULE', 'fallback'));
	}
}
