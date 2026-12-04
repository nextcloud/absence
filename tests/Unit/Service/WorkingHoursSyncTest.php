<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\WorkingHoursSync;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/**
 * The days of someone's working hours follow their contract (§10.1), and the
 * times they chose stay. Robin works 08:00 to 12:00 and 13:00 to 17:00 from
 * Monday to Thursday, and 08:00 to 12:00 on Friday, as the Availability
 * settings write it: one AVAILABLE per distinct time range.
 */
class WorkingHoursSyncTest extends TestCase {
	private const ROBIN = <<<ICS
BEGIN:VCALENDAR
PRODID:Nextcloud DAV app
BEGIN:VTIMEZONE
TZID:Europe/Berlin
END:VTIMEZONE
BEGIN:VAVAILABILITY
BEGIN:AVAILABLE
DTSTART;TZID=Europe/Berlin:20261204T080000
DTEND;TZID=Europe/Berlin:20261204T120000
UID:morning
RRULE:FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR
END:AVAILABLE
BEGIN:AVAILABLE
DTSTART;TZID=Europe/Berlin:20261204T130000
DTEND;TZID=Europe/Berlin:20261204T170000
UID:afternoon
RRULE:FREQ=WEEKLY;BYDAY=MO,TU,WE,TH
END:AVAILABLE
END:VAVAILABILITY
END:VCALENDAR
ICS;

	public function testADayOffIsSwitchedOffAndTheTimesStay(): void {
		$value = WorkingHoursSync::withDays(self::ROBIN, ['MO', 'TU', 'TH', 'FR'], 'UTC', '2026-12-07');
		$result = $this->slots($value);

		self::assertStringNotContainsString("\r", $value, 'the Availability settings fail on a CR');

		self::assertSame([
			'morning' => ['080000', '120000', ['MO', 'TU', 'TH', 'FR']],
			'afternoon' => ['130000', '170000', ['MO', 'TU', 'TH']],
		], $result);
	}

	public function testADayWithoutAnyTimeLeftLosesItsRange(): void {
		$result = $this->slots(WorkingHoursSync::withDays(self::ROBIN, ['FR'], 'UTC', '2026-12-07'));

		self::assertSame(['morning' => ['080000', '120000', ['FR']]], $result);
	}

	public function testADaySwitchedOnGetsTheTimesOfTheFirstWorkingDay(): void {
		$result = $this->slots(WorkingHoursSync::withDays(self::ROBIN, ['MO', 'TU', 'SA'], 'UTC', '2026-12-07'));

		self::assertSame([
			'morning' => ['080000', '120000', ['MO', 'TU', 'SA']],
			'afternoon' => ['130000', '170000', ['MO', 'TU', 'SA']],
		], $result);
	}

	public function testNoTimeLeftAtAllStartsFromNineToFiveInTheirZone(): void {
		$value = WorkingHoursSync::withDays(self::ROBIN, ['SA'], 'UTC', '2026-12-07');

		$calendar = Reader::read($value);
		$available = $calendar->VAVAILABILITY->select('AVAILABLE');
		self::assertCount(1, $available);
		$slot = reset($available);
		self::assertSame('Europe/Berlin', (string)$slot->DTSTART['TZID'], 'the zone of their working hours');
		self::assertSame('20261207T090000', (string)$slot->DTSTART);
		self::assertSame('20261207T170000', (string)$slot->DTEND);
		self::assertSame(['SA'], (array)$slot->RRULE->getParts()['BYDAY']);
	}

	/**
	 * @return array<string, array{string, string, list<string>}> uid => start, end, days
	 */
	private function slots(string $value): array {
		$slots = [];
		foreach (Reader::read($value)->VAVAILABILITY->select('AVAILABLE') as $available) {
			$slots[(string)$available->UID] = [
				substr((string)$available->DTSTART, -6),
				substr((string)$available->DTEND, -6),
				array_values((array)$available->RRULE->getParts()['BYDAY']),
			];
		}
		return $slots;
	}
}
