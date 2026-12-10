<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\BackgroundJob;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\SickLeaveService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;

/**
 * Keeps sick leave going without the sick person (§5.6). Every hour, open-ended
 * sick leave moves its end to today, so it shows from the first hour of the
 * day. Once a day, from the morning, the manager hears who is expected back
 * and is asked, with HR, about open-ended sick leave nobody confirmed lately.
 */
class SickLeaveJob extends TimedJob {
	public const SEND_FROM_HOUR = 7;

	public function __construct(
		ITimeFactory $time,
		private SickLeaveService $sickLeave,
		private ClockService $clock,
		private IAppConfig $appConfig,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(self::TIME_SENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$this->sickLeave->rollForward();

		$now = $this->clock->serverNow();
		$today = $now->format('Y-m-d');
		if ((int)$now->format('G') < self::SEND_FROM_HOUR
			|| $this->appConfig->getValueString(ConfigService::APP_ID, ConfigLexicon::KEY_SICK_FOLLOWUP_DAY) === $today) {
			return;
		}
		// Stored before sending: a run that dies half way must not send the first half again
		$this->appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_SICK_FOLLOWUP_DAY, $today);
		$this->sickLeave->followUps();
	}
}
