<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\NotificationService;
use OCA\Absence\Tests\Integration\Fixtures\RecordingNotifications;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * With the app enabled for some groups only, as while it is introduced team by
 * team, nobody outside them hears from it. The activity stream is filtered the
 * same way ({@see \OCA\Absence\Tests\Unit\Service\ActivityPublisherTest}).
 */
class AppRestrictedRecipientsTest extends TestCase {
	private const GROUP = 'itest-restricted-pilot';
	private const INSIDE = 'itest-restricted-in';
	private const OUTSIDE = 'itest-restricted-out';

	protected function setUp(): void {
		parent::setUp();
		$users = Server::get(IUserManager::class);
		$groups = Server::get(IGroupManager::class);
		$group = $groups->get(self::GROUP) ?? $groups->createGroup(self::GROUP);
		foreach ([self::INSIDE, self::OUTSIDE] as $uid) {
			$users->get($uid) ?? $users->createUser($uid, 'Itest-Password-restricted-1');
		}
		$group->addUser($users->get(self::INSIDE));
		Server::get(IAppManager::class)->enableAppForGroups(ConfigService::APP_ID, [$group]);
	}

	protected function tearDown(): void {
		Server::get(IAppManager::class)->enableApp(ConfigService::APP_ID);
		foreach ([self::INSIDE, self::OUTSIDE] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		Server::get(IGroupManager::class)->get(self::GROUP)?->delete();
		parent::tearDown();
	}

	public function testOnlyPeopleWithTheAppAreNotified(): void {
		RecordingNotifications::register();
		$request = new LeaveRequest();
		$request->setId(4711);
		$request->setEmployeeUid(self::INSIDE);
		$request->setTypeId(1);
		$request->setStartDate('2027-03-01');
		$request->setEndDate('2027-03-01');

		$notifications = Server::get(NotificationService::class);
		$notifications->notifyNewRequest($request, self::OUTSIDE);
		$notifications->notifyNewRequest($request, self::INSIDE);

		$users = array_map(static fn (INotification $n): string => $n->getUser(), RecordingNotifications::$sent);
		self::assertSame([self::INSIDE], $users);
	}
}
