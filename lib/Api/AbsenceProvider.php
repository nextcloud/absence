<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Api;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\Db\Holiday;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\LeaveVisibility;
use OCA\Absence\Service\PersonalDefaultsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;

class AbsenceProvider implements IAbsenceProvider {
	public function __construct(
		private LeaveRequestMapper $requestMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private PersonalDefaultsService $personalDefaults,
		private HolidayService $holidays,
		private EmployeeService $employees,
		private ConfigService $config,
		private EmployeeDirectory $directory,
		private LeaveVisibility $visibility,
		private IEventDispatcher $dispatcher,
		private ClockService $clock,
	) {
	}

	/** Oracle refuses more than 1000 values in an IN () list */
	private const CHUNK = 1000;
	private const MAX_AVAILABILITY_DAYS = 366;

	#[\Override]
	public function getWorkingDaysSettings(string $userId): array {
		$defaults = $this->personalDefaults->resolve($userId);
		$weekdays = array_values(array_unique(array_filter(
			array_map('intval', explode(',', (string)$defaults['workWeekdays'])),
			static fn (int $day): bool => $day >= 1 && $day <= 7,
		)));
		sort($weekdays);
		return [
			'workWeekdays' => $weekdays,
			'holidayCountry' => $defaults['holidayCountry'] !== '' ? strtoupper((string)$defaults['holidayCountry']) : null,
			'holidayRegion' => $defaults['holidayRegion'] !== '' ? strtoupper((string)$defaults['holidayRegion']) : null,
		];
	}

	#[\Override]
	public function getPublicHolidays(array $regionCodes, string $from, string $to): array {
		return array_map(static fn (Holiday $h): array => [
			'date' => $h->getDate(),
			'region' => $h->getRegion(),
			'label' => $h->getLabel(),
		], $this->holidays->forRegions($regionCodes, $from, $to));
	}

	#[\Override]
	public function getAvailability(array $userIds, string $from, string $to): array {
		self::assertAvailabilityRange($from, $to);
		$userIds = $this->directory->filterActive(array_values(array_unique($userIds)));
		if ($userIds === []) {
			return [];
		}
		$this->employees->preload($userIds);
		$regions = $this->config->getRegionCodes();
		/** @var array<string, array<string, true>> $holidays region code => days off */
		$holidays = [];
		/** @var array<string, array<string, true>> $leave user => days of approved leave */
		$leave = [];
		foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
			foreach ($this->requestMapper->findForEmployeesInRange($chunk, $from, $to, LeaveRequest::USED_STATUSES) as $request) {
				foreach (self::days(max($from, substr($request->getStartDate(), 0, 10)), min($to, substr($request->getEndDate(), 0, 10))) as $day) {
					$leave[$request->getEmployeeUid()][$day] = true;
				}
			}
		}
		$today = $this->clock->serverToday();
		$availability = [];
		foreach ($userIds as $userId) {
			$contract = $this->employees->getContract($userId);
			$code = $regions[$userId] ?? '';
			$holidays[$code] ??= array_fill_keys(array_map(
				static fn (Holiday $holiday): string => $holiday->getDate(),
				$this->holidays->forRegions($code === '' ? [] : [$code], $from, $to),
			), true);
			foreach (self::days($from, $to) as $day) {
				$availability[$userId][$day] = self::worksOn($contract, $day, $today)
					&& !isset($holidays[$code][$day])
					&& !isset($leave[$userId][$day]);
			}
		}
		return $availability;
	}

	#[\Override]
	public function getWorkingTimeShares(string $appId, array $userIds): array {
		if (!in_array($appId, $this->config->getWorkingTimeApps(), true)) {
			return [];
		}
		$userIds = $this->directory->filterActive(array_values(array_unique($userIds)));
		if ($userIds === []) {
			return [];
		}
		$this->employees->preload($userIds);
		$shares = [];
		foreach ($userIds as $userId) {
			$shares[$userId] = [];
			$last = false;
			foreach ($this->employees->getContract($userId)['periods'] as $period) {
				// A new period that only changes the weekdays would tell them
				if ($period['percent'] !== $last) {
					$shares[$userId][$period['from']] = $period['percent'];
					$last = $period['percent'];
				}
			}
		}
		$this->dispatcher->dispatchTyped(Operation::WorkingTimeRead->event(
			'Working time percentage of %s read by the app %s', ['userIds' => implode(', ', $userIds), 'appId' => $appId],
		));
		return $shares;
	}

	/**
	 * Whether the contract has the day as a working day. A future end date is not
	 * used: it stays with the person, their manager and HR (§6.4), so after it
	 * the last period goes on. Once it has passed the person has left, and the
	 * days after it are not working days.
	 *
	 * @param array{start: ?string, end: ?string, periods: list<array{from: string, weekdays: list<int>, percent: ?int}>} $contract
	 */
	private static function worksOn(array $contract, string $day, string $today): bool {
		if ($contract['start'] === null || $day < $contract['start']
			|| ($contract['end'] !== null && $contract['end'] < $today && $day > $contract['end'])) {
			return false;
		}
		$current = null;
		foreach ($contract['periods'] as $period) {
			if ($period['from'] <= $day) {
				$current = $period;
			}
		}
		return $current !== null && in_array((int)(new \DateTimeImmutable($day))->format('N'), $current['weekdays'], true);
	}

	private static function assertAvailabilityRange(string $from, string $to): void {
		$first = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
		$last = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);
		if ($first === false || $last === false || $first->format('Y-m-d') !== $from || $last->format('Y-m-d') !== $to) {
			throw new \InvalidArgumentException('Days are Y-m-d dates');
		}
		if ($first > $last || $first->diff($last)->days >= self::MAX_AVAILABILITY_DAYS) {
			throw new \InvalidArgumentException('From must not be after to, and the range is at most ' . self::MAX_AVAILABILITY_DAYS . ' days');
		}
	}

	/**
	 * @return list<string> every day of [$from, $to], Y-m-d
	 */
	private static function days(string $from, string $to): array {
		$days = [];
		for ($day = new \DateTimeImmutable($from); $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
			$days[] = $day->format('Y-m-d');
		}
		return $days;
	}

	/**
	 * Map a request to the public shape, naming its type only as colleagues
	 * see it (§8, §14b).
	 *
	 * @param array<string,mixed>|null $fields overrides, e.g. the dates before an edit
	 */
	public function toAbsence(LeaveRequest $request, #[\SensitiveParameter] ?array $fields = null): Absence {
		$type = $this->visibleType((int)($fields['typeId'] ?? $request->getTypeId()), $request->getEmployeeUid());
		return new Absence(
			(int)$request->getId(),
			$request->getEmployeeUid(),
			substr((string)($fields['startDate'] ?? $request->getStartDate()), 0, 10),
			substr((string)($fields['endDate'] ?? $request->getEndDate()), 0, 10),
			(float)($fields['workingDays'] ?? $request->getWorkingDays()),
			self::status($request->getStatus()),
			$type?->getKey(),
			$type?->getLabel(),
		);
	}

	public static function status(string $status): string {
		return match (true) {
			in_array($status, LeaveRequest::USED_STATUSES, true) => Absence::STATUS_APPROVED,
			in_array($status, LeaveRequest::PENDING_STATUSES, true) => Absence::STATUS_PENDING,
			default => Absence::STATUS_CLOSED,
		};
	}

	/**
	 * The type when colleagues see it as "Vacation" or "Sick", null when they
	 * see "Absent" ({@see LeaveVisibility}).
	 */
	private function visibleType(int $typeId, string $uid): ?LeaveType {
		if ($this->visibility->shownAs($typeId, $uid) === LeaveVisibility::ABSENT) {
			return null;
		}
		try {
			return $this->leaveTypeMapper->find($typeId);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
