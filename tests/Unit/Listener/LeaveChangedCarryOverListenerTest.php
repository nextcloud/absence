<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Listener;

use OCA\Absence\Api\Absence;
use OCA\Absence\Event\LeaveRequestChangedEvent;
use OCA\Absence\Listener\LeaveChangedCarryOverListener;
use OCA\Absence\Service\EntitlementService;
use PHPUnit\Framework\TestCase;

class LeaveChangedCarryOverListenerTest extends TestCase {
	private function absence(string $start): Absence {
		return new Absence(1, 'alice', $start, $start, 1.0, Absence::STATUS_APPROVED, 'annual', 'Vacation');
	}

	public function testTheYearsTheLeaveStartedInAreRecomputed(): void {
		$entitlements = $this->createMock(EntitlementService::class);
		$entitlements->expects(self::exactly(2))->method('refreshCarryOver')
			->willReturnCallback(static function (string $uid, int $year) use (&$years): int {
				$years[] = [$uid, $year];
				return 0;
			});
		$years = [];

		// an edit moving leave from December into January
		(new LeaveChangedCarryOverListener($entitlements))->handle(new LeaveRequestChangedEvent('request_hr_edited', $this->absence('2032-01-05'), $this->absence('2031-12-29')));

		self::assertSame([['alice', 2032], ['alice', 2031]], $years);
	}
}
