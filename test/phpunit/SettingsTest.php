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
 * Unit tests for RestplusSettings.
 *
 * No database. No Dolibarr. The parsing, sanitizing and schedule math are
 * pure functions, so every settings acceptance rule is checked here.
 */
final class SettingsTest extends TestCase
{
	public function testConstantNamesAndCodeDefaultsMatchSpec(): void
	{
		$this->assertSame('RESTPLUS_CRON_FREQUENCY', RestplusSettings::CRON_FREQUENCY);
		$this->assertSame('RESTPLUS_RETRY_SCHEDULE', RestplusSettings::RETRY_SCHEDULE);
		$this->assertSame('RESTPLUS_TIMEOUT', RestplusSettings::TIMEOUT);
		$this->assertSame('RESTPLUS_IDEMPOTENCY_TTL', RestplusSettings::IDEMPOTENCY_TTL);
		$this->assertSame('RESTPLUS_SIGNATURE_TOLERANCE', RestplusSettings::SIGNATURE_TOLERANCE);

		$this->assertSame(5, RestplusSettings::DEFAULT_CRON_FREQUENCY);
		$this->assertSame(10, RestplusSettings::DEFAULT_TIMEOUT);
		$this->assertSame(86400, RestplusSettings::DEFAULT_IDEMPOTENCY_TTL);
		$this->assertSame(300, RestplusSettings::DEFAULT_SIGNATURE_TOLERANCE);
		$this->assertSame('300,1800,7200,28800,86400', RestplusSettings::DEFAULT_RETRY_SCHEDULE);
	}

	public function testDefaultRetryScheduleMatchesSpecString(): void
	{
		// The stored string and the runtime array must never drift apart.
		$this->assertSame(
			[300, 1800, 7200, 28800, 86400],
			RestplusSettings::defaultRetrySchedule()
		);
		$this->assertSame(
			RestplusSettings::defaultRetrySchedule(),
			RestplusSettings::parseRetrySchedule(RestplusSettings::DEFAULT_RETRY_SCHEDULE)
		);
	}

	public function testParseRetryScheduleKeepsPositiveIntegersOnly(): void
	{
		$this->assertSame(
			[300, 1800],
			RestplusSettings::parseRetrySchedule('300, abc, -5, 1.5, , 1800 ')
		);
		$this->assertSame([60], RestplusSettings::parseRetrySchedule('60'));
	}

	public function testParseRetryScheduleFallsBackToDefaultOnGarbage(): void
	{
		// A hand-edited constant must not stop deliveries, the code default takes over.
		$this->assertSame(RestplusSettings::defaultRetrySchedule(), RestplusSettings::parseRetrySchedule(''));
		$this->assertSame(RestplusSettings::defaultRetrySchedule(), RestplusSettings::parseRetrySchedule('abc,,-5,0'));
	}

	public function testSanitizeRetryScheduleInputNormalizesOrRejects(): void
	{
		$this->assertSame('300,1800', RestplusSettings::sanitizeRetryScheduleInput(' 300, 1800 '));
		$this->assertSame('60', RestplusSettings::sanitizeRetryScheduleInput('60'));
		// Admin input gets feedback instead of a silent fallback to the default.
		$this->assertNull(RestplusSettings::sanitizeRetryScheduleInput(''));
		$this->assertNull(RestplusSettings::sanitizeRetryScheduleInput('abc, -5'));
	}

	public function testDelayFromScheduleStartsAtSecondAttempt(): void
	{
		$schedule = [300, 1800];

		$this->assertSame(0, RestplusSettings::delayFromSchedule($schedule, 1));
		$this->assertSame(0, RestplusSettings::delayFromSchedule($schedule, 0));
		$this->assertSame(300, RestplusSettings::delayFromSchedule($schedule, 2));
		$this->assertSame(1800, RestplusSettings::delayFromSchedule($schedule, 3));
		// The last delay repeats, so a long outage keeps retrying at the same pace.
		$this->assertSame(1800, RestplusSettings::delayFromSchedule($schedule, 4));
		$this->assertSame(1800, RestplusSettings::delayFromSchedule($schedule, 99));
	}

	public function testDelayFromScheduleWithEmptyScheduleNeverWaits(): void
	{
		$this->assertSame(0, RestplusSettings::delayFromSchedule([], 1));
		$this->assertSame(0, RestplusSettings::delayFromSchedule([], 5));
	}

	public function testMaxAttemptsIsOneInitialAttemptPlusOnePerDelay(): void
	{
		$this->assertSame(6, RestplusSettings::maxAttemptsForSchedule(RestplusSettings::defaultRetrySchedule()));
		$this->assertSame(2, RestplusSettings::maxAttemptsForSchedule([300]));
		$this->assertSame(1, RestplusSettings::maxAttemptsForSchedule([]));
	}

	public function testSanitizeIntFallsBackBelowMinAndClampsAboveMax(): void
	{
		$this->assertSame(10, RestplusSettings::sanitizeInt(0, 10, 1));
		$this->assertSame(10, RestplusSettings::sanitizeInt(-3, 10, 1));
		$this->assertSame(25, RestplusSettings::sanitizeInt(25, 10, 1));
		$this->assertSame(300, RestplusSettings::sanitizeInt(999, 10, 1, 300));
		$this->assertSame(50, RestplusSettings::sanitizeInt(50, 10, 1, 300));
	}

	public function testSanitizeHelpersEnforceTheirOwnBounds(): void
	{
		$this->assertSame(5, RestplusSettings::sanitizeCronFrequency(0));
		$this->assertSame(15, RestplusSettings::sanitizeCronFrequency(15));
		$this->assertSame(1440, RestplusSettings::sanitizeCronFrequency(99999));

		$this->assertSame(10, RestplusSettings::sanitizeTimeout(0));
		$this->assertSame(30, RestplusSettings::sanitizeTimeout(30));
		$this->assertSame(300, RestplusSettings::sanitizeTimeout(999));

		$this->assertSame(86400, RestplusSettings::sanitizeIdempotencyTtl(0));
		$this->assertSame(86400, RestplusSettings::sanitizeIdempotencyTtl(30));
		$this->assertSame(3600, RestplusSettings::sanitizeIdempotencyTtl(3600));

		$this->assertSame(300, RestplusSettings::sanitizeSignatureTolerance(-1));
		$this->assertSame(0, RestplusSettings::sanitizeSignatureTolerance(0));
		$this->assertSame(500, RestplusSettings::sanitizeSignatureTolerance(500));
		$this->assertSame(86400, RestplusSettings::sanitizeSignatureTolerance(999999));
	}

	public function testParseRetryScheduleClampsDelaysToThirtyDays(): void
	{
		// An unbounded delay would park a delivery for years, 30 days is the ceiling.
		$this->assertSame(array(300, 2592000), RestplusSettings::parseRetrySchedule('300,999999999'));
		$this->assertSame('2592000', RestplusSettings::sanitizeRetryScheduleInput('999999999'));
		$this->assertSame(2592000, RestplusSettings::MAX_RETRY_DELAY);
	}

	public function testApplyCronFrequencyRejectsAMissingDatabase(): void
	{
		$settings = new RestplusSettings(null);

		$this->expectException(RuntimeException::class);
		$settings->applyCronFrequency(5, 1);
	}

	public function testApplyCronFrequencyRequiresExactlyOneUpdatedRow(): void
	{
		// Zero rows means the cron row is missing, a silent success would leave the old frequency running.
		$db = new FakeDoliDB();
		$db->affectedRows = 0;
		$settings = new RestplusSettings($db);

		$this->expectException(RuntimeException::class);
		$settings->applyCronFrequency(5, 1);
	}

	public function testApplyCronFrequencyUpdatesTheModuleCronRow(): void
	{
		$db = new FakeDoliDB();
		$db->affectedRows = 1;
		$settings = new RestplusSettings($db);

		$settings->applyCronFrequency(5, 1);

		$sql = (string) end($db->queries);
		$this->assertStringContainsString('frequency = 5', $sql);
		$this->assertStringContainsString("WHERE classname LIKE '%restplus%deliveryworker%'", $sql);
		$this->assertStringContainsString('AND entity = 1', $sql);
	}

	public function testGlobalReadsFallBackToCodeDefaultsWithoutConf(): void
	{
		// The unit suite runs without $conf, so the code defaults must apply there.
		$this->assertSame(0, RestplusSettings::globalInt('RESTPLUS_TIMEOUT', 0));
		$this->assertSame(42, RestplusSettings::globalInt('RESTPLUS_TIMEOUT', 42));
		$this->assertSame('fallback', RestplusSettings::globalString('RESTPLUS_RETRY_SCHEDULE', 'fallback'));
	}
}
