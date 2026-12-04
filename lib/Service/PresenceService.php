<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\ContractPeriodMapper;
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
 * leave in force covers today, their out-of-office for the current or next
 * leave, and the working days of their contract in their working hours.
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
		private OutOfOfficeSync $outOfOffice,
		private WorkingHoursSync $workingHours,
		private EmployeeService $employees,
		private ContractPeriodMapper $periods,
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
	 * Removes the out-of-office the app set for an account being deleted: the dav
	 * app keeps it otherwise. user_status removes the status itself.
	 */
	public function forget(IUser $user): void {
		$presence = $this->presences->findOrNew($user->getUID());
		$this->step($user->getUID(), 'out-of-office', function () use ($user, $presence): void {
			$this->outOfOffice->sync($user, $this->clock->todayFor($user->getUID()), $presence->getOooRequest(), $presence->getOooSignature(), null, null);
		});
	}

	/**
	 * Reconciles everybody with leave in force that has not ended or a working
	 * pattern, and everybody the app set something for. With the setting off,
	 * that is removing the status and out-of-office it set.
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
			foreach ($this->periods->findEmployeeUids() as $uid) {
				$leave[$uid] ??= [];
			}
			$this->employees->preload(array_map(strval(...), array_keys($leave)));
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
			$this->logger->warning('Absence: could not update the status, out-of-office or working hours of somebody', [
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
			if ($presence->getId() !== null) {
				$this->presences->delete($presence);
			}
			return;
		}
		$today = $this->clock->todayFor($uid);
		$shown = $this->isShownFor($user);
		$next = $shown ? $this->nextLeave($today, $leave ?? $this->requests->findInForceForEmployee($uid)) : null;
		$current = $next !== null && $next->getStartDate() <= $today ? $next : null;

		// Each on its own: one app failing leaves the others in line
		$this->step($uid, 'status', function () use ($user, $presence, $current, $uid): void {
			$presence->setStatusMessage($this->userStatus->sync($user, $presence->getStatusMessage(), $current !== null ? $this->kindOf($uid, $current) : null));
		});
		$this->step($uid, 'out-of-office', function () use ($user, $presence, $next, $today, $uid): void {
			[$request, $signature] = $this->outOfOffice->sync($user, $today, $presence->getOooRequest(), $presence->getOooSignature(), $next, $next !== null ? $this->kindOf($uid, $next) : null);
			$presence->setOooRequest($request);
			$presence->setOooSignature($signature);
		});
		$this->step($uid, 'working hours', function () use ($presence, $shown, $today, $uid): void {
			$presence->setWorkWeekdays($this->workingHours->sync($uid, $presence->getWorkWeekdays(), $shown ? $this->employees->weekdaysOn($uid, $today) : null));
		});
		$this->presences->store($presence);
	}

	private function step(string $uid, string $what, callable $sync): void {
		try {
			$sync();
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: could not update the ' . $what . ' of somebody', [
				'app' => 'absence',
				'employee' => $uid,
				'exception' => $e,
			]);
		}
	}

	/**
	 * Whether the app shows this person's leave and working days in other apps:
	 * while the setting is on, for active employees (§2.2) the app is enabled for.
	 */
	private function isShownFor(IUser $user): bool {
		return $this->config->isPresenceSyncEnabled()
			&& $user->isEnabled()
			&& $this->appManager->isEnabledForUser(ConfigService::APP_ID, $user)
			&& $this->directory->isActive($user->getUID());
	}

	/**
	 * The leave in force covering the day, else the first one after it.
	 *
	 * @param list<LeaveRequest> $leave by start date
	 */
	private function nextLeave(string $day, array $leave): ?LeaveRequest {
		foreach ($leave as $request) {
			if (in_array($request->getStatus(), LeaveRequest::USED_STATUSES, true) && $request->getEndDate() >= $day) {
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
