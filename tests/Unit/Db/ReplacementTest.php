<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Db;

use OCA\Absence\Db\Replacement;
use PHPUnit\Framework\TestCase;

class ReplacementTest extends TestCase {
	public function testDaysReadBackWithATimeAreDays(): void {
		// Oracle reads a DATE column back with a time
		$replacement = Replacement::fromRow(['id' => 1, 'request_id' => 2, 'replacement_uid' => 'kim', 'first_day' => '2027-06-09 00:00:00', 'last_day' => '2027-06-11 00:00:00']);

		self::assertSame(['2027-06-09', '2027-06-11'], [$replacement->getFirstDay(), $replacement->getLastDay()]);
	}
}
