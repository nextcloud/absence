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
use OCA\Absence\Service\EntitlementService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;

/**
 * Computes carry-over into the new year and expires stale carry-over (spec §6.2).
 * Runs daily but only acts once per calendar year (idempotent via a stored marker).
 */
class YearRolloverJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private EntitlementService $entitlementService,
		private ClockService $clock,
		private IAppConfig $appConfig,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		// no user is running this: the server's calendar year
		$currentYear = $this->clock->serverYear();

		// Carry-over from last year into this year, once per year. A run with failed
		// rows is not recorded, so the next day tries again.
		$rolledOver = $this->appConfig->getValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR) >= $currentYear;
		if (!$rolledOver && $this->entitlementService->rollover($currentYear - 1)['failed'] === 0) {
			$this->appConfig->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, $currentYear);
			$rolledOver = true;
		}

		// Everybody who works this year gets their vacation days stored, new accounts
		// included. Only after the rollover: a row stored before it would keep the
		// default instead of the base the rollover continues from last year.
		if ($rolledOver) {
			$this->entitlementService->storeDefaultForYear($currentYear);
		}

		// Expire carry-over that has passed its configured expiry date (safe to run daily).
		$this->entitlementService->expireCarryOver($currentYear);
	}
}
