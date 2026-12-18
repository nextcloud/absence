<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\EmployeeChange;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\ResponseDefinitions;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Everything the profile page shows about someone (§15.2): who they report to,
 * their region code and its holidays, their contract and carry-over rule, sick
 * days and next leave.
 * The person, their manager and HR may read it; only HR sees the history of
 * other people's changes.
 *
 * @psalm-import-type CarryOverOverride from EmployeeService
 * @psalm-import-type Contract from EmployeeService
 * @psalm-import-type AbsenceProfile from ResponseDefinitions
 * @psalm-import-type AbsenceProfileCarryOver from ResponseDefinitions
 * @psalm-import-type AbsenceProfileChange from ResponseDefinitions
 * @psalm-import-type EntitlementFigure from EmployeeService
 * @psalm-import-type AbsenceUserRef from ResponseDefinitions
 */
class ProfileService {
	private const UPCOMING_HOLIDAYS = 2;

	public function __construct(
		private IUserManager $userManager,
		private IUserConfig $userConfig,
		private IAppManager $appManager,
		private PermissionService $permission,
		private ManagerResolver $managers,
		private ConfigService $config,
		private HolidayService $holidays,
		private EmployeeService $employees,
		private LeaveRequestMapper $requests,
		private LeaveTypeMapper $types,
		private ClockService $clock,
		private IL10N $l,
		private RegionSuggestionService $suggestions,
	) {
	}

	/**
	 * An account that does not exist is refused like someone else's profile, so
	 * only HR, who may open them all, learns that there is none.
	 *
	 * @return AbsenceProfile
	 * @throws ForbiddenException|NotFoundException
	 */
	public function get(string $viewer, string $uid): array {
		if (!$this->permission->canViewBalanceOf($viewer, $uid)) {
			throw new ForbiddenException($this->l->t('You may not see this profile'));
		}
		$user = $this->userManager->get($uid);
		if ($user === null) {
			throw new NotFoundException($this->l->t('Employee not found'));
		}
		$isHr = $this->permission->isHr($viewer);
		$managerUid = $this->managers->getManagerUid($uid);
		$personal = $this->config->getPersonalConfig($uid);
		$code = ConfigService::regionCode($personal[ConfigLexicon::KEY_HOLIDAY_COUNTRY], $personal[ConfigLexicon::KEY_HOLIDAY_REGION]);
		$today = $this->clock->userToday();
		$year = (int)substr($today, 0, 4);

		$holidays = $this->holidays->forRegions($code === '' ? [] : [$code], sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year));
		$upcoming = array_values(array_filter($holidays, static fn ($h): bool => $h->getDate() >= $today));

		return [
			'uid' => $uid,
			'displayName' => $user->getDisplayName(),
			'self' => $viewer === $uid,
			'canEditContract' => $isHr,
			// Their manager adjusts their days for a year; HR do it in the editor (§6.1a)
			'canAdjust' => !$isHr && $viewer !== $uid && $this->permission->isManagerOf($viewer, $uid),
			'manager' => $managerUid === null ? null : ['uid' => $managerUid, 'displayName' => $this->displayName($managerUid)],
			'timezone' => $this->userConfig->getValueString($uid, 'core', 'timezone'),
			'contacts' => $this->appManager->isEnabledForUser('contacts'),
			'regionCode' => $code,
			// The change they asked for, to themselves and HR (§7.2)
			'proposedRegion' => $viewer === $uid || $isHr ? $this->config->getProposedRegion($uid) : '',
			'suggestedRegion' => $this->suggestions->suggest($uid, $code),
			// Their own choice, while colleagues may see sick leave at all (§8)
			'sickAsOutOfOffice' => $viewer === $uid && $this->config->colleaguesSeeSickLeave() ? $this->config->isSickShownAsOutOfOffice($uid) : null,
			'holidays' => [
				'year' => $year,
				'count' => count($holidays),
				'upcoming' => array_map(static fn ($h): array => ['date' => $h->getDate(), 'label' => $h->getLabel()],
					array_slice($upcoming, 0, self::UPCOMING_HOLIDAYS)),
				'remaining' => count($upcoming),
			],
			'contract' => $this->employees->getContract($uid),
			'carryOver' => $this->carryOver($this->employees->carryOverOverride($uid)),
			...$this->leave($uid, $year, $today, $isHr),
			'history' => $isHr || $viewer === $uid ? $this->history($uid) : null,
		];
	}

	/**
	 * The carry-over rule HR set for someone, next to the company setting it
	 * replaces, and the year from which a change would apply (§6.2).
	 *
	 * @param ?CarryOverOverride $override
	 * @return AbsenceProfileCarryOver
	 */
	public function carryOver(?array $override): array {
		return [
			'override' => $override,
			'company' => $this->config->getCarryOverRule(),
			'nextRollover' => $this->employees->nextRolloverYear(),
		];
	}

	/**
	 * Sick days this year and the next approved leave. Absences of a
	 * confidential type (§5.7) count for HR only: for everyone else they are
	 * neither the next leave nor sick days, and there are no sick figures at
	 * all when sick leave itself is confidential.
	 *
	 * @return array{sick: ?array{year: int, days: float, times: int}, nextLeave: ?array{id: int, startDate: string, endDate: string, workingDays: float}}
	 */
	private function leave(string $uid, int $year, string $today, bool $viewerIsHr): array {
		$types = [];
		$sickWithheld = false;
		foreach ($this->types->findAll() as $type) {
			if ($type->getHrOnly() && !$viewerIsHr) {
				$sickWithheld = $sickWithheld || $type->getKey() === LeaveType::SICK_KEY;
				continue;
			}
			$types[$type->getId()] = $type;
		}
		$sickDays = 0.0;
		$sickTimes = 0;
		$next = null;
		$approved = $this->requests->findForEmployeesInRange([$uid], sprintf('%04d-01-01', $year), '9999-12-31', [LeaveRequest::STATUS_APPROVED]);
		foreach ($approved as $request) {
			$type = $types[$request->getTypeId()] ?? null;
			if ($type === null) {
				continue;
			}
			if ($type->getKey() === LeaveType::SICK_KEY) {
				if ((int)substr($request->getStartDate(), 0, 4) === $year) {
					$sickDays += $request->getWorkingDays();
					$sickTimes++;
				}
			} elseif ($type->getCountsAgainstBalance() && $request->getEndDate() >= $today
				&& ($next === null || $request->getStartDate() < $next->getStartDate())) {
				$next = $request;
			}
		}
		return [
			'sick' => $sickWithheld ? null : ['year' => $year, 'days' => $sickDays, 'times' => $sickTimes],
			'nextLeave' => $next === null ? null : [
				'id' => $next->getId(),
				'startDate' => $next->getStartDate(),
				'endDate' => $next->getEndDate(),
				'workingDays' => $next->getWorkingDays(),
			],
		];
	}

	/**
	 * The history with names for its uids. A manager change lists the managers
	 * before and after as people; a deleted account among them has an empty uid.
	 * A change of vacation days names its leave type.
	 *
	 * @param ?array{0: \DateTime, 1: \DateTime} $between all changes between two instants, else the latest 100
	 * @return list<AbsenceProfileChange>
	 */
	public function history(string $uid, ?array $between = null): array {
		$names = [];
		$name = function (string $uid) use (&$names): string {
			return $names[$uid] ??= $this->displayName($uid);
		};
		/** @var \Closure(list<?string>): list<AbsenceUserRef> $people */
		$people = fn (array $uids): array => array_map(fn (?string $uid): array => [
			'uid' => $uid ?? '',
			'displayName' => $uid === null ? $this->l->t('Deleted account') : $name($uid),
		], $uids);
		$labels = null;
		/** @var \Closure(EntitlementFigure): array{year: int, typeId: int, typeLabel: string, figure: 'base_days'|'carry_over_days'|'manual_adjustment', days: float} $figure */
		$figure = function (array $figure) use (&$labels): array {
			$labels ??= array_column(array_map(static fn (LeaveType $type): array => [$type->getId(), $type->getLabel()], $this->types->findAll()), 1, 0);
			return [...$figure, 'typeLabel' => (string)($labels[$figure['typeId']] ?? '')];
		};
		// psalm merges the shapes of a union, so each field is spelled out
		return array_map(static function (array $change) use ($name, $people, $figure): array {
			$actor = $change['actor'];
			$actorName = $actor === null ? null : $name($actor);
			if ($change['field'] === EmployeeChange::MANAGER) {
				/** @var array{field: 'manager', actor: ?string, before: list<?string>, after: list<?string>, createdAt: string} $change */
				return [
					'field' => $change['field'],
					'actor' => $actor,
					'before' => $people($change['before']),
					'after' => $people($change['after']),
					'createdAt' => $change['createdAt'],
					'actorName' => $actorName,
				];
			}
			if ($change['field'] === EmployeeChange::CARRYOVER) {
				/** @var array{field: 'carryover', actor: ?string, before: ?CarryOverOverride, after: ?CarryOverOverride, createdAt: string} $change */
				return [...$change, 'actorName' => $actorName];
			}
			if ($change['field'] === EmployeeChange::ENTITLEMENT) {
				/** @var array{field: 'entitlement', actor: ?string, before: EntitlementFigure, after: EntitlementFigure, createdAt: string} $change */
				return [
					'field' => $change['field'],
					'actor' => $actor,
					'before' => $figure($change['before']),
					'after' => $figure($change['after']),
					'createdAt' => $change['createdAt'],
					'actorName' => $actorName,
				];
			}
			if ($change['field'] === EmployeeChange::REGION) {
				/** @var array{field: 'region', actor: ?string, before: string, after: string, createdAt: string} $change */
				return [...$change, 'actorName' => $actorName];
			}
			/** @var array{field: 'contract', actor: ?string, before: Contract, after: Contract, createdAt: string} $change */
			return [...$change, 'actorName' => $actorName];
		}, $this->employees->history($uid, $between));
	}

	private function displayName(string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $this->l->t('Deleted account');
	}
}
