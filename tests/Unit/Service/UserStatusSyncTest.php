<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\UserStatusSync;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\UserStatus\IManager;
use OCP\UserStatus\IUserStatus;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * What the leave status does with user_status (§10.1). The real app is in
 * PresenceStatusTest; these are the cases it cannot set up.
 */
class UserStatusSyncTest extends TestCase {
	private IManager&MockObject $manager;
	private IAppManager&MockObject $apps;
	private IUser&MockObject $user;
	/** @var list<string> */
	private array $calls = [];
	/** The icon getUserStatuses() shows after the calls */
	private ?string $shownIcon = '🌴';
	private UserStatusSync $sync;

	protected function setUp(): void {
		parent::setUp();
		$this->manager = $this->createMock(IManager::class);
		$this->manager->method('revertUserStatus')->willReturnCallback(function (string $uid, string $messageId): void {
			$this->calls[] = 'revert ' . $messageId;
		});
		$this->manager->method('setUserStatus')->willReturnCallback(function (string $uid, string $messageId, string $status, bool $backup): void {
			$this->calls[] = 'set ' . $messageId . ' ' . $status . ($backup ? ' with backup' : '');
		});
		$this->manager->method('getUserStatuses')->willReturnCallback(function (): array {
			if ($this->shownIcon === null) {
				return [];
			}
			$status = $this->createMock(IUserStatus::class);
			$status->method('getStatus')->willReturn(IUserStatus::DND);
			$status->method('getIcon')->willReturn($this->shownIcon);
			return ['robin' => $status];
		});
		$this->apps = $this->createMock(IAppManager::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('robin');
		$this->sync = new UserStatusSync($this->manager, $this->apps, $this->createMock(ContainerInterface::class), $this->createMock(LoggerInterface::class));
	}

	public function testWithoutUserStatusNothingChangesAndTheRecordStays(): void {
		$this->apps->method('isEnabledForUser')->willReturn(false);

		self::assertSame(UserStatusSync::VACATIONING, $this->sync->sync($this->user, UserStatusSync::VACATIONING, null));
		self::assertNull($this->sync->sync($this->user, null, UserStatusSync::VACATIONING));
		self::assertSame([], $this->calls);
	}

	public function testOtherAutomatedStatusesGoFirstSoTheBackupIsThePersonsOwn(): void {
		$this->apps->method('isEnabledForUser')->willReturn(true);

		self::assertSame(UserStatusSync::VACATIONING, $this->sync->sync($this->user, null, UserStatusSync::VACATIONING));
		self::assertSame([
			'revert out-of-office',
			'revert availability',
			'revert meeting',
			'revert busy-tentative',
			'set vacationing dnd with backup',
		], $this->calls);
	}

	public function testAStatusThatDidNotTakeIsTriedAgainNextTime(): void {
		$this->apps->method('isEnabledForUser')->willReturn(true);
		$this->shownIcon = '💬';

		self::assertNull($this->sync->sync($this->user, null, UserStatusSync::VACATIONING));
	}

	public function testTheSameStatusIsNotSetAgain(): void {
		// Nor without user_status's own service to tell what took its place
		$this->apps->method('isEnabledForUser')->willReturn(true);

		self::assertSame(UserStatusSync::SICK_LEAVE, $this->sync->sync($this->user, UserStatusSync::SICK_LEAVE, UserStatusSync::SICK_LEAVE));
		self::assertSame([], $this->calls);
	}

	public function testAChangedKindRevertsTheOldStatusBeforeSettingTheNew(): void {
		$this->apps->method('isEnabledForUser')->willReturn(true);
		$this->shownIcon = '🛑';

		self::assertSame(UserStatusSync::OUT_OF_OFFICE, $this->sync->sync($this->user, UserStatusSync::SICK_LEAVE, UserStatusSync::OUT_OF_OFFICE));
		self::assertSame('revert sick-leave', $this->calls[0]);
		self::assertSame('set out-of-office dnd with backup', $this->calls[5]);
	}
}
