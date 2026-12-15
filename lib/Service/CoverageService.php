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
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Team coverage / who's-off computation and conflict detection (spec §8).
 *
 * @psalm-import-type AbsenceCoverage from ResponseDefinitions
 * @psalm-import-type AbsenceCovering from ResponseDefinitions
 * @psalm-import-type AbsenceRequestCoverage from ResponseDefinitions
 */
class CoverageService {
	use DateRangeTrait;

	public const SCOPE_COMPANY = 'company';
	/** The longest range the away check answers for: the longest request (§5.1). */
	private const MAX_AWAY_SPAN_DAYS = 366;

	/** The statuses that put somebody on the timeline: booked or still asked for */
	private const OFF_STATUSES = [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_PENDING, LeaveRequest::STATUS_ESCALATED, LeaveRequest::STATUS_WITHDRAWAL_PENDING];

	public function __construct(
		private LeaveRequestMapper $requestMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private ManagerResolver $managerResolver,
		private PermissionService $permission,
		private ConfigService $config,
		private LeaveVisibility $visibility,
		private EmployeeDirectory $employees,
		private IUserManager $userManager,
		private IL10N $l,
		private ReplacementMapper $replacementMapper,
	) {
	}

	/**
	 * Resolve the set of employees an actor may see for a given scope. Nobody for
	 * an account that is neither an employee nor HR (§2.2).
	 *
	 * @param bool $withOwnManager add the manager of somebody who manages nobody to
	 *                             their team scope; they are shown, not counted (§8)
	 * @return string[]
	 */
	public function resolveScopeUids(string $actorUid, string $scope, bool $withOwnManager = false): array {
		if (!$this->permission->isEmployeeOrHr($actorUid)) {
			return [];
		}
		if ($scope === self::SCOPE_COMPANY && $this->permission->isHr($actorUid)) {
			return $this->employees->listActive();
		}
		// Team scope: the actor's reports if they manage, otherwise their peers + self.
		$reports = $this->managerResolver->getDirectReports($actorUid);
		if ($reports !== []) {
			return array_values(array_unique([...$reports, $actorUid]));
		}
		$team = [...$this->managerResolver->getPeers($actorUid), $actorUid];
		$managerUid = $withOwnManager ? $this->managerResolver->getManagerUid($actorUid) : null;
		if ($managerUid !== null) {
			$team[] = $managerUid;
		}
		return array_values(array_unique($team));
	}

	/**
	 * Who's-off events + per-day concurrency for a set of employees in a range.
	 *
	 * Every event says what colleagues see of it (`shownAs`, {@see LeaveVisibility}):
	 * "Vacation", "Sick" or "Absent". The leave type itself only travels to a
	 * viewer who may open that request and read the type off it anyway: its
	 * owner, their line manager or HR ({@see PermissionService::canView()}), and a
	 * confidential type (§5.7) to HR alone. When no viewer is given, the type is
	 * withheld from all (fail-closed).
	 *
	 * @param string[] $employeeUids
	 * @return AbsenceCoverage
	 */
	public function getCoverage(array $employeeUids, string $from, string $to, ?int $excludeRequestId = null, ?string $viewerUid = null): array {
		[$from, $to] = $this->assertValidRange($from, $to);
		$requests = array_values(array_filter(
			$this->requestMapper->findForEmployeesInRange($employeeUids, $from, $to, self::OFF_STATUSES),
			static fn (LeaveRequest $request): bool => $excludeRequestId === null || $request->getId() !== $excludeRequestId,
		));
		$shownAs = $this->visibility->shownAsAll($requests);

		// Resolve the viewer's reach once rather than asking canView() per request: a
		// company-wide month can hold hundreds of rows, and the answer depends only on
		// who is looking, not on which request.
		$isHrViewer = $viewerUid !== null && $this->permission->isHr($viewerUid);
		$viewerReports = (!$isHrViewer && $viewerUid !== null)
			? $this->managerResolver->getDirectReports($viewerUid)
			: [];
		$hrOnlyIds = $this->leaveTypeMapper->hrOnlyTypeIds();

		$events = [];
		$byDate = [];
		foreach ($requests as $request) {
			$employeeUid = $request->getEmployeeUid();
			$maySeeType = in_array($request->getTypeId(), $hrOnlyIds, true)
				? $isHrViewer
				: ($isHrViewer
					|| ($viewerUid !== null && $employeeUid === $viewerUid)
					|| in_array($employeeUid, $viewerReports, true));
			$events[] = [
				'requestId' => $request->getId(),
				'employeeUid' => $employeeUid,
				'displayName' => $this->displayName($employeeUid),
				'typeId' => $maySeeType ? $request->getTypeId() : null,
				'shownAs' => $shownAs[(int)$request->getId()],
				'status' => $request->getStatus(),
				'start' => $request->getStartDate(),
				'end' => $request->getEndDate(),
			];
			// Count only approved requests toward concurrency (planning against confirmed).
			if ($request->getStatus() === LeaveRequest::STATUS_APPROVED) {
				$this->accumulateDays($byDate, $request->getStartDate(), $request->getEndDate(), $from, $to);
			}
		}

		$maxConcurrent = $byDate === [] ? 0 : max($byDate);
		$threshold = $this->config->getMaxConcurrentAbsences();

		return [
			'events' => $events,
			// an object in JSON also when no day has any
			'byDate' => $byDate === [] ? new \stdClass() : $byDate,
			'maxConcurrent' => $maxConcurrent,
			'threshold' => $threshold,
			'conflict' => $threshold > 0 && $maxConcurrent >= $threshold,
		];
	}

	/**
	 * Coverage summary for reviewing a specific request: counts *other* team members
	 * off during the request's dates and flags a conflict if approving would meet the
	 * configured threshold. The team is the employee's current one, whoever was their
	 * manager when they asked: see {@see coverageTeam()}.
	 *
	 * @return AbsenceRequestCoverage
	 */
	public function getRequestCoverage(LeaveRequest $request, ?string $viewerUid = null): array {
		$others = $this->coverageTeam($request->getEmployeeUid());
		$coverage = $this->getCoverage($others, $request->getStartDate(), $request->getEndDate(), $request->getId(), $viewerUid);

		$threshold = $this->config->getMaxConcurrentAbsences();
		// Approving this request would add one concurrent absence on top of others.
		$projectedPeak = $coverage['maxConcurrent'] + 1;
		$coverage['projectedPeak'] = $projectedPeak;
		$coverage['conflict'] = $threshold > 0 && $projectedPeak >= $threshold;
		return $coverage;
	}

	/**
	 * For each request of a decision queue, the other members of its team who are
	 * off on at least one of its days: the people {@see getRequestCoverage()} lists,
	 * for the whole queue in one query. Names only, without the leave type, so a
	 * confidential absence (§5.7) shows as nothing more than somebody being away.
	 *
	 * @param LeaveRequest[] $requests
	 * @return array<int,list<string>> display names, one per person, keyed by request id
	 */
	public function othersOffFor(array $requests): array {
		$teams = [];
		$from = null;
		$to = null;
		foreach ($requests as $request) {
			$teams[$request->getId()] = $this->coverageTeam($request->getEmployeeUid());
			$from = $from === null ? $request->getStartDate() : min($from, $request->getStartDate());
			$to = $to === null ? $request->getEndDate() : max($to, $request->getEndDate());
		}
		if ($from === null || $to === null) {
			return [];
		}
		$off = $this->requestMapper->findForEmployeesInRange(
			array_values(array_unique(array_merge(...array_values($teams)))),
			$from,
			$to,
			self::OFF_STATUSES,
		);

		$result = [];
		foreach ($requests as $request) {
			$names = [];
			foreach ($off as $other) {
				$uid = $other->getEmployeeUid();
				if (!in_array($uid, $teams[$request->getId()], true)
					|| $other->getStartDate() > $request->getEndDate()
					|| $other->getEndDate() < $request->getStartDate()) {
					continue;
				}
				$names[$uid] ??= $this->displayName($uid);
			}
			$result[$request->getId()] = array_values($names);
		}
		return $result;
	}

	/**
	 * Whose leave counts against somebody's for coverage: the team they lead
	 * when they manage anybody, otherwise the others who share their manager.
	 *
	 * @return list<string>
	 */
	private function coverageTeam(string $uid): array {
		$reports = $this->managerResolver->getDirectReports($uid);
		return $reports !== [] ? $reports : $this->managerResolver->getPeers($uid);
	}

	/**
	 * The colleagues the replacement picker offers before anything is typed
	 * (§5.1): who shares the person's manager, the manager, and the person's
	 * direct reports. Employees only, never the person themselves. Anybody may
	 * ask for their own, HR for anybody's.
	 *
	 * @return list<array{uid: string, displayName: string}>
	 * @throws ForbiddenException
	 */
	public function getTeammates(string $actorUid, string $uid): array {
		if ($uid !== $actorUid) {
			$this->permission->assertHr($actorUid);
		} elseif (!$this->permission->isEmployeeOrHr($actorUid)) {
			throw new ForbiddenException($this->l->t('Only employees and HR can see this.'));
		}
		return array_map(fn (string $other): array => ['uid' => $other, 'displayName' => $this->displayName($other)], $this->teammateUids($uid));
	}

	/**
	 * Who shares the person's manager, the manager, and the person's direct
	 * reports: employees only, never the person themselves.
	 *
	 * @return list<string>
	 */
	private function teammateUids(string $uid): array {
		$managerUid = $this->managerResolver->getManagerUid($uid);
		$uids = array_unique([
			...$this->managerResolver->getPeers($uid),
			...($managerUid !== null ? [$managerUid] : []),
			...$this->managerResolver->getDirectReports($uid),
		]);
		return $this->employees->filterActive(array_values(array_filter($uids, static fn (string $other): bool => $other !== $uid)));
	}

	/**
	 * Whether an employee is off on any day of a range, for the warning under
	 * the replacement picker. Says nothing about the type or the days. Counts
	 * only what the caller sees elsewhere: for HR and the person's teammates,
	 * leave in force or asked for, as on their timeline; for everyone else,
	 * while the team calendar is shared, leave in force, as on that calendar.
	 * Null, no answer, otherwise and for anybody who is no employee.
	 *
	 * @throws ForbiddenException
	 * @throws ValidationException
	 */
	public function isAway(string $actorUid, string $uid, string $from, string $to): ?bool {
		if (!$this->permission->isEmployeeOrHr($actorUid)) {
			throw new ForbiddenException($this->l->t('Only employees and HR can see this.'));
		}
		[$from, $to] = $this->assertValidRange($from, $to, self::MAX_AWAY_SPAN_DAYS);
		if (!$this->employees->isActive($uid)) {
			return null;
		}
		if ($this->permission->isHr($actorUid) || in_array($uid, $this->teammateUids($actorUid), true)) {
			$statuses = LeaveRequest::ACTIVE_STATUSES;
		} elseif ($this->config->isCalDavSharedEnabled() && $this->config->isConfigured()) {
			$statuses = LeaveRequest::USED_STATUSES;
		} else {
			return null;
		}
		return $this->requestMapper->findForEmployeesInRange([$uid], $from, $to, $statuses) !== [];
	}

	/**
	 * Who somebody covers for, and on which days, for their profile calendar
	 * (§5.1). Only leave in force. The person and HR always see it; their manager
	 * while the team calendar is shared, as that leave is no secret then.
	 *
	 * @return list<AbsenceCovering>
	 * @throws ForbiddenException
	 * @throws ValidationException
	 */
	public function coveredBy(string $actorUid, string $uid, string $from, string $to): array {
		if (!$this->permission->canViewBalanceOf($actorUid, $uid)) {
			throw new ForbiddenException($this->l->t('You cannot see this.'));
		}
		[$from, $to] = $this->assertValidRange($from, $to, self::MAX_AWAY_SPAN_DAYS);
		if ($actorUid !== $uid && !$this->permission->isHr($actorUid)
			&& !($this->config->isCalDavSharedEnabled() && $this->config->isConfigured())) {
			return [];
		}
		$replacements = $this->replacementMapper->findCoveredBy($uid, $from, $to);
		$requests = $this->requestMapper->findByIds(array_map(static fn (Replacement $replacement): int => $replacement->getRequestId(), $replacements));
		$covering = [];
		foreach ($replacements as $replacement) {
			$request = $requests[$replacement->getRequestId()] ?? null;
			if ($request === null || !in_array($request->getStatus(), LeaveRequest::USED_STATUSES, true)) {
				continue;
			}
			$covering[] = [
				'employeeUid' => $request->getEmployeeUid(),
				'displayName' => $this->userManager->getDisplayName($request->getEmployeeUid()) ?? $request->getEmployeeUid(),
				'firstDay' => $replacement->getFirstDay(),
				'lastDay' => $replacement->getLastDay(),
			];
		}
		return $covering;
	}

	/**
	 * @param array<string,int> $byDate
	 */
	private function accumulateDays(array &$byDate, string $start, string $end, string $clampFrom, string $clampTo): void {
		$cursor = new \DateTimeImmutable(max($start, $clampFrom));
		$last = new \DateTimeImmutable(min($end, $clampTo));
		while ($cursor <= $last) {
			$key = $cursor->format('Y-m-d');
			$byDate[$key] = ($byDate[$key] ?? 0) + 1;
			$cursor = $cursor->modify('+1 day');
		}
	}

	/**
	 * The people a team timeline lists, also those without an absence, by name.
	 * Nobody for the company scope: HR's timeline of everyone shows who is off.
	 *
	 * @param string[] $uids {@see resolveScopeUids()}
	 * @return list<array{uid: string, displayName: string}>
	 */
	public function teamPeople(string $actorUid, string $scope, array $uids): array {
		if ($scope === self::SCOPE_COMPANY && $this->permission->isHr($actorUid)) {
			return [];
		}
		$people = array_map(fn (string $uid): array => ['uid' => $uid, 'displayName' => $this->displayName($uid)], array_values($uids));
		usort($people, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']));
		return $people;
	}

	private function displayName(string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $uid;
	}
}
