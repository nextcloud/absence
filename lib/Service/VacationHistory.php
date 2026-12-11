<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Db\EntitlementEventMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\ResponseDefinitions;
use OCP\IL10N;

/**
 * Someone's vacation year by year (§6.1): what they had, what was carried in
 * and what of it expired, the adjustments, what they took and what was left.
 * For whoever may see their balance; the notes of the adjustments only for
 * HR, as the entitlement history (§3.7b).
 *
 * @psalm-import-type AbsenceVacationYear from ResponseDefinitions
 */
class VacationHistory {
	public function __construct(
		private BalanceService $balances,
		private EntitlementEventMapper $events,
		private PermissionService $permission,
		private IL10N $l,
	) {
	}

	/**
	 * Every year of the contract with vacation days set, and the current one, the newest first.
	 *
	 * @return list<AbsenceVacationYear>
	 * @throws ForbiddenException
	 */
	public function forEmployee(string $viewer, string $uid): array {
		if (!$this->permission->canViewBalanceOf($viewer, $uid)) {
			throw new ForbiddenException($this->l->t('Not allowed to view this balance'));
		}
		$withNotes = $this->permission->isHr($viewer);

		$events = [];
		// oldest first, as they happened
		foreach (array_reverse($this->events->findForEmployee($uid)) as $event) {
			$events[$event->getEntitlementId()][] = $event;
		}

		$years = [];
		$currentYear = $this->balances->currentYear();
		foreach ($this->balances->getBalance($uid)['balances'] as $row) {
			// 0 days is how HR leaves out a year without clean figures
			if ($row['typeKey'] !== LeaveType::ANNUAL_KEY || $row['baseDays'] === 0.0) {
				continue;
			}
			// Only the years HR has vacation days for: a past year with leave but none stored
			// would show a fallback figure nobody entered. The current year shows the
			// default its balance counts with, like the JSON export does.
			if ($row['entitlementId'] === null && $row['year'] !== $currentYear) {
				continue;
			}
			// Days stored for a year the contract does not cover, like one before somebody started
			if (!$this->balances->isEmployedIn($uid, $row['year'])) {
				continue;
			}
			$expired = 0.0;
			$adjustments = [];
			foreach ($events[$row['entitlementId']] ?? [] as $event) {
				$delta = $event->getNewValue() - $event->getOldValue();
				if ($event->getField() === EntitlementEvent::FIELD_CARRY_OVER_DAYS && $event->getActorUid() === EntitlementEvent::ACTOR_SYSTEM && $delta < 0) {
					// The carry-over expiry; the rollover only ever sets it
					$expired -= $delta;
				} elseif ($event->getField() === EntitlementEvent::FIELD_MANUAL_ADJUSTMENT) {
					$adjustments[] = [
						'days' => round($delta, 1),
						'note' => $withNotes ? $event->getNote() : null,
						'date' => $event->getCreatedAt()->format('Y-m-d'),
					];
				}
			}
			$years[] = [
				'year' => $row['year'],
				'baseDays' => $row['baseDays'],
				'carriedIn' => round($row['carryOverDays'] + $expired, 1),
				'expired' => round($expired, 1),
				'adjustment' => $row['manualAdjustment'],
				'adjustments' => $adjustments,
				'used' => $row['used'],
				'pending' => $row['pending'],
				'left' => $row['available'],
			];
		}
		usort($years, static fn (array $a, array $b): int => $b['year'] <=> $a['year']);
		return $years;
	}
}
