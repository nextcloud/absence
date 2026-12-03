<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\ActivityPublisher;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ActivityPublisherTest extends TestCase {
	public function testOnlyPeopleWithTheAppGetAnEntry(): void {
		$affected = [];
		$event = $this->createMock(IEvent::class);
		$event->method('setApp')->willReturnSelf();
		$event->method('setType')->willReturnSelf();
		$event->method('setAuthor')->willReturnSelf();
		$event->method('setSubject')->willReturnSelf();
		$event->method('setObject')->willReturnSelf();
		$event->method('setAffectedUser')->willReturnCallback(function (string $uid) use (&$affected, $event): IEvent {
			$affected[] = $uid;
			return $event;
		});
		$activity = $this->createMock(IManager::class);
		$activity->method('generateEvent')->willReturn($event);

		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if ($uid === 'gone') {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(static fn (string $app, IUser $user): bool => $user->getUID() !== 'outside');

		(new ActivityPublisher($activity, $this->createMock(LoggerInterface::class), $users, $apps))
			->publish(ActivityPublisher::SUBJECT_CREATED, [], ['inside', 'outside', 'gone', 'inside']);

		self::assertSame(['inside'], $affected);
	}
}
