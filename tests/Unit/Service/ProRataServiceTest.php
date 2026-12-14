<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\ProRataService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProRataServiceTest extends TestCase {
	private const MON_TO_THU = [1, 2, 3, 4];
	private const MON_TO_FRI = [1, 2, 3, 4, 5];

	/**
	 * @return array<string, array{array{start: ?string, end: ?string, periods: list<array{from: string, weekdays: list<int>, percent: ?int}>}, float, int, float}>
	 */
	public static function contracts(): array {
		$period = static fn (string $from, array $weekdays): array => ['from' => $from, 'weekdays' => $weekdays, 'percent' => null];
		return [
			'no contract data: the full default' => [['start' => null, 'end' => null, 'periods' => []], 28.0, 12, 5.0],
			'started in an earlier year' => [['start' => '2020-03-01', 'end' => null, 'periods' => []], 28.0, 12, 5.0],
			// May to December: 28 × 8 / 12 = 18.67
			'starts on the 15th: the month counts' => [['start' => '2026-05-15', 'end' => null, 'periods' => []], 19.0, 8, 5.0],
			// June to December: 28 × 7 / 12 = 16.33
			'starts on the 16th: the month does not' => [['start' => '2026-05-16', 'end' => null, 'periods' => []], 17.0, 7, 5.0],
			// January to September: 28 × 9 / 12 = 21
			'leaves on the 15th: the month counts' => [['start' => null, 'end' => '2026-09-15', 'periods' => []], 21.0, 9, 5.0],
			'leaves on the 14th: the month does not' => [['start' => null, 'end' => '2026-09-14', 'periods' => []], 19.0, 8, 5.0],
			// 28 × 4 / 5 = 22.4
			'four days a week all year' => [['start' => null, 'end' => null, 'periods' => [$period('2025-01-01', self::MON_TO_THU)]], 23.0, 12, 4.0],
			// 6 months at 5 days, 6 at 4: 28 × (30 + 24) / 60 = 25.2
			'part time from July, periods in any order' => [['start' => null, 'end' => null, 'periods' => [$period('2026-07-01', self::MON_TO_THU), $period('2024-01-01', self::MON_TO_FRI)]], 26.0, 12, 4.5],
			'six days a week count as five' => [['start' => null, 'end' => null, 'periods' => [$period('2025-01-01', [1, 2, 3, 4, 5, 6])]], 28.0, 12, 5.0],
			'not employed in the year' => [['start' => '2027-01-01', 'end' => null, 'periods' => []], 0.0, 0, 0.0],
		];
	}

	/**
	 * @param array{start: ?string, end: ?string, periods: list<array{from: string, weekdays: list<int>, percent: ?int}>} $contract
	 */
	#[DataProvider('contracts')]
	public function testTheDefaultForTheMonthsEmployedAndTheDaysWorked(array $contract, float $days, int $months, float $daysPerWeek): void {
		self::assertSame(
			['days' => $days, 'fullDays' => 28.0, 'months' => $months, 'daysPerWeek' => $daysPerWeek],
			ProRataService::compute(28.0, 2026, $contract),
		);
	}

	public function testAHalfDayIsRoundedUpToAWholeDay(): void {
		// 30 × 7 / 12 = 17.5
		self::assertSame(18.0, ProRataService::compute(30.0, 2026, ['start' => '2026-06-01', 'end' => null, 'periods' => []])['days']);
	}

	public function testAnExactWholeDayIsNotRoundedUp(): void {
		// 24 × 7 / 12 = 14
		self::assertSame(14.0, ProRataService::compute(24.0, 2026, ['start' => '2026-06-01', 'end' => null, 'periods' => []])['days']);
	}

	/**
	 * @return array<string, array{array{start: ?string, end: ?string, periods: list<array{from: string, weekdays: list<int>, percent: ?int}>}, float}>
	 */
	public static function yearlyBases(): array {
		$period = static fn (string $from, array $weekdays): array => ['from' => $from, 'weekdays' => $weekdays, 'percent' => null];
		return [
			'joins in December: a full year, the months go to an adjustment' => [['start' => '2026-12-01', 'end' => null, 'periods' => [$period('2026-12-01', self::MON_TO_FRI)]], 30.0],
			'leaves in June: a full year as well' => [['start' => null, 'end' => '2026-06-30', 'periods' => []], 30.0],
			// 30 × 4 / 5
			'four days a week' => [['start' => null, 'end' => null, 'periods' => [$period('2020-01-01', self::MON_TO_THU)]], 24.0],
			// The pattern the next year goes on with, not the average of this one
			'back to five days in December' => [['start' => null, 'end' => null, 'periods' => [$period('2024-01-01', [1, 2, 5]), $period('2026-12-01', self::MON_TO_FRI)]], 30.0],
			// 30 × 3 / 5
			'down to three days after the 15th of December: next year' => [['start' => null, 'end' => null, 'periods' => [$period('2026-12-16', [1, 2, 5]), $period('2024-01-01', self::MON_TO_FRI)]], 30.0],
			'down to three days from the 1st of December' => [['start' => null, 'end' => null, 'periods' => [$period('2026-12-01', [1, 2, 5]), $period('2024-01-01', self::MON_TO_FRI)]], 18.0],
		];
	}

	/**
	 * @param array{start: ?string, end: ?string, periods: list<array{from: string, weekdays: list<int>, percent: ?int}>} $contract
	 */
	#[DataProvider('yearlyBases')]
	public function testTheBaseIsAFullYearAtTheWorkingDaysOfTheYearEnd(array $contract, float $base): void {
		self::assertSame($base, ProRataService::yearlyBase(30.0, 2026, $contract));
	}

	/**
	 * @return array<string, array{float, float, float, float}>
	 */
	public static function cuts(): array {
		return [
			'a joiner without an adjustment' => [3.0, 30.0, 0.0, -27.0],
			'the cut is in already' => [3.0, 30.0, -27.0, 0.0],
			'more than the cut is in already' => [15.0, 30.0, -17.0, 0.0],
			'a full year' => [30.0, 30.0, 0.0, 0.0],
			'a community day is not part of the cut' => [3.0, 30.0, 2.0, -27.0],
			'what is left of a cut made in part' => [3.0, 30.0, -10.0, -17.0],
			'a base below what the contract gives' => [30.0, 24.0, -2.0, 6.0],
		];
	}

	#[DataProvider('cuts')]
	public function testTheCutLeftToAdjust(float $proRata, float $base, float $adjustment, float $left): void {
		self::assertSame($left, ProRataService::remainingCut($proRata, $base, $adjustment));
	}
}
