<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\PersonalDefaultsService;
use OCA\Absence\Service\WorkingDayCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WorkingDayCounterTest extends TestCase {
	/**
	 * @param ?list<int> $contract
	 */
	private function counter(?array $contract, string $availability = '1,2,3,4,5'): WorkingDayCounter {
		$employees = $this->createMock(EmployeeService::class);
		$employees->method('weekdaysOn')->willReturn($contract);
		$defaults = $this->createMock(PersonalDefaultsService::class);
		$defaults->method('resolve')->willReturn(['workWeekdays' => $availability, 'holidayCountry' => '', 'holidayRegion' => '', 'sickAsOutOfOffice' => false]);
		$holidays = $this->createMock(HolidayService::class);
		// Tuesday 8 December 2026 is a public holiday for this person
		$holidays->method('forPeople')->willReturn(['emp' => [['date' => '2026-12-08', 'label' => 'Holiday']]]);
		return new WorkingDayCounter($employees, $defaults, $holidays);
	}

	/** @return array<string, array{?list<int>, string, string, int}> */
	public static function ranges(): array {
		return [
			'a working week with a holiday' => [null, '2026-12-07', '2026-12-13', 4],
			'one day' => [null, '2026-12-07', '2026-12-07', 1],
			'a weekend' => [null, '2026-12-12', '2026-12-13', 0],
			'the contract wins over the availability' => [[1, 2, 3, 4], '2026-12-07', '2026-12-13', 3],
			'an end before the start' => [null, '2026-12-09', '2026-12-07', 0],
		];
	}

	/**
	 * @param ?list<int> $contract
	 */
	#[DataProvider('ranges')]
	public function testCountsTheWorkingDaysOfThePerson(?array $contract, string $start, string $end, int $expected): void {
		self::assertSame($expected, $this->counter($contract)->count('emp', $start, $end));
	}

	public function testListsTheWorkingDaysInOrder(): void {
		self::assertSame(['2026-12-07', '2026-12-09', '2026-12-10', '2026-12-11'], $this->counter(null)->days('emp', '2026-12-07', '2026-12-13'));
	}
}
