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
use OCA\Absence\Db\Presence;
use OCA\Absence\Db\PresenceMapper;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Shows the leave of people in other apps (§10.1): their user status while
 * leave in force covers today.
 *
 * Reconciling compares what the leave asks for with what the app set, kept in
 * `absence_presence`, and changes only the difference. It runs for one person
 * after each change of their leave, and for everybody from
 * {@see \OCA\Absence\BackgroundJob\PresenceSyncJob}, which also starts and ends
 * the leave on its days and catches up on what the first missed.
 */
class PresenceService {
	/** Leave types shown as vacation */
	private const VACATION_KEYS = ['annual'];
	/** Leave types shown as sick: sick leave and its confidential kinds (§5.7) */
	private const SICK_KEYS = ['sick', 'doctors_note', 'child_sick', 'work_prohibition'];

	/** @var array<int, string>|null leave type id => key */
	private ?array $typeKeys = null;

	public function __construct(
		private ConfigService $config,
		private LeaveRequestMapper $requests,
		private LeaveTypeMapper $types,
		private PresenceMapper $presences,
		private EmployeeDirectory $directory,
		private IAppManager $appManager,
		private IUserManager $userManager,
		private ClockService $clock,
		private UserStatusSync $userStatus,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Reconciles one person. Never throws: the leave workflow goes on whatever
	 * the other apps do.
	 */
	public function reconcile(string $uid): void {
		$this->reconcileSafely($uid, null, null);
	}

	/**
	 * Reconciles everybody with leave in force that has not ended, and everybody
	 * the app set something for. With the setting off, that is removing what it set.
	 */
	public function reconcileAll(): void {
		$presences = $this->presences->findAllByUid();
		$leave = [];
		if ($this->config->isPresenceSyncEnabled()) {
			// Yesterday on the server: today has not started everywhere yet
			$from = (new \DateTimeImmutable($this->clock->serverToday()))->modify('-1 day')->format('Y-m-d');
			foreach ($this->requests->findInForceBetween($from, '9999-12-31') as $request) {
				$leave[$request->getEmployeeUid()][] = $request;
			}
		}
		foreach (array_keys($presences + $leave) as $uid) {
			$this->reconcileSafely((string)$uid, $presences[$uid] ?? null, $leave[$uid] ?? []);
		}
	}

	/**
	 * @param ?list<LeaveRequest> $leave the person's leave in force by start date, null to read it
	 */
	private function reconcileSafely(string $uid, ?Presence $presence, ?array $leave): void {
		try {
			$this->sync($uid, $presence ?? $this->presences->findOrNew($uid), $leave);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: could not update the status of somebody on leave', [
				'app' => 'absence',
				'employee' => $uid,
				'exception' => $e,
			]);
		}
	}

	/**
	 * @param ?list<LeaveRequest> $leave
	 */
	private function sync(string $uid, Presence $presence, ?array $leave): void {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			// The account went with everything the other apps held for it
			$presence->setStatusMessage(null);
			$this->presences->store($presence);
			return;
		}
		$current = $this->isShownFor($user)
			? $this->leaveOn($this->clock->todayFor($uid), $leave ?? $this->requests->findInForceForEmployee($uid))
			: null;
		$kind = $current !== null ? $this->kindOf($uid, $current) : null;
		$presence->setStatusMessage($this->userStatus->sync($user, $presence->getStatusMessage(), $kind));
		$this->presences->store($presence);
	}

	/**
	 * Whether the app shows this person's leave in other apps: while the setting is
	 * on, for active employees (§2.2) the app is enabled for.
	 */
	private function isShownFor(IUser $user): bool {
		return $this->config->isPresenceSyncEnabled()
			&& $user->isEnabled()
			&& $this->appManager->isEnabledForUser(ConfigService::APP_ID, $user)
			&& $this->directory->isActive($user->getUID());
	}

	/**
	 * @param list<LeaveRequest> $leave by start date
	 */
	private function leaveOn(string $day, array $leave): ?LeaveRequest {
		foreach ($leave as $request) {
			if (in_array($request->getStatus(), LeaveRequest::USED_STATUSES, true)
				&& $request->getStartDate() <= $day && $request->getEndDate() >= $day) {
				return $request;
			}
		}
		return null;
	}

	/** The predefined status a leave shows as */
	private function kindOf(string $uid, LeaveRequest $request): string {
		$key = $this->typeKey($request->getTypeId());
		if (in_array($key, self::VACATION_KEYS, true)) {
			return UserStatusSync::VACATIONING;
		}
		if (in_array($key, self::SICK_KEYS, true) && !$this->config->isSickShownAsOutOfOffice($uid)) {
			return UserStatusSync::SICK_LEAVE;
		}
		return UserStatusSync::OUT_OF_OFFICE;
	}

	private function typeKey(int $typeId): string {
		if ($this->typeKeys === null) {
			$this->typeKeys = [];
			foreach ($this->types->findAll() as $type) {
				$this->typeKeys[(int)$type->getId()] = $type->getKey();
			}
		}
		return $this->typeKeys[$typeId] ?? '';
	}
}
