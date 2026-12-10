<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Service\OutOfOfficeSync;
use OCA\Absence\Service\ReplacementService;
use OCA\Absence\Service\UserStatusSync;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\User\IAvailabilityCoordinator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Without the out-of-office feature the app leaves everything as it is
 * (§10.1). The real dav app is in PresenceOutOfOfficeTest.
 */
class OutOfOfficeSyncTest extends TestCase {
	public function testNothingChangesWhileTheServerHidesTheOutOfOffice(): void {
		$coordinator = $this->createMock(IAvailabilityCoordinator::class);
		$coordinator->method('isEnabled')->willReturn(false);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');

		self::assertSame([7, 'abc'], $this->sync($coordinator, $container));
	}

	public function testNothingChangesWithoutTheDavApp(): void {
		$coordinator = $this->createMock(IAvailabilityCoordinator::class);
		$coordinator->method('isEnabled')->willReturn(true);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('no dav'));

		self::assertSame([7, 'abc'], $this->sync($coordinator, $container));
	}

	/** @return array{0: ?int, 1: ?string} */
	private function sync(IAvailabilityCoordinator $coordinator, ContainerInterface $container): array {
		$sync = new OutOfOfficeSync($coordinator, $container, $this->createMock(IUserManager::class), $this->createMock(IUserConfig::class),
			$this->createMock(IFactory::class), $this->createMock(IJobList::class), $this->createMock(IEventDispatcher::class), $this->createMock(LoggerInterface::class),
			$this->createMock(ReplacementService::class));
		$request = new LeaveRequest();
		$request->setStartDate('2026-12-07');
		$request->setEndDate('2026-12-09');
		return $sync->sync($this->createMock(IUser::class), '2026-12-07', 7, 'abc', $request, UserStatusSync::VACATIONING);
	}
}
