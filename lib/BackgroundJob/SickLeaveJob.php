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
use Psr\Log\LoggerInterface;

/**
 * Keeps sick leave going without the sick person (§5.6). Every hour, open-ended
 * sick leave moves its end to today, so it shows from the first hour of the
 * day, and a day after sick leave was reported without a doctor's note, the
 * person is reminded of it. Once a day, from the morning, the manager hears
 * who is expected back and is asked, with HR, about open-ended sick leave
 * nobody confirmed lately.
 */
class SickLeaveJob extends TimedJob {
	public const SEND_FROM_HOUR = 7;
	/** After a longer break, older sick leave is not reminded of its note any more */
	private const MAX_NOTE_CATCH_UP_DAYS = 7;

	public function __construct(
		ITimeFactory $time,
		private SickLeaveService $sickLeave,
		private ClockService $clock,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(self::TIME_SENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$this->sickLeave->rollForward();
		try {
			$this->remindNotes();
		} catch (\Throwable $e) {
			$this->logger->error('Absence: doctor\'s note reminder failed', ['app' => 'absence', 'exception' => $e]);
		}

		$now = $this->clock->serverNow();
		$today = $now->format('Y-m-d');
		$lastRun = $this->appConfig->getValueString(ConfigService::APP_ID, ConfigLexicon::KEY_SICK_FOLLOWUP_DAY);
		if ((int)$now->format('G') < self::SEND_FROM_HOUR || $lastRun === $today) {
			return;
		}
		// Stored before sending: a run that dies half way must not send the first half again
		$this->appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_SICK_FOLLOWUP_DAY, $today);
		$this->sickLeave->followUps($lastRun === '' ? 1 : (int)(new \DateTimeImmutable($lastRun))->diff(new \DateTimeImmutable($today))->days);
	}

	/**
	 * Reminds of the doctor's note the sick leave reported a day ago, from where
	 * the last run stopped: each sick leave once. The first run only starts
	 * there, so sick leave from before the update is not reminded all at once.
	 */
	private function remindNotes(): void {
		$before = \DateTimeImmutable::createFromMutable($this->clock->now())->modify('-1 day');
		$last = $this->appConfig->getValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_SICK_NOTE_CUTOFF);
		if ($last >= $before->getTimestamp()) {
			return;
		}
		// Stored before sending: a run that dies half way must not remind the first half again
		$this->appConfig->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_SICK_NOTE_CUTOFF, $before->getTimestamp());
		if ($last === 0) {
			return;
		}
		$after = max($before->setTimestamp($last), $before->modify('-' . self::MAX_NOTE_CATCH_UP_DAYS . ' days'));
		$this->sickLeave->remindNotes($after, $before);
	}
}
