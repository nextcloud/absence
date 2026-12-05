<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration\Fixtures;

use OCA\Absence\Service\ClockService;
use OCP\Server;

/**
 * Leave that is always ahead: a day of next year by ISO week and weekday, so
 * a test keeps working whatever year the server clock is in.
 */
trait NextYear {
	/** 'Y-m-d' of $weekday (1 = Monday) in ISO week $week of next year. */
	private static function nextYear(int $week, int $weekday = 1): string {
		return (new \DateTimeImmutable())
			->setISODate(Server::get(ClockService::class)->serverYear() + 1, $week, $weekday)
			->format('Y-m-d');
	}
}
