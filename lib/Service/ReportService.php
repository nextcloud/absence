<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\ResponseDefinitions;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * HR reporting: per-employee balances and company-wide trend aggregation (§13).
 *
 * @psalm-import-type AbsenceEmployeeBalanceRow from ResponseDefinitions
 */
class ReportService {
	use DateRangeTrait;

	/** Key of the leave type treated as sickness unless HR asks for another. */
	private const SICK_LEAVE_KEY = 'sick';

	public function __construct(
		private BalanceService $balanceService,
		private LeaveRequestMapper $requestMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private EmployeeDirectory $employees,
		private ManagerResolver $managerResolver,
		private IUserManager $userManager,
		private IL10N $l,
	) {
	}

	/**
	 * Flat balances report for every employee (optionally within a group).
	 *
	 * @return list<AbsenceEmployeeBalanceRow>
	 */
	public function balancesReport(int $year, ?string $group = null): array {
		$uids = $this->employeeUids($group);
		// One batched call, not one per employee — see getBalancesForEmployees().
		$balances = $this->balanceService->getBalancesForEmployees($uids, $year);
		$report = [];
		foreach ($uids as $uid) {
			$displayName = $this->displayName($uid);
			foreach ($balances[$uid] ?? [] as $row) {
				$report[] = [...$row, 'employeeUid' => $uid, 'displayName' => $displayName];
			}
		}
		usort($report, static fn (array $a, array $b): int => [$a['displayName'], $a['sortOrder']] <=> [$b['displayName'], $b['sortOrder']]);
		return $report;
	}

	/**
	 * Balances of a manager's direct reports (§2.1) — the same rows as
	 * {@see balancesReport()}, but scoped to the people whose leave the manager
	 * decides, so approving never means guessing whether days are left. The
	 * caller passes the *actor* as the manager: the scope is always "your own
	 * reports", never somebody else's team.
	 *
	 * @return list<AbsenceEmployeeBalanceRow>
	 */
	public function teamBalances(string $managerUid, int $year): array {
		$uids = $this->employees->filterActive($this->managerResolver->getDirectReports($managerUid));
		$balances = $this->balanceService->getBalancesForEmployees($uids, $year);
		$report = [];
		foreach ($uids as $uid) {
			$displayName = $this->displayName($uid);
			foreach ($balances[$uid] ?? [] as $row) {
				$report[] = [...$row, 'employeeUid' => $uid, 'displayName' => $displayName];
			}
		}
		usort($report, static fn (array $a, array $b): int => [$a['displayName'], $a['sortOrder']] <=> [$b['displayName'], $b['sortOrder']]);
		return $report;
	}

	/**
	 * Company-wide trend aggregation for charts: approved working days per month and
	 * per leave type across a date range.
	 *
	 * @return array{byMonth:array<string,float>,byType:list<array<string,mixed>>,total:float}
	 */
	public function trends(string $from, string $to): array {
		[$from, $to] = $this->assertValidRange($from, $to);
		$byMonth = [];
		$byType = [];
		$total = 0.0;
		$typeMeta = [];
		foreach ($this->leaveTypeMapper->findAll() as $type) {
			$typeMeta[$type->getId()] = $type;
		}

		foreach ($this->requestMapper->findAllInRange($from, $to) as $request) {
			if ($request->getStatus() !== LeaveRequest::STATUS_APPROVED) {
				continue;
			}
			// Working days are entered manually; attribute the whole request to the
			// month/type in which it starts.
			$days = $request->getWorkingDays();
			$month = substr($request->getStartDate(), 0, 7);
			$byMonth[$month] = ($byMonth[$month] ?? 0.0) + $days;
			$byType[$request->getTypeId()] = ($byType[$request->getTypeId()] ?? 0.0) + $days;
			$total += $days;
		}
		ksort($byMonth);

		$byTypeList = [];
		foreach ($byType as $typeId => $days) {
			$type = $typeMeta[$typeId] ?? null;
			$byTypeList[] = [
				'typeId' => $typeId,
				'typeLabel' => $type?->getLabel() ?? (string)$typeId,
				'typeColor' => $type?->getColor() ?? '#888888',
				'typeIcon' => $type?->getIcon() ?? '',
				'days' => $days,
			];
		}

		return ['byMonth' => $byMonth, 'byType' => $byTypeList, 'total' => $total];
	}

	/**
	 * Sick-leave overview for HR (every employee, ranked by days lost).
	 *
	 * Which leave types count as sickness is not a flag on the type, so the
	 * default is the seeded 'sick' key and HR can pass an explicit type instead.
	 * The types actually aggregated come back with the report, so the UI can name
	 * them rather than implying "sickness" is a fixed concept — and if an instance
	 * has no matching type, `types` is empty and the caller can say so instead of
	 * showing a table of zeroes.
	 *
	 * Days are attributed to the year the leave *starts*, matching how balances
	 * are computed, and only approved leave is counted: a pending record is not
	 * yet a fact about someone's health.
	 *
	 * @param int $year calendar year to report on
	 * @param ?string $group restrict to a Nextcloud group
	 * @param ?int $typeId count this leave type instead of the default
	 * @return array{
	 *     year: int,
	 *     types: list<array{id:int,key:string,label:string,color:string,icon:string}>,
	 *     rows: list<array<string,mixed>>,
	 *     totals: array{employees:int,affected:int,days:float,episodes:int}
	 * }
	 */
	public function sickLeaveReport(int $year, ?string $group = null, ?int $typeId = null): array {
		$types = $this->sickLeaveTypes($typeId);
		$rows = array_values($this->sickLeaveRows($this->employeeUids($group), $year, array_map(static fn (array $t): int => $t['id'], $types)));
		// most days lost first; ties by name so the order is stable between loads
		usort($rows, static fn (array $a, array $b): int
			=> [$b['days'], $a['displayName']] <=> [$a['days'], $b['displayName']]);

		$affected = array_values(array_filter($rows, static fn (array $r): bool => $r['days'] > 0));

		return [
			'year' => $year,
			'types' => $types,
			'rows' => $rows,
			'totals' => [
				'employees' => count($rows),
				'affected' => count($affected),
				// cast: array_sum() of an empty column is int 0, and the client
				// should not see the type change with the data
				'days' => (float)array_sum(array_column($rows, 'days')),
				'episodes' => (int)array_sum(array_column($rows, 'episodes')),
			],
		];
	}

	/**
	 * Days of approved sick leave per employee in a year, for the employees list.
	 *
	 * @param list<string> $uids
	 * @return array<string, float> uid => days
	 */
	public function sickDays(array $uids, int $year): array {
		$typeIds = array_map(static fn (array $t): int => $t['id'], $this->sickLeaveTypes(null));
		return array_map(static fn (array $row): float => $row['days'], $this->sickLeaveRows($uids, $year, $typeIds));
	}

	/**
	 * @param list<string> $uids
	 * @param list<int> $typeIds
	 * @return array<string, array{employeeUid: string, displayName: string, days: float, episodes: int, longestEpisode: float, lastDate: ?string}>
	 */
	private function sickLeaveRows(array $uids, int $year, array $typeIds): array {
		$rows = [];
		foreach ($uids as $uid) {
			$rows[$uid] = [
				'employeeUid' => $uid,
				'displayName' => $this->displayName($uid),
				'days' => 0.0,
				'episodes' => 0,
				'longestEpisode' => 0.0,
				'lastDate' => null,
			];
		}

		if ($typeIds !== [] && $uids !== []) {
			// In chunks: some databases cap an IN list at 1000 values
			$requests = [];
			foreach (array_chunk($uids, 1000) as $chunk) {
				$requests = [...$requests, ...$this->requestMapper->findForEmployeesInRange(
					$chunk,
					sprintf('%04d-01-01', $year),
					sprintf('%04d-12-31', $year),
					LeaveRequest::USED_STATUSES,
				)];
			}
			foreach ($requests as $request) {
				if (!in_array($request->getTypeId(), $typeIds, true)) {
					continue;
				}
				// the range query also returns leave that merely overlaps the year
				if ((int)substr($request->getStartDate(), 0, 4) !== $year) {
					continue;
				}
				$uid = $request->getEmployeeUid();
				if (!isset($rows[$uid])) {
					// left the company or outside the requested group
					continue;
				}
				$days = (float)$request->getWorkingDays();
				$rows[$uid]['days'] += $days;
				$rows[$uid]['episodes']++;
				$rows[$uid]['longestEpisode'] = max($rows[$uid]['longestEpisode'], $days);
				$rows[$uid]['lastDate'] = max((string)$rows[$uid]['lastDate'], $request->getEndDate());
			}
		}

		return $rows;
	}

	/**
	 * @return list<array{id:int,key:string,label:string,color:string,icon:string}>
	 */
	private function sickLeaveTypes(?int $typeId): array {
		$types = [];
		foreach ($this->leaveTypeMapper->findAll() as $type) {
			$matches = $typeId !== null
				? $type->getId() === $typeId
				: $type->getKey() === self::SICK_LEAVE_KEY;
			if ($matches) {
				$types[] = [
					'id' => $type->getId(),
					'key' => $type->getKey(),
					'label' => $type->getLabel(),
					'color' => $type->getColor(),
					'icon' => $type->getIcon(),
				];
			}
		}
		return $types;
	}

	/**
	 * @return string[]
	 */
	private function employeeUids(?string $group): array {
		return $this->employees->listActiveInGroup($group);
	}

	private function displayName(string $uid): string {
		$user = $this->userManager->get($uid);
		return $user !== null ? $user->getDisplayName() : $uid;
	}
}
