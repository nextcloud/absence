<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Central authorization for the app (spec §17). Every controller consults this
 * rather than re-deriving role checks.
 */
class PermissionService {
	public function __construct(
		private IGroupManager $groupManager,
		private ManagerResolver $managerResolver,
		private ConfigService $config,
		private LeaveTypeMapper $leaveTypeMapper,
		private IL10N $l,
		private LoggerInterface $logger,
		private EmployeeDirectory $employees,
		private ClockService $clock,
	) {
	}

	public function isHr(string $uid): bool {
		return $this->groupManager->isInGroup($uid, $this->config->getHrGroup());
	}

	/**
	 * Whether the app is open to this account (§2.2): employees, and HR, who keep
	 * their pages outside the employees group.
	 */
	public function isEmployeeOrHr(string $uid): bool {
		return $this->isHr($uid) || $this->employees->isEmployee($uid);
	}

	public function isAdmin(string $uid): bool {
		return $this->groupManager->isAdmin($uid);
	}

	public function isManagerOf(string $actorUid, string $employeeUid): bool {
		return $this->managerResolver->isManagerOf($actorUid, $employeeUid);
	}

	/**
	 * May the actor view this request (own, is manager of employee, or HR).
	 *
	 * Confidential types (§5.7) do not narrow *this* check: the bare fact of the
	 * absence is already on the team timeline, so the employee and the manager
	 * may open the record — what they get is the withheld serialization (dates
	 * and status, no category, no content). Only HR receives the full record.
	 */
	public function canView(string $actorUid, LeaveRequest $request): bool {
		return $actorUid === $request->getEmployeeUid()
			|| $this->isHr($actorUid)
			|| $this->isManagerOf($actorUid, $request->getEmployeeUid());
	}

	/** Whether the request's leave type is confidential — visible to HR only (§5.7). */
	public function isHrOnlyRequest(LeaveRequest $request): bool {
		return in_array($request->getTypeId(), $this->leaveTypeMapper->hrOnlyTypeIds(), true);
	}

	/**
	 * The leave types this viewer may know exist. HR sees all; everyone else
	 * never learns the confidential categories (§5.7), so neither the type list
	 * API nor the SPA bootstrap can leak their names.
	 *
	 * @param list<LeaveType> $types
	 * @return list<LeaveType>
	 */
	public function filterVisibleTypes(string $viewerUid, array $types): array {
		if ($this->isHr($viewerUid)) {
			return $types;
		}
		return array_values(array_filter(
			$types,
			static fn ($type): bool => !$type->getHrOnly(),
		));
	}

	/**
	 * Balance rows of confidential leave types (§5.7) carry the category in
	 * their labels, so they are stripped for non-HR viewers, the employee's own
	 * balance included. Their absence changes no number: confidential types never
	 * count against a balance.
	 *
	 * @template T of array{typeId: int, ...}
	 * @param list<T> $rows
	 * @return list<T>
	 */
	public function filterVisibleBalanceRows(string $viewerUid, array $rows): array {
		if ($this->isHr($viewerUid)) {
			return $rows;
		}
		$hrOnlyIds = $this->leaveTypeMapper->hrOnlyTypeIds();
		return array_values(array_filter(
			$rows,
			static fn (array $row): bool => !in_array($row['typeId'] ?? null, $hrOnlyIds, true),
		));
	}

	/**
	 * May the actor approve/reject this request. The employee can never decide
	 * their own; the assigned manager can; HR can always (override, §5.5).
	 */
	public function canDecide(string $actorUid, LeaveRequest $request): bool {
		if ($actorUid === $request->getEmployeeUid()) {
			return false;
		}
		// Somebody who left asks for nothing any more: their request waits for
		// nobody, HR can still cancel it from the employees list
		if (!$this->employees->isActive($request->getEmployeeUid())) {
			return false;
		}
		if ($this->isHr($actorUid)) {
			return true;
		}
		// Confidential types never reach a manager's desk (§5.7) — they are
		// recorded without an approval step, and even a hypothetical pending one
		// must not surface outside HR.
		if ($this->isHrOnlyRequest($request)) {
			return false;
		}
		return $request->getManagerUid() === $actorUid
			|| $this->isManagerOf($actorUid, $request->getEmployeeUid());
	}

	/**
	 * May the actor edit/cancel this request. HR always can. The owner can too —
	 * *unless* it is an HR-recorded leave type (e.g. sick leave), which only HR may
	 * change (§5.6), or approved leave that is already over: taken leave is HR's
	 * to correct.
	 */
	public function canModify(string $actorUid, LeaveRequest $request): bool {
		if ($this->isHr($actorUid)) {
			return true;
		}
		if ($actorUid !== $request->getEmployeeUid()) {
			return false;
		}
		if ($request->getStatus() === LeaveRequest::STATUS_APPROVED
			&& $request->getEndDate() < $this->clock->todayFor($actorUid)) {
			return false;
		}
		try {
			return $this->leaveTypeMapper->find($request->getTypeId())->getEmployeeRequestable();
		} catch (DoesNotExistException) {
			return true;
		}
	}

	/**
	 * May the actor read another employee's balance (self, manager, or HR).
	 */
	public function canViewBalanceOf(string $actorUid, string $employeeUid): bool {
		return $actorUid === $employeeUid
			|| $this->isHr($actorUid)
			|| $this->isManagerOf($actorUid, $employeeUid);
	}

	/**
	 * Adjusting someone's days for a year (§6.1a): HR, and the person's
	 * manager. Nobody adjusts their own: the entitlement service refuses it.
	 *
	 * @throws ForbiddenException
	 */
	public function assertCanAdjust(string $actorUid, string $employeeUid): void {
		if (!$this->isHr($actorUid) && !$this->isManagerOf($actorUid, $employeeUid)) {
			throw new ForbiddenException($this->l->t('Only HR and their manager can adjust their days.'));
		}
	}

	/**
	 * @throws ForbiddenException
	 */
	public function assertHr(string $uid): void {
		if (!$this->isHr($uid)) {
			throw new ForbiddenException($this->l->t('HR role required'));
		}
	}

	/**
	 * Public holidays (§7.2): HR always, the employees when HR or an admin allows it.
	 */
	public function canEditHolidays(string $uid): bool {
		return $this->isHr($uid) || ($this->config->canEveryoneEditHolidays() && $this->employees->isEmployee($uid));
	}

	/**
	 * @throws ForbiddenException
	 */
	public function assertCanEditHolidays(string $uid): void {
		if (!$this->canEditHolidays($uid)) {
			throw new ForbiddenException($this->l->t('Only HR edits public holidays'));
		}
	}

	/**
	 * The app settings (§12) belong to HR and to Nextcloud admins. Admins need
	 * them without being in HR: on a fresh install nobody is, and an admin has
	 * to pick the HR group first.
	 *
	 * @throws ForbiddenException
	 */
	public function assertCanManageSettings(string $uid): void {
		if (!$this->isHr($uid) && !$this->isAdmin($uid)) {
			throw new ForbiddenException($this->l->t('HR or admin role required'));
		}
	}

	/**
	 * The uids of all HR-group members (recipients for escalation, §5.4).
	 *
	 * An empty result is a misconfiguration, not a normal state: escalation is the
	 * app's last resort for a request nobody else can decide, so with no HR member
	 * to notify those requests sit unanswered and invisible. Nothing downstream can
	 * tell "no HR group" apart from "HR group with no members", and neither can be
	 * fixed from here, so both are logged loudly for the admin.
	 *
	 * @return string[]
	 */
	public function getHrUids(): array {
		$groupId = $this->config->getHrGroup();
		$group = $this->groupManager->get($groupId);
		if ($group === null) {
			$this->logger->error('Absence: the configured HR group does not exist, escalated leave requests will reach nobody', [
				'app' => 'absence',
				'hrGroup' => $groupId,
			]);
			return [];
		}
		$uids = array_map(static fn ($user) => $user->getUID(), $group->getUsers());
		if ($uids === []) {
			$this->logger->error('Absence: the configured HR group is empty, escalated leave requests will reach nobody', [
				'app' => 'absence',
				'hrGroup' => $groupId,
			]);
		}
		return $uids;
	}

	/**
	 * Who hears that someone's sick leave changed (§5.6): their line manager
	 * today and HR, never the person or whoever made the change. On a
	 * confidential category (§5.7) HR alone.
	 *
	 * @return list<string>
	 */
	public function sickLeaveWatchers(LeaveRequest $request, ?string $actorUid): array {
		$employee = $request->getEmployeeUid();
		$manager = $this->isHrOnlyRequest($request) ? null : $this->managerResolver->getManagerUid($employee);
		return array_values(array_unique(array_filter(
			[$manager, ...$this->getHrUids()],
			static fn (?string $uid): bool => $uid !== null && $uid !== $employee && $uid !== $actorUid,
		)));
	}
}
