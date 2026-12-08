<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\BackgroundJob;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\NotificationService;
use OCA\Absence\Service\PermissionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Mails every HR member, once a working day in the morning, the requests that
 * wait for HR (§5.4), instead of one email per escalation. The notification of
 * each escalation still comes at once.
 *
 * Runs hourly and sends on the first run of a weekday from 07:00 server time,
 * so the mail is there when the day starts whatever time cron first ran.
 * Nobody is sent an empty list, nor their own requests.
 */
class EscalationDigestJob extends TimedJob {
	public const SEND_FROM_HOUR = 7;

	public function __construct(
		ITimeFactory $time,
		private ClockService $clock,
		private LeaveRequestMapper $requestMapper,
		private NotificationService $notifications,
		private PermissionService $permission,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		// The company's day, like the reminders: there is no single reader to ask
		$now = $this->clock->serverNow();
		$today = $now->format('Y-m-d');
		if ((int)$now->format('N') > 5 || (int)$now->format('G') < self::SEND_FROM_HOUR
			|| $this->appConfig->getValueString(ConfigService::APP_ID, ConfigLexicon::KEY_ESCALATION_DIGEST_DAY) === $today) {
			return;
		}
		// Stored before sending: a run that dies half way must not mail the first half again
		$this->appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_ESCALATION_DIGEST_DAY, $today);
		$waiting = $this->requestMapper->findEscalated();
		if ($waiting === []) {
			return;
		}
		foreach (array_unique($this->permission->getHrUids()) as $uid) {
			$theirs = array_values(array_filter($waiting, fn (LeaveRequest $request): bool => $this->permission->canDecide($uid, $request)));
			try {
				$this->notifications->sendEscalationDigest($uid, $theirs);
			} catch (\Throwable $e) {
				$this->logger->error('Absence: failed to send the escalation digest', ['app' => 'absence', 'exception' => $e]);
			}
		}
	}
}
