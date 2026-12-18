<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

/**
 * The annual entitlement someone's contract would give them for a year (§6.6):
 * the default, for the months they are employed and the days a week they work.
 * A suggestion for HR, never applied by itself.
 *
 * @psalm-import-type Contract from EmployeeService
 */
class ProRataService {
	/** The day of the month that decides whether the month counts */
	private const KEY_DAY = 15;
	private const FULL_WEEK = 5;

	public function __construct(
		private EmployeeService $employees,
		private ConfigService $config,
	) {
	}

	/**
	 * @return array{days: float, fullDays: float, months: int, daysPerWeek: float}
	 */
	public function suggest(string $uid, int $year): array {
		return $this->suggestFor($year, $this->employees->getContract($uid));
	}

	/**
	 * The same for a contract not saved yet, as HR edit it.
	 *
	 * @param Contract $contract
	 * @return array{days: float, fullDays: float, months: int, daysPerWeek: float}
	 */
	public function suggestFor(int $year, array $contract): array {
		return self::compute($this->config->getDefaultEntitlement(), $year, $contract);
	}

	/**
	 * The base the years after $year start from (§6.6): a full year at the
	 * days a week worked on 15 December of $year, 5 at most and without a
	 * working pattern. The months outside the contract are left to an
	 * adjustment of $year, see remainingCut(). Rounded up to a whole day.
	 *
	 * @param Contract $contract
	 */
	public static function yearlyBase(float $fullDays, int $year, array $contract): float {
		$day = sprintf('%04d-12-%02d', $year, self::KEY_DAY);
		$inForce = self::FULL_WEEK;
		$periods = $contract['periods'];
		usort($periods, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
		foreach ($periods as $period) {
			if ($period['from'] <= $day) {
				$inForce = min(self::FULL_WEEK, count($period['weekdays']));
			}
		}
		return ceil(round($fullDays * (float)$inForce / (float)self::FULL_WEEK, 6));
	}

	/**
	 * The adjustment that brings a year from its base to what the contract
	 * gives for it. An adjustment already going the same way counts towards it,
	 * so a cut is made once, and one for another reason stays out of it.
	 *
	 * @param float $proRataDays what the contract gives for the year
	 * @param float $adjustment the adjustment stored so far
	 * @return float the days to adjust by, 0 when nothing is left
	 */
	public static function remainingCut(float $proRataDays, float $baseDays, float $adjustment): float {
		$cut = $proRataDays - $baseDays;
		$sameWay = $cut < 0 ? min($adjustment, 0.0) : max($adjustment, 0.0);
		return abs($sameWay) >= abs($cut) - 0.001 ? 0.0 : $cut - $sameWay;
	}

	/**
	 * A month counts when the person is employed on its 15th, by the days a
	 * week they work on that day (5 without a working pattern, and never more
	 * than 5). The result is rounded up to the next whole day.
	 *
	 * @param Contract $contract
	 * @return array{days: float, fullDays: float, months: int, daysPerWeek: float} the
	 *                                                                              suggestion, what a full year at full time gives, the months that
	 *                                                                              count and the average days a week over them
	 */
	public static function compute(float $fullDays, int $year, array $contract): array {
		['months' => $months, 'weekdays' => $weekdays] = self::workedIn($year, $contract);
		$exact = $fullDays * (float)$weekdays / (float)(12 * self::FULL_WEEK);
		return [
			// rounded first, so that 14 does not become 15 over a float's last digit
			'days' => ceil(round($exact, 6)),
			'fullDays' => $fullDays,
			'months' => $months,
			'daysPerWeek' => $months === 0 ? 0.0 : round((float)$weekdays / (float)$months, 1),
		];
	}

	/**
	 * The share of a full year at full time someone works in $year, from 0 to
	 * 1: the months they are employed on the 15th, each by the days a week they
	 * work then (5 at most), as for the pro-rata allowance.
	 *
	 * @param Contract $contract
	 */
	public static function share(int $year, array $contract): float {
		return (float)self::workedIn($year, $contract)['weekdays'] / (float)(12 * self::FULL_WEEK);
	}

	/**
	 * @param Contract $contract
	 * @return array{months: int, weekdays: int} the months that count, and the days a week of each added up
	 */
	private static function workedIn(int $year, array $contract): array {
		$periods = $contract['periods'];
		usort($periods, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
		$months = 0;
		$weekdays = 0;
		for ($month = 1; $month <= 12; $month++) {
			$day = sprintf('%04d-%02d-%02d', $year, $month, self::KEY_DAY);
			if (($contract['start'] !== null && $contract['start'] > $day) || ($contract['end'] !== null && $contract['end'] < $day)) {
				continue;
			}
			$inForce = self::FULL_WEEK;
			foreach ($periods as $period) {
				if ($period['from'] <= $day) {
					$inForce = min(self::FULL_WEEK, count($period['weekdays']));
				}
			}
			$months++;
			$weekdays += $inForce;
		}
		return ['months' => $months, 'weekdays' => $weekdays];
	}
}
