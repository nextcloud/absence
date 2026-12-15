<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;

/**
 * Whether a manager on leave can still decide a request in time (§5.4a). A
 * request goes to HR early only when its leave starts before the manager is
 * back and had the escalation window to decide; otherwise it waits for them,
 * and the window counts from the day they are back.
 */
class ManagerAvailability {
	/** Back-to-back absences followed at most this many times */
	private const MAX_CHAIN = 10;

	public function __construct(
		private LeaveRequestMapper $requestMapper,
		private ConfigService $config,
	) {
	}

	/**
	 * The last day of the manager's leave covering $today, following leave that
	 * picks up again on the next working day. Null when they are not away, and
	 * '' when they are away with no end date (open-ended sick leave).
	 */
	public function awayUntil(string $managerUid, string $today): ?string {
		$covering = $this->requestMapper->findApprovedCovering($managerUid, $today);
		if ($covering === null) {
			return null;
		}
		for ($i = 0; $i < self::MAX_CHAIN; $i++) {
			if ($covering->getOpenEnded()) {
				return '';
			}
			$next = $this->requestMapper->findApprovedCovering($managerUid, self::nextWorkingDay($covering->getEndDate()));
			if ($next === null) {
				break;
			}
			$covering = $next;
		}
		return $covering->getEndDate();
	}

	/**
	 * Whether a request should go to HR now: there is no manager, or they are
	 * away and the leave starts before they are back and had the window to
	 * decide.
	 */
	public function needsHrNow(?string $managerUid, LeaveRequest $request, string $today): bool {
		if ($managerUid === null) {
			return true;
		}
		$until = $this->awayUntil($managerUid, $today);
		if ($until === null) {
			return false;
		}
		return $until === '' || $request->getStartDate() <= $this->decisionDeadline($until);
	}

	/**
	 * The day the window of a request starts: when it was made, or the last
	 * day of the manager's leave that ended since, whichever is later.
	 */
	public function windowStart(string $managerUid, string $createdDay, string $today): string {
		return $this->requestMapper->findLatestApprovedEndBetween($managerUid, $createdDay, $today) ?? $createdDay;
	}

	/** The last day a manager back from leave ending on $until has to decide */
	public function decisionDeadline(string $until): string {
		return self::addWorkingDays($until, max(1, $this->config->getEscalationWindowDays()));
	}

	private static function nextWorkingDay(string $day): string {
		return self::addWorkingDays($day, 1);
	}

	/** Mon–Fri, like the escalation window (§5.4) */
	public static function addWorkingDays(string $day, int $days): string {
		$date = new \DateTimeImmutable($day);
		while ($days > 0) {
			$date = $date->modify('+1 day');
			if ((int)$date->format('N') <= 5) {
				$days--;
			}
		}
		return $date->format('Y-m-d');
	}
}
