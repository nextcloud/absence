<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\Entitlement;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IL10N;

/**
 * Computes leave balances from requests + entitlements (spec §3.4, §6). Balances
 * are always computed, never stored.
 *
 * @psalm-import-type AbsenceBalanceRow from ResponseDefinitions
 * @psalm-import-type AbsenceEmployeeBalance from ResponseDefinitions
 * @psalm-import-type CarryOverRuleValues from ConfigService
 */
class BalanceService {
	public function __construct(
		private LeaveRequestMapper $requestMapper,
		private EntitlementMapper $entitlementMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private ConfigService $config,
		private ClockService $clock,
		private EmployeeService $employees,
		private HolidayService $holidays,
		private IL10N $l,
	) {
	}

	public function currentYear(): int {
		return $this->clock->userYear();
	}

	/**
	 * Whether someone's contract (§6.4) covers at least one day of $year. True
	 * when HR entered no start or end date.
	 */
	public function isEmployedIn(string $employeeUid, int $year): bool {
		$contract = $this->employees->getContract($employeeUid);
		return ($contract['start'] === null || $contract['start'] <= sprintf('%04d-12-31', $year))
			&& ($contract['end'] === null || $contract['end'] >= sprintf('%04d-01-01', $year));
	}

	/**
	 * The base a missing entitlement row stands for: the configured default for
	 * the annual type in a year the person is employed in, 0 otherwise (§6.1).
	 */
	private function defaultBaseDays(string $employeeUid, int $year, LeaveType $type): float {
		return $type->getKey() === LeaveType::ANNUAL_KEY ? $this->defaultAnnualDays($employeeUid, $year) : 0.0;
	}

	/**
	 * The annual base days a year without a stored entitlement stands for: the
	 * configured default in a year the person is employed in, 0 otherwise (§6.1).
	 */
	public function defaultAnnualDays(string $employeeUid, int $year): float {
		return $this->isEmployedIn($employeeUid, $year) ? $this->config->getDefaultEntitlement() : 0.0;
	}

	/**
	 * Sum working days per (typeId, year, bucket), each request in the year it
	 * starts, over requests already in memory.
	 *
	 * @param LeaveRequest[] $requests
	 * @param array<int,float> $counted filled with the days each request counts, by id
	 * @return array<int,array<int,array{used:float,pending:float}>> [typeId][year] => buckets
	 */
	private function usageFromRequests(array $requests, array &$counted = []): array {
		$byId = [];
		foreach ($requests as $request) {
			$byId[$request->getId()] = $request;
		}
		$usage = [];
		foreach ($requests as $request) {
			$status = $request->getStatus();
			$isUsed = in_array($status, LeaveRequest::USED_STATUSES, true);
			$isPending = in_array($status, LeaveRequest::PENDING_STATUSES, true);
			if (!$isUsed && !$isPending) {
				continue;
			}
			$typeId = $request->getTypeId();
			// Working days are entered manually; attribute them to the year the leave starts.
			$year = (int)substr($request->getStartDate(), 0, 4);
			$days = $request->getWorkingDays();
			// A pending edit of approved leave (§5.3) supersedes a request that is
			// still counted itself, so only the extra days it asks for are genuinely
			// pending — otherwise the same leave is deducted twice until the edit
			// is decided. Netting only applies within the same type and year.
			if ($isPending && $request->getSupersedesId() !== null) {
				$original = $byId[$request->getSupersedesId()] ?? null;
				if ($original !== null
					&& in_array($original->getStatus(), LeaveRequest::ACTIVE_STATUSES, true)
					&& $original->getTypeId() === $typeId
					&& (int)substr($original->getStartDate(), 0, 4) === $year) {
					$days = max(0.0, $days - $original->getWorkingDays());
				}
			}
			$usage[$typeId][$year] ??= ['used' => 0.0, 'pending' => 0.0];
			$usage[$typeId][$year][$isUsed ? 'used' : 'pending'] += $days;
			$counted[(int)$request->getId()] = $days;
		}
		return $usage;
	}

	/**
	 * Leave that runs over New Year takes what is left of the year it starts
	 * in, and the rest from the next year (§3.4): the days are entered as one
	 * number, so this is the share the balance can make without knowing which
	 * day falls where. Requests are taken in date order, so what a leave
	 * carries into a year is counted there before that year's own leave over
	 * the next New Year. A year without days to take from, one from before the
	 * app was used, keeps its leave: pushing it on would charge the first year
	 * that has days with leave from before it.
	 *
	 * @param array<int,array<int,array{used:float,pending:float}>> $usage [typeId][year] => buckets, each request in the year it starts
	 * @param LeaveRequest[] $requests the requests behind $usage
	 * @param array<int,float> $counted the days each request counts in $usage, by id
	 * @param array<int,array<int,Entitlement>> $entitlements [year][typeId], every year the leave touches
	 * @param array<int,float> $moved filled with the days each request moves to the next year, by id
	 * @return array<int,array<int,array{used:float,pending:float}>> the usage with the moved days in their year
	 */
	private function shareAcrossNewYear(string $employeeUid, array $usage, array $requests, array $counted, array $entitlements, array &$moved = []): array {
		$types = $this->typesById();
		$crossing = array_filter($requests, static fn (LeaveRequest $request): bool => isset($counted[(int)$request->getId()])
			&& substr($request->getEndDate(), 0, 4) > substr($request->getStartDate(), 0, 4)
			&& ($types[$request->getTypeId()] ?? null)?->getCountsAgainstBalance() === true);
		usort($crossing, static fn (LeaveRequest $a, LeaveRequest $b): int => [$a->getStartDate(), $a->getId()] <=> [$b->getStartDate(), $b->getId()]);
		foreach ($crossing as $request) {
			$typeId = $request->getTypeId();
			$year = (int)substr($request->getStartDate(), 0, 4);
			$days = $counted[(int)$request->getId()];
			$bucket = in_array($request->getStatus(), LeaveRequest::USED_STATUSES, true) ? 'used' : 'pending';
			$ent = $entitlements[$year][$typeId] ?? null;
			$entitlement = $ent !== null ? $ent->getEntitlement() : $this->defaultBaseDays($employeeUid, $year, $types[$typeId]);
			if ($entitlement <= 0.0) {
				continue;
			}
			$taken = ($usage[$typeId][$year]['used'] ?? 0.0) + ($usage[$typeId][$year]['pending'] ?? 0.0) - $days;
			$next = round($days - max(0.0, min($days, $entitlement - $taken)), 1);
			if ($next <= 0.0) {
				continue;
			}
			$usage[$typeId][$year][$bucket] -= $next;
			$usage[$typeId][$year + 1] ??= ['used' => 0.0, 'pending' => 0.0];
			$usage[$typeId][$year + 1][$bucket] += $next;
			$moved[(int)$request->getId()] = $next;
		}
		return $usage;
	}

	/**
	 * The days of a leave over New Year that count in the next year (§3.4):
	 * what the year it starts in had no room left for. 0 for leave within one
	 * year, and for leave that counts against nothing.
	 */
	public function daysInNextYear(LeaveRequest $request): float {
		if (substr($request->getEndDate(), 0, 4) <= substr($request->getStartDate(), 0, 4)) {
			return 0.0;
		}
		$moved = [];
		$this->usageAndEntitlements($request->getEmployeeUid(), (int)substr($request->getStartDate(), 0, 4), $moved);
		return $moved[(int)$request->getId()] ?? 0.0;
	}

	/**
	 * Someone's usage and entitlements for a balance: of one year, or of every
	 * year with null. A year with leave over a New Year next to it needs the
	 * years before it too ({@see shareAcrossNewYear()}), so then the whole
	 * history is read; that is rare, and one person's history is short.
	 *
	 * @param array<int,float> $moved filled with the days each request moves to the next year, by id
	 * @param LeaveRequest[] $requests filled with the requests the usage is made of
	 * @param array<int,float> $counted filled with the days each request counts, by id
	 * @return array{0: array<int,array<int,array{used:float,pending:float}>>, 1: array<int,array<int,Entitlement>>} usage [typeId][year], entitlements [year][typeId]
	 */
	private function usageAndEntitlements(string $employeeUid, ?int $year, array &$moved = [], array &$requests = [], array &$counted = []): array {
		$whole = $year === null || $this->requestMapper->findAcrossNewYear([$employeeUid], $year) !== [];
		$requests = $this->requestMapper->findAllForEmployee($employeeUid, $whole ? null : $year);
		$usage = $this->usageFromRequests($requests, $counted);
		$entitlements = [];
		foreach ($this->entitlementMapper->findForEmployee($employeeUid, $whole ? null : $year) as $ent) {
			$entitlements[$ent->getYear()][$ent->getTypeId()] = $ent;
		}
		$usage = $this->shareAcrossNewYear($employeeUid, $usage, $requests, $counted, $entitlements, $moved);
		return [$usage, $entitlements];
	}

	/**
	 * Balance rows for an employee. When $year is null, returns the current year
	 * plus any other year that has entitlements or activity. With $byMonth, each
	 * row also says in which months its used days fall ({@see usedByMonth()}).
	 *
	 * @return AbsenceEmployeeBalance
	 */
	public function getBalance(string $employeeUid, ?int $year = null, bool $byMonth = false): array {
		// The netting rule for superseding edits (§5.3) only ever relates rows of
		// the same year, so a year-filtered load still nets correctly. Without a
		// year, every entitlement is loaded, since they also decide which years
		// to show.
		$moved = [];
		$requests = [];
		$counted = [];
		[$usage, $entitlements] = $this->usageAndEntitlements($employeeUid, $year, $moved, $requests, $counted);
		$types = $this->typesById();

		$usedByExpiry = [];
		$rows = $this->withExpiringCarryOver(
			$employeeUid,
			$this->assembleRows($employeeUid, $year, $usage, $types, $entitlements),
			$usedByExpiry,
			$employeeUid,
		);
		if ($byMonth) {
			$months = $this->usedByMonth($employeeUid, $requests, $counted, $moved);
			foreach ($rows as $i => $row) {
				$rows[$i]['usedByMonth'] = $months[$row['typeId']][$row['year']] ?? array_fill(0, 12, 0.0);
			}
		}
		return [
			'employeeUid' => $employeeUid,
			'balances' => $rows,
		];
	}

	/**
	 * The used days of each type and year by month, as the balance counts them:
	 * the days a request counts, with what it moves over a New Year in the next
	 * year (§3.4). The days of a year go to its months by the working days the
	 * leave covers in each, in whole days ({@see share()}).
	 *
	 * @param LeaveRequest[] $requests
	 * @param array<int,float> $counted the days each request counts, by id
	 * @param array<int,float> $moved the days each request moves to the next year, by id
	 * @return array<int,array<int,list<float>>> [typeId][year] => 12 months, January first
	 */
	private function usedByMonth(string $employeeUid, array $requests, array $counted, array $moved): array {
		$used = array_values(array_filter($requests, static fn (LeaveRequest $request): bool => isset($counted[(int)$request->getId()])
			&& in_array($request->getStatus(), LeaveRequest::USED_STATUSES, true)));
		if ($used === []) {
			return [];
		}
		$from = min(array_map(static fn (LeaveRequest $request): string => $request->getStartDate(), $used));
		$to = max(array_map(static fn (LeaveRequest $request): string => $request->getEndDate(), $used));
		$holidays = array_flip(array_column($this->holidays->forPeople([$employeeUid], $from, $to)[$employeeUid] ?? [], 'date'));
		$months = [];
		foreach ($used as $request) {
			$id = (int)$request->getId();
			$startYear = (int)substr($request->getStartDate(), 0, 4);
			$next = $moved[$id] ?? 0.0;
			foreach ([$startYear => $counted[$id] - $next, $startYear + 1 => $next] as $year => $days) {
				if ($days <= 0.0) {
					continue;
				}
				$weights = $this->workingDaysByMonth($employeeUid, $request, $year, $holidays);
				$months[$request->getTypeId()][$year] ??= array_fill(0, 12, 0.0);
				foreach (self::share($days, $weights) as $month => $share) {
					$months[$request->getTypeId()][$year][$month] += $share;
				}
			}
		}
		return $months;
	}

	/**
	 * The working days a leave covers in each month of $year: the weekdays of
	 * the contract in force on each day (Monday to Friday without one), public
	 * holidays left out. Calendar days when it covers no working day at all.
	 *
	 * @param array<string, int> $holidays the person's public holidays, by date
	 * @return list<int> 12 months, January first
	 */
	private function workingDaysByMonth(string $employeeUid, LeaveRequest $request, int $year, array $holidays): array {
		$working = array_fill(0, 12, 0);
		$calendar = array_fill(0, 12, 0);
		$day = new \DateTimeImmutable(max($request->getStartDate(), sprintf('%04d-01-01', $year)));
		$last = min($request->getEndDate(), sprintf('%04d-12-31', $year));
		for (; $day->format('Y-m-d') <= $last; $day = $day->modify('+1 day')) {
			$iso = $day->format('Y-m-d');
			$month = (int)$day->format('n') - 1;
			$calendar[$month]++;
			$weekdays = $this->employees->weekdaysOn($employeeUid, $iso) ?? [1, 2, 3, 4, 5];
			if (in_array((int)$day->format('N'), $weekdays, true) && !isset($holidays[$iso])) {
				$working[$month]++;
			}
		}
		return array_sum($working) > 0 ? $working : $calendar;
	}

	/**
	 * Splits days over weights in whole days, the largest remainders first, so
	 * the parts add up to the days again. Leave is taken in full days (§3.3):
	 * a half day saved before that is split in half days, anything else as it is.
	 *
	 * @param list<int> $weights
	 * @return array<int, float> the share of each weight, by its index
	 */
	public static function share(float $days, array $weights): array {
		$total = array_sum($weights);
		if ($total <= 0) {
			return [];
		}
		$total = (float)$total;
		$perDay = null;
		foreach ([1, 2] as $parts) {
			if (abs($days * (float)$parts - round($days * (float)$parts)) < 0.001) {
				$perDay = $parts;
				break;
			}
		}
		if ($perDay === null) {
			return array_map(static fn (int $weight): float => $days * (float)$weight / $total, $weights);
		}
		$units = (int)round($days * (float)$perDay);
		$shares = [];
		$remainders = [];
		foreach ($weights as $i => $weight) {
			$exact = (float)($units * $weight) / $total;
			$shares[$i] = (int)floor($exact);
			$remainders[$i] = $exact - (float)$shares[$i];
		}
		arsort($remainders);
		foreach (array_slice(array_keys($remainders), 0, $units - array_sum($shares)) as $i) {
			$shares[$i]++;
		}
		return array_map(static fn (int $share): float => (float)$share / (float)$perDay, $shares);
	}

	/**
	 * The carry-over rule of someone for the rollover into $year and the expiry
	 * of what it carried (§6.2): their own one, or the company setting.
	 *
	 * @return CarryOverRuleValues
	 */
	public function carryOverRule(string $employeeUid, int $year): array {
		$own = $this->employees->ownCarryOverIn($employeeUid, $year);
		if ($own === null) {
			return $this->config->getCarryOverRule();
		}
		return ['policy' => $own['policy'], 'cap' => $own['cap'] ?? 0.0, 'expiry' => $own['expiry']];
	}

	/**
	 * The date the carry-over held in $year expires on (§6.2), or null when no
	 * expiry is set. With $employeeUid, the date of their own rule if they have
	 * one, otherwise the company's.
	 */
	public function carryOverExpiryDate(int $year, ?string $employeeUid = null): ?string {
		// 'MM-DD' or ''
		$own = $employeeUid === null ? null : $this->employees->ownCarryOverIn($employeeUid, $year);
		$expiry = $own === null ? $this->config->getCarryOverExpiry() : $own['expiry'];
		if ($expiry === '') {
			return null;
		}
		[$month, $day] = array_map('intval', explode('-', $expiry));
		// A day the month does not have in $year, like 02-29, is its last day
		$lastDay = (int)(new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
		return sprintf('%04d-%02d-%02d', $year, $month, min($day, $lastDay));
	}

	/**
	 * Working days of taken leave that count against the carry-over of $year:
	 * leave starting from 1 January up to and including the expiry date.
	 *
	 * @param ?string $employeeUid only this employee, null for everyone
	 * @return array<string,array<int,float>> [employeeUid][typeId] => days
	 */
	public function usedDaysByCarryOverExpiry(int $year, string $expiryDate, ?string $employeeUid = null): array {
		$used = $this->requestMapper->sumUsedDaysStartingBetween(sprintf('%04d-01-01', $year), $expiryDate, $employeeUid);
		// Leave from the year before takes the rest of its days from this one:
		// those are the first days of this year
		$moved = [];
		foreach ($this->requestMapper->findAcrossNewYear($employeeUid === null ? null : [$employeeUid], $year) as $request) {
			$uid = $request->getEmployeeUid();
			if (substr($request->getStartDate(), 0, 4) !== (string)($year - 1)
				|| !in_array($request->getStatus(), LeaveRequest::USED_STATUSES, true)) {
				continue;
			}
			if (!isset($moved[$uid])) {
				$moved[$uid] = [];
				$this->usageAndEntitlements($uid, $year, $moved[$uid]);
			}
			$days = $moved[$uid][(int)$request->getId()] ?? 0.0;
			if ($days > 0.0) {
				$used[$uid][$request->getTypeId()] = ($used[$uid][$request->getTypeId()] ?? 0.0) + $days;
			}
		}
		return $used;
	}

	/**
	 * The part of a carry-over that survives its expiry date (§6.2). Taken leave
	 * is set against the carried-over days first, so what stays is the part
	 * covered by the leave of {@see usedDaysByCarryOverExpiry()}; the rest is lost.
	 */
	public function carryOverKept(float $carryOverDays, float $usedByExpiry): float {
		return round(min($carryOverDays, $usedByExpiry), 1);
	}

	/**
	 * Fill in, on the rows of the year running now, the carried-over days that
	 * the expiry (§6.2) would remove as things stand, and its date. Rows keep 0
	 * and null when no expiry is set, the date has passed, nothing was carried
	 * over or taken leave already covers it.
	 *
	 * @param list<AbsenceBalanceRow> $rows one employee's balance rows
	 * @param array<string,array<string,array<int,float>>> $usedByExpiry by expiry date, loaded on first need, kept between employees
	 * @param ?string $onlyUid the employee to load the usage of, null to load everyone's in one query
	 * @return list<AbsenceBalanceRow>
	 */
	private function withExpiringCarryOver(string $employeeUid, array $rows, array &$usedByExpiry, ?string $onlyUid): array {
		// the expiry is run by a background job on the server's date
		$year = $this->clock->serverYear();
		$expiryDate = $this->carryOverExpiryDate($year, $employeeUid);
		if ($expiryDate === null || $this->clock->serverToday() > $expiryDate) {
			return $rows;
		}
		foreach ($rows as $i => $row) {
			// only a stored entitlement can hold a carry-over
			if ($row['year'] !== $year || $row['entitlementId'] === null || $row['carryOverDays'] <= 0.0) {
				continue;
			}
			$usedByExpiry[$expiryDate] ??= $this->usedDaysByCarryOverExpiry($year, $expiryDate, $onlyUid);
			$expiring = round($row['carryOverDays'] - $this->carryOverKept($row['carryOverDays'], $usedByExpiry[$expiryDate][$employeeUid][$row['typeId']] ?? 0.0), 1);
			if ($expiring > 0.0) {
				$rows[$i]['carryOverExpiring'] = $expiring;
				$rows[$i]['carryOverExpiryDate'] = $expiryDate;
			}
		}
		return $rows;
	}

	/**
	 * Balances for many employees in one year, in a fixed number of queries
	 * regardless of headcount — and, since the sums are computed by the
	 * database ({@see LeaveRequestMapper::aggregateWorkingDaysForYear()}),
	 * regardless of how many years of history have accumulated. The PHP side
	 * only handles the netting rule for pending superseding edits (§5.3),
	 * which the aggregation cannot express and which concerns at most a
	 * handful of rows.
	 *
	 * @param string[] $employeeUids
	 * @return array<string,list<AbsenceBalanceRow>> balance rows keyed by employee uid
	 */
	public function getBalancesForEmployees(array $employeeUids, int $year): array {
		if ($employeeUids === []) {
			return [];
		}
		$types = $this->typesById();
		$usageByEmployee = $this->usageFromAggregates($employeeUids, $year);
		$this->employees->preload(array_values($employeeUids));

		$entitlementsByEmployee = [];
		foreach ($this->entitlementMapper->findForYear($year) as $ent) {
			$entitlementsByEmployee[$ent->getEmployeeUid()][$year][$ent->getTypeId()] = $ent;
		}

		// Leave over a New Year next to this one shares its days between both
		// years, which the aggregates cannot do: those few people go the long way
		$acrossNewYear = [];
		foreach ($this->requestMapper->findAcrossNewYear(array_values($employeeUids), $year) as $request) {
			$acrossNewYear[$request->getEmployeeUid()] = true;
		}

		$result = [];
		$usedByExpiry = [];
		foreach ($employeeUids as $uid) {
			if (isset($acrossNewYear[$uid])) {
				$result[$uid] = $this->getBalance($uid, $year)['balances'];
				continue;
			}
			$result[$uid] = $this->withExpiringCarryOver(
				$uid,
				$this->assembleRows($uid, $year, $usageByEmployee[$uid] ?? [], $types, $entitlementsByEmployee[$uid] ?? []),
				$usedByExpiry,
				null,
			);
		}
		return $result;
	}

	/**
	 * The usage of many employees for one year, from SQL aggregates plus the
	 * netting correction. Produces the same buckets as {@see usageFromRequests()}
	 * — the unit tests hold the two paths to the same numbers.
	 *
	 * @param string[] $employeeUids
	 * @return array<string,array<int,array<int,array{used:float,pending:float}>>> [uid][typeId][year] => buckets
	 */
	private function usageFromAggregates(array $employeeUids, int $year): array {
		$usage = [];
		foreach ($this->requestMapper->aggregateWorkingDaysForYear($employeeUids, $year) as $row) {
			$status = $row['status'];
			$isUsed = in_array($status, LeaveRequest::USED_STATUSES, true);
			$isPending = in_array($status, LeaveRequest::PENDING_STATUSES, true);
			if (!$isUsed && !$isPending) {
				continue;
			}
			$uid = $row['employee_uid'];
			$typeId = $row['type_id'];
			$usage[$uid][$typeId][$year] ??= ['used' => 0.0, 'pending' => 0.0];
			$usage[$uid][$typeId][$year][$isUsed ? 'used' : 'pending'] += $row['days'];
		}

		// Netting (§5.3): a pending edit supersedes a request that is still counted
		// itself, so only the extra days it asks for are genuinely pending. The
		// aggregate above counted the edit in full; subtract the overlap with its
		// still-active original — min(edit, original), because
		// max(0, edit − original) = edit − min(edit, original).
		$edits = $this->requestMapper->findPendingSupersedingForYear($employeeUids, $year);
		if ($edits !== []) {
			$originals = $this->requestMapper->findByIds(array_values(array_filter(array_map(
				static fn (LeaveRequest $e): ?int => $e->getSupersedesId(),
				$edits,
			))));
			foreach ($edits as $edit) {
				$original = $originals[$edit->getSupersedesId()] ?? null;
				if ($original === null
					|| !in_array($original->getStatus(), LeaveRequest::ACTIVE_STATUSES, true)
					|| $original->getTypeId() !== $edit->getTypeId()
					|| (int)substr($original->getStartDate(), 0, 4) !== $year) {
					continue;
				}
				$uid = $edit->getEmployeeUid();
				$typeId = $edit->getTypeId();
				if (!isset($usage[$uid][$typeId][$year])) {
					continue;
				}
				$usage[$uid][$typeId][$year]['pending'] = max(
					0.0,
					$usage[$uid][$typeId][$year]['pending'] - min($edit->getWorkingDays(), $original->getWorkingDays()),
				);
			}
		}
		return $usage;
	}

	/**
	 * @return array<int,LeaveType>
	 */
	private function typesById(): array {
		$types = [];
		foreach ($this->leaveTypeMapper->findAll() as $type) {
			$types[$type->getId()] = $type;
		}
		return $types;
	}

	/**
	 * Turn precomputed usage, types and entitlements into balance rows. Shared by
	 * the single-employee and batch paths so both produce identical output.
	 *
	 * @param array<int,array<int,array{used:float,pending:float}>> $usage
	 * @param array<int,LeaveType> $types
	 * @param array<int,array<int,Entitlement>> $entitlements [year][typeId]
	 * @return list<AbsenceBalanceRow>
	 */
	private function assembleRows(string $employeeUid, ?int $year, array $usage, array $types, array $entitlements): array {
		// Determine which years to report.
		$years = [];
		if ($year !== null) {
			$years[$year] = true;
		} else {
			$years[$this->currentYear()] = true;
			foreach (array_keys($entitlements) as $entYear) {
				$years[$entYear] = true;
			}
			foreach ($usage as $perYear) {
				foreach (array_keys($perYear) as $y) {
					$years[$y] = true;
				}
			}
		}

		$rows = [];
		foreach (array_keys($years) as $reportYear) {
			foreach ($types as $typeId => $type) {
				$used = $usage[$typeId][$reportYear]['used'] ?? 0.0;
				$pending = $usage[$typeId][$reportYear]['pending'] ?? 0.0;
				// Only include non-counting types when they have activity.
				if (!$type->getCountsAgainstBalance() && $used === 0.0 && $pending === 0.0) {
					continue;
				}
				$rows[] = $this->buildRow($employeeUid, $reportYear, $type, $used, $pending, $entitlements[$reportYear][$typeId] ?? null);
			}
		}
		// Newest year first, then sort_order.
		usort($rows, static function (array $a, array $b): int {
			return [$b['year'], $a['sortOrder']] <=> [$a['year'], $b['sortOrder']];
		});
		return $rows;
	}

	/**
	 * @param ?Entitlement $ent the stored entitlement, or null when none exists.
	 *                          Passed in rather than looked up here so a batch
	 *                          report can resolve every employee's rows from one
	 *                          preloaded index instead of a query per row.
	 * @return AbsenceBalanceRow
	 */
	private function buildRow(string $employeeUid, int $year, LeaveType $type, float $used, float $pending, ?Entitlement $ent): array {
		$entitlement = null;
		$base = 0.0;
		$carry = 0.0;
		$adjust = 0.0;
		$entitlementId = null;
		if ($type->getCountsAgainstBalance()) {
			if ($ent !== null) {
				$base = $ent->getBaseDays();
				$carry = $ent->getCarryOverDays();
				$adjust = $ent->getManualAdjustment();
				$entitlement = $ent->getEntitlement();
				$entitlementId = $ent->getId();
			} else {
				// No row yet: only the primary annual type inherits the configured
				// default allotment; other counting types start at zero until HR
				// grants an entitlement (avoids fabricating balances, §6.1).
				$base = $this->defaultBaseDays($employeeUid, $year, $type);
				$entitlement = $base;
			}
		}

		$remaining = $entitlement === null ? null : round($entitlement - $used, 1);
		$available = $entitlement === null ? null : round($entitlement - $used - $pending, 1);

		return [
			'year' => $year,
			'typeId' => $type->getId(),
			'typeKey' => $type->getKey(),
			'typeLabel' => $type->getLabel(),
			'typeColor' => $type->getColor(),
			'typeIcon' => $type->getIcon(),
			'sortOrder' => $type->getSortOrder(),
			'countsAgainstBalance' => $type->getCountsAgainstBalance(),
			'entitlementId' => $entitlementId,
			'baseDays' => $base,
			'carryOverDays' => $carry,
			'manualAdjustment' => $adjust,
			'entitlement' => $entitlement,
			'used' => round($used, 1),
			'pending' => round($pending, 1),
			'remaining' => $remaining,
			'available' => $available,
			// see withExpiringCarryOver()
			'carryOverExpiring' => 0.0,
			'carryOverExpiryDate' => null,
		];
	}

	/**
	 * Ensure an entitlement row exists for (employee, year, type); creates one from
	 * the configured default when missing. Returns the row.
	 */
	public function ensureEntitlement(string $employeeUid, int $year, int $typeId): Entitlement {
		try {
			return $this->entitlementMapper->findFor($employeeUid, $year, $typeId);
		} catch (DoesNotExistException) {
			// Mirror buildRow(): only the primary annual type inherits the configured
			// default; other counting types start at zero, so creating the row never
			// changes the computed balance (§6.1).
			//
			// Its own try/catch: this runs *inside* the handler above, so a
			// DoesNotExistException raised here is not caught by it and would leave
			// the API answering a stale type id with a 500 instead of a 422.
			try {
				$type = $this->leaveTypeMapper->find($typeId);
			} catch (DoesNotExistException) {
				throw new ValidationException($this->l->t('Unknown leave type.'));
			}
			$now = $this->clock->now();
			$ent = new Entitlement();
			$ent->setEmployeeUid($employeeUid);
			$ent->setYear($year);
			$ent->setTypeId($typeId);
			$ent->setBaseDays($this->defaultBaseDays($employeeUid, $year, $type));
			$ent->setCarryOverDays(0.0);
			$ent->setManualAdjustment(0.0);
			$ent->setCreatedAt($now);
			$ent->setUpdatedAt($now);
			try {
				return $this->entitlementMapper->insert($ent);
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				// Somebody else created the row in the meantime: use theirs.
				return $this->entitlementMapper->findFor($employeeUid, $year, $typeId);
			}
		}
	}
}
