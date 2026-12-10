<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveRequestMapper;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Assembles the "who am I" payload the SPA needs on boot: role flags, region and
 * navigation badge counts.
 */
class SessionService {
	public function __construct(
		private IUserSession $userSession,
		private IUserManager $userManager,
		private PermissionService $permission,
		private EmployeeDirectory $directory,
		private ManagerResolver $managerResolver,
		private LeaveRequestMapper $requestMapper,
		private PersonalDefaultsService $personalDefaults,
		private ConfigService $config,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getSessionInfo(): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return ['uid' => null];
		}
		$uid = $user->getUID();
		$isHr = $this->permission->isHr($uid);
		$reports = $this->managerResolver->getDirectReports($uid);
		$isManager = $reports !== [];
		$managerUid = $this->managerResolver->getManagerUid($uid);
		$defaults = $this->personalDefaults->resolve($uid);

		return [
			'uid' => $uid,
			'workWeekdays' => $defaults['workWeekdays'],
			'holidayCountry' => $defaults['holidayCountry'],
			'holidayRegion' => $defaults['holidayRegion'],
			'displayName' => $user->getDisplayName(),
			'isHr' => $isHr,
			// Until an employees group is chosen the app only says so (§12)
			'configured' => $this->config->isConfigured(),
			// Outside the employees group the app only says so (§2.2)
			'isEmployee' => $this->directory->isEmployee($uid),
			'canEditHolidays' => $this->permission->canEditHolidays($uid),
			'holidaysEveryoneEdits' => $this->config->canEveryoneEditHolidays(),
			'isAdmin' => $this->permission->isAdmin($uid),
			'handbookUrl' => $this->config->getHandbookUrl(),
			// The HR handbook link is not a secret, but only HR is shown it
			'hrHandbookUrl' => $isHr ? $this->config->getHrHandbookUrl() : '',
			'isManager' => $isManager,
			'managerUid' => $managerUid,
			'managerName' => $managerUid !== null ? ($this->userManager->getDisplayName($managerUid) ?? $managerUid) : null,
			// Bare COUNT(*) queries: this payload is fetched on every page load and
			// after every action, so it must not hydrate rows it only counts.
			'pendingApprovals' => $this->requestMapper->countPendingForEmployees($reports),
			'escalatedCount' => $isHr ? $this->requestMapper->countEscalated() : 0,
			'maxAttachmentBytes' => AttachmentService::MAX_SIZE_BYTES,
			// The "I'm sick" button (§5.6)
			'canReportSick' => $this->config->canEmployeesReportSick() && $this->directory->isEmployee($uid),
			// Whose sick leave a manager may record (§5.6)
			'sickReports' => $this->config->canEmployeesReportSick()
				? array_map(fn (string $report): array => ['uid' => $report, 'displayName' => $this->userManager->getDisplayName($report) ?? $report], $reports)
				: [],
			'sickReportDaysBack' => $this->config->getSickReportDaysBack(),
		];
	}
}
