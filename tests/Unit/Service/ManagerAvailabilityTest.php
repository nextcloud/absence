<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\ManagerAvailability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A request goes to HR early only when the manager on leave cannot decide it
 * before it starts (§5.4a). Today is Wed 16 Dec 2026, the window 3 working days.
 */
class ManagerAvailabilityTest extends TestCase {
	private LeaveRequestMapper&MockObject $mapper;
	private ManagerAvailability $availability;
	/** @var list<array{string, string, bool}> the manager's approved leave: start, end, open-ended */
	private array $leave = [];

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(LeaveRequestMapper::class);
		$this->mapper->method('findApprovedCovering')->willReturnCallback(function (string $uid, string $day): ?LeaveRequest {
			foreach ($this->leave as [$start, $end, $openEnded]) {
				if ($start <= $day && $day <= $end) {
					$request = new LeaveRequest();
					$request->setStartDate($start);
					$request->setEndDate($end);
					$request->setOpenEnded($openEnded);
					return $request;
				}
			}
			return null;
		});
		$config = $this->createMock(ConfigService::class);
		$config->method('getEscalationWindowDays')->willReturn(3);
		$this->availability = new ManagerAvailability($this->mapper, $config);
	}

	private function requestStarting(string $start): LeaveRequest {
		$request = new LeaveRequest();
		$request->setStartDate($start);
		return $request;
	}

	/** @return iterable<string, array{string, bool}> */
	public static function startCases(): iterable {
		// Away until Fri 18 Dec: back Mon 21, deciding by Wed 23
		yield 'leave starting while they are still away' => ['2026-12-17', true];
		yield 'leave starting on the last day they have to decide' => ['2026-12-23', true];
		yield 'leave starting after they had the window' => ['2026-12-24', false];
		yield 'leave starting in February' => ['2027-02-01', false];
	}

	#[DataProvider('startCases')]
	public function testAwayManagerHandsOverOnlyWhatTheyCannotDecideInTime(string $start, bool $toHr): void {
		$this->leave = [['2026-12-14', '2026-12-18', false]];
		self::assertSame($toHr, $this->availability->needsHrNow('boss', $this->requestStarting($start), '2026-12-16'));
	}

	public function testLeaveThatPicksUpAfterTheWeekendCountsAsOneAbsence(): void {
		$this->leave = [['2026-12-14', '2026-12-18', false], ['2026-12-21', '2026-12-23', false]];
		self::assertSame('2026-12-23', $this->availability->awayUntil('boss', '2026-12-16'));
		self::assertTrue($this->availability->needsHrNow('boss', $this->requestStarting('2026-12-24'), '2026-12-16'));
	}

	public function testOpenEndedLeaveHandsEverythingToHr(): void {
		$this->leave = [['2026-12-14', '2026-12-16', true]];
		self::assertSame('', $this->availability->awayUntil('boss', '2026-12-16'));
		self::assertTrue($this->availability->needsHrNow('boss', $this->requestStarting('2027-06-01'), '2026-12-16'));
	}

	public function testAManagerAtWorkDecidesAndNoManagerMeansHr(): void {
		self::assertFalse($this->availability->needsHrNow('boss', $this->requestStarting('2026-12-17'), '2026-12-16'));
		self::assertTrue($this->availability->needsHrNow(null, $this->requestStarting('2027-06-01'), '2026-12-16'));
	}

	public function testTheWindowStartsWhenTheManagerIsBack(): void {
		$this->mapper->method('findLatestApprovedEndBetween')->willReturnMap([
			['boss', '2026-12-01', '2026-12-16', '2026-12-11'],
			['boss', '2026-12-14', '2026-12-16', null],
		]);
		self::assertSame('2026-12-11', $this->availability->windowStart('boss', '2026-12-01', '2026-12-16'));
		self::assertSame('2026-12-14', $this->availability->windowStart('boss', '2026-12-14', '2026-12-16'));
	}
}
