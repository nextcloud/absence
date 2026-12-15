<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\BackgroundJob;

use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\ManagerAvailability;
use OCA\Absence\Service\ManagerResolver;
use OCA\Absence\Service\RequestService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Escalates pending requests a manager has not acted on within the configured
 * window (spec §5.4). Runs hourly.
 */
class EscalationJob extends TimedJob {
	use WorkingDaysTrait;

	public function __construct(
		ITimeFactory $time,
		private ClockService $clock,
		private LeaveRequestMapper $requestMapper,
		private RequestService $requestService,
		private ConfigService $config,
		private LoggerInterface $logger,
		private ManagerResolver $managerResolver,
		private ManagerAvailability $availability,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$window = max(1, $this->config->getEscalationWindowDays());
		// Deliberately the server's timezone, not a user's: this decides which
		// requests are due across the whole company, and there is no user to ask.
		$today = $this->clock->serverNow()->setTime(0, 0);
		$todayIso = $today->format('Y-m-d');
		$cutoff = $this->subtractWorkingDays($today, $window)->format('Y-m-d');
		// The manager is the employee's manager today (§2.1). A request left with
		// none, because the manager's account was removed, disabled or unassigned
		// after it was made, has nobody to wait for and goes to HR on this run.
		$pending = $this->requestMapper->findPendingOlderThan($this->clock->serverNow());
		$managers = $this->managerResolver->getManagerUidsOf(array_values(array_unique(array_map(
			static fn ($request): string => $request->getEmployeeUid(),
			$pending,
		))));
		/** @var array<string,bool> $away manager => on leave today */
		$away = [];
		foreach ($pending as $request) {
			$managerUid = $managers[$request->getEmployeeUid()];
			$createdDay = \DateTimeImmutable::createFromInterface($request->getCreatedAt())
				->setTimezone($today->getTimezone())
				->format('Y-m-d');
			if ($managerUid !== null) {
				$away[$managerUid] ??= $this->availability->awayUntil($managerUid, $todayIso) !== null;
			}
			if ($managerUid === null || $away[$managerUid]) {
				// §5.4a: away, it goes to HR only when its leave starts before the
				// manager is back and had the window to decide.
				$due = $this->availability->needsHrNow($managerUid, $request, $todayIso);
			} else {
				// The window counts working days (Mon–Fri, §5.4) from when the
				// request was made, or from the manager's return from leave since:
				// a request filed on Friday does not burn the window over the weekend.
				$due = $createdDay < $cutoff && $this->availability->windowStart($managerUid, $createdDay, $todayIso) < $cutoff;
			}
			if (!$due) {
				continue;
			}
			// One request that fails to escalate (e.g. a bad notification recipient)
			// must not abort the run and leave every later request stuck — and stuck
			// forever, since each hourly re-run would hit the same bad row first.
			// escalate() flips conditionally, so a manager deciding this very second
			// is never clobbered.
			try {
				$this->requestService->escalate($request);
			} catch (\Throwable $e) {
				$this->logger->error('Absence: failed to escalate request', ['app' => 'absence', 'request' => $request->getId(), 'exception' => $e]);
			}
		}
	}
}
