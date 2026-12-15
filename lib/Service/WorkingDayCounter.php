<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

/**
 * Counts someone's working days between two dates on the server, the way the
 * request form does it in the browser (§7): the weekdays they work, without
 * their public holidays. For the leave the app moves itself, open-ended sick
 * leave growing by a day (§5.6).
 */
class WorkingDayCounter {
	public function __construct(
		private EmployeeService $employees,
		private PersonalDefaultsService $personalDefaults,
		private HolidayService $holidays,
	) {
	}

	/**
	 * @param string $start first day, Y-m-d
	 * @param string $end last day, Y-m-d, counted
	 */
	public function count(string $uid, string $start, string $end): int {
		return count($this->days($uid, $start, $end));
	}

	/**
	 * The person's working days from $start to $end, in order.
	 *
	 * @param string $start first day, Y-m-d
	 * @param string $end last day, Y-m-d, included
	 * @return list<string> Y-m-d
	 */
	public function days(string $uid, string $start, string $end): array {
		if ($end < $start) {
			return [];
		}
		// The weekdays of the contract on the first day, as the form takes them
		$weekdays = $this->employees->weekdaysOn($uid, $start)
			?? array_map('intval', explode(',', $this->personalDefaults->resolve($uid)['workWeekdays']));
		$holidays = array_column($this->holidays->forPeople([$uid], $start, $end)[$uid] ?? [], 'date');

		$days = [];
		$day = new \DateTimeImmutable($start);
		$last = new \DateTimeImmutable($end);
		while ($day <= $last) {
			if (in_array((int)$day->format('N'), $weekdays, true) && !in_array($day->format('Y-m-d'), $holidays, true)) {
				$days[] = $day->format('Y-m-d');
			}
			$day = $day->modify('+1 day');
		}
		return $days;
	}
}
