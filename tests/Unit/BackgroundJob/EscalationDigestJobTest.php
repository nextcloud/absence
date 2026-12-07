<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\BackgroundJob;

use OCA\Absence\BackgroundJob\EscalationDigestJob;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\NotificationService;
use OCA\Absence\Service\PermissionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EscalationDigestJobTest extends TestCase {
	private \DateTimeImmutable $now;
	private string $sentDay = '';
	/** @var list<LeaveRequest> */
	private array $waiting = [];
	/** @var list<array{string, list<int>}> */
	private array $mailed = [];
	private EscalationDigestJob $job;

	protected function setUp(): void {
		parent::setUp();
		$clock = $this->createMock(ClockService::class);
		$clock->method('serverNow')->willReturnCallback(fn (): \DateTimeImmutable => $this->now);
		$mapper = $this->createMock(LeaveRequestMapper::class);
		$mapper->method('findEscalated')->willReturnCallback(fn (): array => $this->waiting);
		$notifications = $this->createMock(NotificationService::class);
		$notifications->method('sendEscalationDigest')->willReturnCallback(function (string $uid, array $requests): void {
			$this->mailed[] = [$uid, array_map(static fn (LeaveRequest $r): int => (int)$r->getId(), $requests)];
		});
		$permission = $this->createMock(PermissionService::class);
		$permission->method('getHrUids')->willReturn(['hr1', 'hr2']);
		// Nobody decides their own request
		$permission->method('canDecide')->willReturnCallback(static fn (string $uid, LeaveRequest $r): bool => $r->getEmployeeUid() !== $uid);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (): string => $this->sentDay);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->sentDay = $value;
			return true;
		});
		$this->job = new EscalationDigestJob($this->createMock(ITimeFactory::class), $clock, $mapper, $notifications, $permission, $appConfig, $this->createMock(LoggerInterface::class));
		$this->waiting = [$this->escalated(1, 'emp'), $this->escalated(2, 'hr2')];
	}

	public function testEveryHrMemberGetsOneMailAMorningWithoutTheirOwnRequests(): void {
		$this->runAt('2026-12-03 06:00');
		$this->runAt('2026-12-03 07:10');
		$this->runAt('2026-12-03 08:10');

		self::assertSame([['hr1', [1, 2]], ['hr2', [1]]], $this->mailed);
	}

	public function testNothingOnTheWeekendAndNothingWhenNothingWaits(): void {
		$this->runAt('2026-12-05 09:00');
		$this->waiting = [];
		$this->runAt('2026-12-07 09:00');

		self::assertSame([], $this->mailed);
	}

	private function escalated(int $id, string $employee): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId($id);
		$request->setEmployeeUid($employee);
		$request->setStatus(LeaveRequest::STATUS_ESCALATED);
		return $request;
	}

	private function runAt(string $time): void {
		$this->now = new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
		(new \ReflectionMethod($this->job, 'run'))->invoke($this->job, null);
	}
}
