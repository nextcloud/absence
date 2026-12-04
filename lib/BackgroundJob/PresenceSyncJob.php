<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\BackgroundJob;

use OCA\Absence\Service\PresenceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Shows leave in other apps on its days (§10.1): sets the status from the first
 * day and gives the person theirs back after the last, in their own timezone.
 * Every 15 minutes, so a day starts and ends at most that late; a run that has
 * nothing to change only reads. Its first run after the upgrade covers the leave
 * approved before it.
 */
class PresenceSyncJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private PresenceService $presence,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
		$this->setTimeSensitivity(self::TIME_SENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$this->presence->reconcileAll();
	}
}
