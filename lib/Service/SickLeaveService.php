<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\Attachment;
use OCA\Absence\Db\AttachmentMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * What happens to sick leave after it is reported (§5.6). Nobody is expected to
 * log in while sick: open-ended sick leave grows by a day until somebody says
 * the person is back, the manager hears when someone is expected back, and the
 * manager and HR confirm every few days that open-ended sick leave goes on.
 *
 * The person, their current line manager and HR may say they are back or move
 * the end; only the manager and HR confirm. A confidential category (§5.7) is
 * HR's alone, as everywhere else.
 *
 * @psalm-import-type AbsenceSickToday from ResponseDefinitions
 */
class SickLeaveService {
	/** Sick leave that ended longer ago than this no longer tells the manager the person is back */
	private const BACK_WITHIN_DAYS = 60;

	public function __construct(
		private LeaveRequestMapper $requests,
		private LeaveTypeMapper $types,
		private RequestService $requestService,
		private PermissionService $permission,
		private ManagerResolver $managers,
		private WorkingDayCounter $workingDays,
		private NotificationService $notifications,
		private ClockService $clock,
		private ConfigService $config,
		private IL10N $l,
		private LoggerInterface $logger,
		private IUserConfig $userConfig,
		private AttachmentMapper $attachments,
		private IUserManager $userManager,
	) {
	}

	/**
	 * Who is off sick today (§5.6): everybody for HR, their reports for a
	 * manager, nobody for anyone else. A confidential category is HR's alone.
	 * The manager sees whether the doctor's note was provided to HR, never the
	 * note: documents stay with the person and HR.
	 *
	 * @return list<AbsenceSickToday>
	 */
	public function offSickToday(string $actorUid): array {
		$isHr = $this->permission->isHr($actorUid);
		$reports = $isHr ? [] : $this->managers->getDirectReports($actorUid);
		if (!$isHr && $reports === []) {
			return [];
		}
		$types = [];
		foreach ($this->types->findAll() as $type) {
			if (RequestService::isSickLeave($type) && ($isHr || !$type->getHrOnly())) {
				$types[(int)$type->getId()] = $type;
			}
		}
		$today = $this->clock->serverToday();
		$sick = array_values(array_filter(
			$this->requests->findInForceBetween($today, $today),
			static fn (LeaveRequest $r): bool => $r->getStatus() === LeaveRequest::STATUS_APPROVED
				&& isset($types[$r->getTypeId()])
				&& ($isHr || in_array($r->getEmployeeUid(), $reports, true)),
		));
		$withNote = $this->withNote($sick);
		return array_map(fn (LeaveRequest $r): array => [
			'requestId' => (int)$r->getId(),
			'employeeUid' => $r->getEmployeeUid(),
			'employeeName' => $this->userManager->getDisplayName($r->getEmployeeUid()) ?? $r->getEmployeeUid(),
			'typeId' => $r->getTypeId(),
			'startDate' => $r->getStartDate(),
			'endDate' => $r->getEndDate(),
			'openEnded' => $r->getOpenEnded(),
			'hasNote' => isset($withNote[(int)$r->getId()]),
		], $sick);
	}

	/**
	 * A day after sick leave was reported, the person is reminded to add the
	 * doctor's note when none is attached yet (§5.6). Not for sick leave HR
	 * recorded, who have the note then, nor for confidential categories.
	 */
	public function remindNotes(\DateTimeInterface $after, \DateTimeInterface $before): void {
		$typeIds = array_map(
			static fn (LeaveType $type): int => (int)$type->getId(),
			array_values(array_filter($this->types->findAll(), static fn (LeaveType $type): bool => RequestService::isSickLeave($type) && !$type->getHrOnly())),
		);
		if ($typeIds === []) {
			return;
		}
		$reported = $this->requests->findApprovedCreatedBetween($after, $before, $typeIds);
		$withNote = $this->withNote($reported);
		foreach ($reported as $request) {
			if (isset($withNote[(int)$request->getId()]) || $this->permission->isHr((string)$request->getDecidedBy())) {
				continue;
			}
			$this->notifications->notifySickNoteMissing($request);
		}
	}

	/**
	 * @param list<LeaveRequest> $requests
	 * @return array<int, int> the ids of those with a file attached, as keys
	 */
	private function withNote(array $requests): array {
		if ($requests === []) {
			return [];
		}
		return array_flip(array_map(
			static fn (Attachment $a): int => $a->getRequestId(),
			$this->attachments->findForRequests(array_map(static fn (LeaveRequest $r): int => (int)$r->getId(), $requests)),
		));
	}

	/**
	 * The person is back: their sick leave ends the day before $firstDayBack,
	 * their today when it is null. Only sick leave with no end date: the
	 * other ends on its own, and HR corrects it if it was shorter.
	 *
	 * @throws ConflictException|ForbiddenException|NotFoundException|ValidationException
	 */
	public function back(string $actorUid, int $id, ?string $firstDayBack): LeaveRequest {
		[$request] = $this->sickLeaveFor($actorUid, $id, managerOnly: false);
		if (!$request->getOpenEnded()) {
			throw new ConflictException($this->l->t('This sick leave has an end date. If it ended earlier, ask HR to correct it.'));
		}
		$firstDayBack ??= $this->clock->todayFor($request->getEmployeeUid());
		$back = \DateTimeImmutable::createFromFormat('!Y-m-d', $firstDayBack);
		if ($back === false || $back->format('Y-m-d') !== $firstDayBack) {
			throw new ValidationException($this->l->t('Invalid date: %s', [$firstDayBack]));
		}
		$end = $back->modify('-1 day')->format('Y-m-d');
		if ($end < $request->getStartDate()) {
			throw new ValidationException($this->l->t('The first day back must come after the first sick day. To take the sick leave back, cancel it.'));
		}
		$request = $this->requestService->rescheduleSickLeave($actorUid, $request, $end, false, $this->count($request, $end));
		$this->notifications->notifySickBack($request, $this->toTell($request, $actorUid, withHr: true));
		return $request;
	}

	/**
	 * The person is still sick: the leave now ends on $until, or runs on with
	 * no known end when $until is null.
	 *
	 * @throws ConflictException|ForbiddenException|NotFoundException|ValidationException
	 */
	public function extend(string $actorUid, int $id, ?string $until): LeaveRequest {
		[$request] = $this->sickLeaveFor($actorUid, $id, managerOnly: false);
		$end = $until ?? max($request->getEndDate(), $this->clock->todayFor($request->getEmployeeUid()));
		$request = $this->requestService->rescheduleSickLeave($actorUid, $request, $end, $until === null, $this->count($request, $end));
		$this->notifications->dismissSickFollowUps((int)$request->getId());
		if ($until === null) {
			$this->notifications->notifySickLeaveOpen($request);
		}
		$this->notifications->notifySickChanged($request, NotificationService::SUBJECT_SICK_DATES_CHANGED, $this->toTell($request, $actorUid, withHr: true));
		return $request;
	}

	/**
	 * The manager or HR say open-ended sick leave still goes on: they are asked
	 * again after the confirmation period.
	 *
	 * @throws ConflictException|ForbiddenException|NotFoundException|ValidationException
	 */
	public function confirm(string $actorUid, int $id): LeaveRequest {
		[$request] = $this->sickLeaveFor($actorUid, $id, managerOnly: true);
		if (!$request->getOpenEnded()) {
			throw new ConflictException($this->l->t('This sick leave has an end date, there is nothing to confirm.'));
		}
		$request->setConfirmedAt($this->clock->now());
		$request = $this->requests->update($request);
		$this->notifications->dismissSickFollowUps((int)$request->getId());
		$this->logger->info('Absence action: sick_leave_confirmed', ['app' => 'absence', 'action' => 'sick_leave_confirmed', 'actor' => $actorUid, 'requestId' => $request->getId()]);
		return $request;
	}

	/**
	 * Open-ended sick leave that ended before today now ends today (§5.6), so
	 * the calendars, the status and the out-of-office keep showing it.
	 *
	 * @return int how many moved
	 */
	public function rollForward(): int {
		$moved = 0;
		foreach ($this->requests->findOpenEnded() as $request) {
			$today = $this->clock->todayFor($request->getEmployeeUid());
			if ($request->getEndDate() >= $today) {
				continue;
			}
			try {
				$this->requestService->rescheduleSickLeave(null, $request, $today, true, $this->count($request, $today));
				$moved++;
			} catch (\Throwable $e) {
				// One that cannot move, say other leave booked from today, must not stop the others
				$this->logger->warning('Absence: could not extend open-ended sick leave', ['exception' => $e, 'requestId' => $request->getId()]);
			}
		}
		return $moved;
	}

	/**
	 * Once a day: the manager hears who is expected back today, on their first
	 * working day after the sick leave with no other leave, and the manager
	 * and HR are asked about open-ended sick leave nobody confirmed for a while.
	 * $daysSinceLastRun lets a run after a missed day still ask what fell due in
	 * between, once.
	 */
	public function followUps(int $daysSinceLastRun = 1): void {
		$sickTypeIds = array_map(
			static fn (LeaveType $type): int => (int)$type->getId(),
			array_values(array_filter($this->types->findAll(), RequestService::isSickLeave(...))),
		);
		$today = $this->clock->serverToday();
		$since = (new \DateTimeImmutable($today))->modify('-' . self::BACK_WITHIN_DAYS . ' days')->format('Y-m-d');
		$yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
		/** @var array<string, LeaveRequest> $lastEnded the sick leave of each person that ended last */
		$lastEnded = [];
		foreach ($this->requests->findApprovedEndingBetween($since, $yesterday, $sickTypeIds) as $request) {
			$uid = $request->getEmployeeUid();
			if (!isset($lastEnded[$uid]) || $request->getEndDate() > $lastEnded[$uid]->getEndDate()) {
				$lastEnded[$uid] = $request;
			}
		}
		foreach ($lastEnded as $request) {
			if ($this->firstDayBack($request, $today) !== $today) {
				continue;
			}
			$manager = $this->toTell($request, null, withHr: false);
			foreach ($manager !== [] ? $manager : $this->toTell($request, null, withHr: true) as $uid) {
				$this->notifications->notifySickExpectedBack($request, $uid);
			}
		}

		$this->alertLongSickLeave();

		$every = $this->config->getSickConfirmDays();
		if ($every === 0) {
			return;
		}
		$now = $this->clock->now();
		foreach ($this->requests->findOpenEnded() as $request) {
			$since = $request->getConfirmedAt() ?? $request->getCreatedAt();
			$days = (int)$since->diff($now)->days;
			// A multiple of the period passed since the last run
			if ($days >= $every && intdiv($days, $every) > intdiv(max(0, $days - $daysSinceLastRun), $every)) {
				$this->notifications->notifySickStillOpen($request, $this->toTell($request, null, withHr: true));
			}
		}
	}

	/**
	 * HR and the manager hear when someone's sick leave within the last 12
	 * months reaches the configured number of weeks, counted in calendar days
	 * of plain sick leave like the sick leave report; once a year per person.
	 * A return-to-work talk is due then in some countries. Only while the
	 * person is still on sick leave: sick leave that ended tells nobody.
	 */
	private function alertLongSickLeave(): void {
		$weeks = $this->config->getSickAlertWeeks();
		if ($weeks === 0) {
			return;
		}
		$sickIds = array_map(
			static fn (LeaveType $type): int => (int)$type->getId(),
			array_values(array_filter($this->types->findAll(), static fn (LeaveType $type): bool => $type->getKey() === LeaveType::SICK_KEY)),
		);
		$today = new \DateTimeImmutable($this->clock->serverToday());
		$from = $today->modify('-1 year +1 day');
		$days = [];
		$ongoing = [];
		foreach ($this->requests->findInForceBetween($from->format('Y-m-d'), $today->format('Y-m-d')) as $request) {
			if (!in_array($request->getTypeId(), $sickIds, true)) {
				continue;
			}
			$uid = $request->getEmployeeUid();
			$start = max(new \DateTimeImmutable($request->getStartDate()), $from);
			$end = new \DateTimeImmutable($request->getEndDate());
			$days[$uid] = ($days[$uid] ?? 0) + (int)$start->diff(min($end, $today))->days + 1;
			if ($end >= $today) {
				$ongoing[$uid] = $request;
			}
		}
		foreach ($ongoing as $uid => $request) {
			if ($days[$uid] < $weeks * 7) {
				continue;
			}
			$alerted = $this->userConfig->getValueString($uid, ConfigService::APP_ID, ConfigLexicon::KEY_SICK_ALERTED_ON);
			if ($alerted !== '' && $alerted > $from->format('Y-m-d')) {
				continue;
			}
			$this->userConfig->setValueString($uid, ConfigService::APP_ID, ConfigLexicon::KEY_SICK_ALERTED_ON, $today->format('Y-m-d'));
			$this->notifications->notifyLongSickLeave($request, $this->toTell($request, null, withHr: true));
		}
	}

	/**
	 * Approved sick leave the actor may follow up.
	 *
	 * @return array{LeaveRequest, LeaveType}
	 * @throws ConflictException|ForbiddenException|NotFoundException
	 */
	private function sickLeaveFor(string $actorUid, int $id, bool $managerOnly): array {
		$request = $this->requestService->get($actorUid, $id);
		$type = $this->types->find($request->getTypeId());
		// Who may, first: somebody who may not learns nothing about the request
		$employee = $request->getEmployeeUid();
		$isHr = $this->permission->isHr($actorUid);
		$isManager = $this->managers->getManagerUid($employee) === $actorUid;
		$isEmployee = $actorUid === $employee && !$managerOnly;
		// HR's own sick leave is followed up by their manager and the rest of HR
		$allowed = $type->getHrOnly()
			? $isHr && $actorUid !== $employee
			: $isManager || $isEmployee || ($isHr && ($actorUid !== $employee || !$managerOnly));
		if (!$allowed) {
			throw new ForbiddenException($this->l->t('Not allowed to change this sick leave'));
		}
		if (!RequestService::isSickLeave($type)) {
			throw new ConflictException($this->l->t('This is not sick leave.'));
		}
		if ($request->getStatus() !== LeaveRequest::STATUS_APPROVED) {
			throw new ConflictException($this->l->t('This sick leave is no longer in force.'));
		}
		return [$request, $type];
	}

	/**
	 * The first working day after the sick leave that the person has no other
	 * leave on, up to $until; null when there is none until then.
	 */
	private function firstDayBack(LeaveRequest $request, string $until): ?string {
		$uid = $request->getEmployeeUid();
		$after = (new \DateTimeImmutable($request->getEndDate()))->modify('+1 day')->format('Y-m-d');
		$off = [];
		foreach ($this->requests->findOverlapping($uid, $after, $until) as $leave) {
			$day = new \DateTimeImmutable(max($after, $leave->getStartDate()));
			$last = new \DateTimeImmutable(min($until, $leave->getEndDate()));
			for (; $day <= $last; $day = $day->modify('+1 day')) {
				$off[$day->format('Y-m-d')] = true;
			}
		}
		foreach ($this->workingDays->days($uid, $after, $until) as $day) {
			if (!isset($off[$day])) {
				return $day;
			}
		}
		return null;
	}

	/** The working days of the sick leave if it ended on $end; at least one, which the person was off. */
	private function count(LeaveRequest $request, string $end): float {
		return (float)max(1, $this->workingDays->count($request->getEmployeeUid(), $request->getStartDate(), $end));
	}

	/**
	 * The current line manager, and HR, minus the person and whoever acted.
	 *
	 * @return list<string>
	 */
	private function toTell(LeaveRequest $request, ?string $actorUid, bool $withHr): array {
		$employee = $request->getEmployeeUid();
		return array_values(array_unique(array_filter(
			[$this->managers->getManagerUid($employee), ...($withHr ? $this->permission->getHrUids() : [])],
			static fn (?string $uid): bool => $uid !== null && $uid !== $employee && $uid !== $actorUid,
		)));
	}
}
