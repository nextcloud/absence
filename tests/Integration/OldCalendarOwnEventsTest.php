<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\Migration\MoveOwnEventsOutOfOldCalendars;
use OCA\DAV\CalDAV\CalDavBackend;
use OCP\Config\IUserConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * A personal calendar 1.0.12 stored and the upgrade had to keep, because
 * people created their own events in it (§10): the upgrade moves those to
 * their default calendar and deletes the old one.
 */
class OldCalendarOwnEventsTest extends TestCase {
	private const USER = 'itest-oldcal-robin';
	private const PRINCIPAL = 'principals/users/' . self::USER;
	private const LEAVE = 'absence-12-0a1b2c3d.ics';
	private const MEETING = '3955782A-45E2-4704-B318-7EF15F3B6050.ics';

	private CalDavBackend $backend;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IUserManager::class)->createUser(self::USER, 'Itest-Password-oldcal-1');
		$this->backend = Server::get(CalDavBackend::class);
	}

	protected function tearDown(): void {
		foreach ($this->backend->getCalendarsForUser(self::PRINCIPAL) as $calendar) {
			$this->backend->deleteCalendar((int)$calendar['id'], true);
		}
		Server::get(IUserConfig::class)->deleteUserConfig(self::USER, 'dav', 'defaultCalendar');
		Server::get(IUserManager::class)->get(self::USER)?->delete();
		parent::tearDown();
	}

	public function testOwnEventsMoveToThePersonalCalendarAndTheOldOneGoes(): void {
		$old = $this->calendar('absence', 'Absence', [self::LEAVE => 'leave', self::MEETING => 'meeting']);
		$personal = $this->calendar('personal', 'Personal', []);

		$this->repair(Server::get(ContainerInterface::class));

		self::assertNull($this->backend->getCalendarById($old));
		self::assertSame([self::MEETING], $this->events($personal));
	}

	public function testTheyGoToTheDefaultCalendarWhenOneIsSet(): void {
		$this->calendar('absence', 'Absence', [self::MEETING => 'meeting']);
		$personal = $this->calendar('personal', 'Personal', []);
		$work = $this->calendar('work', 'Work', []);
		Server::get(IUserConfig::class)->setValueString(self::USER, 'dav', 'defaultCalendar', 'work');

		$this->repair(Server::get(ContainerInterface::class));

		self::assertSame([self::MEETING], $this->events($work));
		self::assertSame([], $this->events($personal));
	}

	public function testADefaultPointingAtTheOldCalendarGoesBackToPersonal(): void {
		$this->calendar('absence', 'Absence', [self::MEETING => 'meeting']);
		$personal = $this->calendar('personal', 'Personal', []);
		Server::get(IUserConfig::class)->setValueString(self::USER, 'dav', 'defaultCalendar', 'absence');

		$this->repair(Server::get(ContainerInterface::class));

		self::assertSame([self::MEETING], $this->events($personal));
		self::assertSame('', Server::get(IUserConfig::class)->getValueString(self::USER, 'dav', 'defaultCalendar'));
	}

	public function testAnEventTheTargetHasAlreadyStaysAndTheOldCalendarIsRenamed(): void {
		$old = $this->calendar('absence', 'Absence', [self::MEETING => 'meeting']);
		$personal = $this->calendar('personal', 'Personal', ['copy.ics' => 'meeting']);

		$this->repair(Server::get(ContainerInterface::class));

		self::assertSame([self::MEETING], $this->events($old));
		self::assertSame(['copy.ics'], $this->events($personal));
		self::assertSame('Absence (your own events)', $this->backend->getCalendarById($old)['{DAV:}displayname'] ?? null);
	}

	public function testWithoutACalendarToMoveToNothingIsLost(): void {
		$old = $this->calendar('absence', 'Absence', [self::LEAVE => 'leave', self::MEETING => 'meeting']);

		$this->repair(Server::get(ContainerInterface::class));

		self::assertSame([self::MEETING], $this->events($old));
	}

	public function testWithoutTheDavAppNothingChangesUntilTheNextUpgrade(): void {
		$old = $this->calendar('absence', 'Absence', [self::LEAVE => 'leave', self::MEETING => 'meeting']);
		$this->calendar('personal', 'Personal', []);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('no dav'));

		$this->repair($container);

		self::assertSame([self::MEETING, self::LEAVE], $this->events($old));
	}

	/**
	 * @param array<string, string> $events uri => uid
	 */
	private function calendar(string $uri, string $name, array $events): int {
		$id = (int)$this->backend->createCalendar(self::PRINCIPAL, $uri, ['{DAV:}displayname' => $name]);
		foreach ($events as $objectUri => $uid) {
			$this->backend->createCalendarObject($id, $objectUri, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:" . $uid . "\r\nSUMMARY:Itest\r\nDTSTART;VALUE=DATE:20260706\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		}
		return $id;
	}

	private function repair(ContainerInterface $container): void {
		(new MoveOwnEventsOutOfOldCalendars(
			Server::get(IDBConnection::class),
			$container,
			Server::get(IUserConfig::class),
			Server::get(IFactory::class),
			Server::get(IUserManager::class),
			Server::get(LoggerInterface::class),
		))->run($this->createMock(IOutput::class));
	}

	/** @return list<string> */
	private function events(int $calendarId): array {
		$uris = array_map(static fn (array $object): string => (string)$object['uri'], $this->backend->getCalendarObjects($calendarId));
		sort($uris);
		return $uris;
	}
}
