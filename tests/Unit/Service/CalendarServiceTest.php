<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Service\CalendarService;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\LeaveVisibility;
use OCA\Absence\Service\PermissionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

class CalendarServiceTest extends TestCase {
	private const VIEWER = 'viewer';
	private const ANNUAL = 1;
	private const SICK = 2;
	private const DOCTORS_NOTE = 3;
	private const UNPAID = 4;
	private const MATERNITY = 5;
	private const FAMILY = 6;
	private const TRAINING = 7;

	private ConfigService&MockObject $config;
	private LeaveRequestMapper&MockObject $requestMapper;
	private PermissionService&MockObject $permission;
	private EmployeeDirectory&MockObject $employees;
	private ClockService&MockObject $clock;
	/** @var array<string, list<array{from: string, weekdays: list<int>, percent: ?int}>> uid => contract periods */
	private array $periods = [];
	private IFactory&MockObject $l10nFactory;
	/** @var array<string, string> translations of the viewer's language */
	private array $translations = [];
	private bool $colleaguesSeeSick = true;
	/** @var array<string, bool> uid => whether they hide their sick leave, for those who chose */
	private array $hidingSick = [];
	/** @var array<int, list<Replacement>> request id => who covers */
	private array $covering = [];

	protected function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(ConfigService::class);
		$this->config->method('isCalDavSharedEnabled')->willReturn(true);
		$this->config->method('isCalDavPersonalEnabled')->willReturn(true);
		$this->config->method('isConfigured')->willReturn(true);
		$this->config->method('colleaguesSeeSickLeave')->willReturnCallback(fn (): bool => $this->colleaguesSeeSick);
		$this->requestMapper = $this->createMock(LeaveRequestMapper::class);
		$this->permission = $this->createMock(PermissionService::class);
		$this->permission->method('isEmployeeOrHr')->willReturn(true);
		$this->employees = $this->createMock(EmployeeDirectory::class);
		$this->employees->method('activeDisplayNames')->willReturn(['alice' => 'Alice Example', 'bob' => 'Bob Example', '90817' => 'Numeric Example']);
		$this->clock = $this->createMock(ClockService::class);
		$this->clock->method('serverYear')->willReturn(2026);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->l10nFactory->method('getUserLanguage')->willReturnCallback(
			static fn (IUser $user): string => $user->getUID() === self::VIEWER ? 'de' : 'en',
		);
		$this->l10nFactory->method('get')->willReturnCallback(function (string $app, ?string $lang): IL10N {
			$l = $this->createMock(IL10N::class);
			$l->method('t')->willReturnCallback(fn (string $text, array $parameters = []): string => vsprintf($lang === 'de' ? ($this->translations[$text] ?? $text) : $text, $parameters));
			$l->method('l')->willReturnCallback(static fn (string $type, \DateTime $date): string => $date->format('F j, Y'));
			return $l;
		});
	}

	private function service(): CalendarService {
		$types = $this->createMock(LeaveTypeMapper::class);
		$types->method('find')->willReturnCallback(static function (int $id): LeaveType {
			[$key, $label, $hrOnly] = match ($id) {
				self::ANNUAL => ['annual', 'Vacation', false],
				self::SICK => ['sick', 'Sick leave', false],
				self::DOCTORS_NOTE => ['doctors_note', "Doctor's note", true],
				self::UNPAID => ['unpaid', 'Unpaid leave', false],
				self::MATERNITY => ['maternity', 'Maternity leave', true],
				self::FAMILY => ['family', 'Family leave', false],
				self::TRAINING => ['training', 'Training', false],
				default => throw new DoesNotExistException('No type ' . $id),
			};
			$type = new LeaveType();
			$type->setId($id);
			$type->setKey($key);
			$type->setLabel($label);
			$type->setHrOnly($hrOnly);
			return $type;
		});
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValuesByUsers')->willReturnCallback(fn (): array => $this->hidingSick);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});
		$users->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => ucfirst($uid) . ' Example');
		$replacements = $this->createMock(ReplacementMapper::class);
		$replacements->method('findForRequests')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->covering, array_flip($ids)));
		$contracts = $this->createMock(EmployeeService::class);
		$contracts->method('getContract')->willReturnCallback(fn (string $uid): array => ['start' => null, 'end' => '2026-09-30', 'periods' => $this->periods[$uid] ?? []]);
		return new CalendarService(
			$this->config,
			new LeaveVisibility($types, $this->config, $userConfig),
			$this->requestMapper,
			$users,
			$this->l10nFactory,
			$this->permission,
			$this->employees,
			$this->clock,
			$contracts,
			$replacements,
		);
	}

	private function leave(int $id, string $uid, int $typeId = self::ANNUAL, string $start = '2026-07-06', string $end = '2026-07-10'): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId($id);
		$request->setEmployeeUid($uid);
		$request->setTypeId($typeId);
		$request->setStartDate($start);
		$request->setEndDate($end);
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setUpdatedAt(new \DateTime('2026-06-01 09:00:00'));
		return $request;
	}

	/**
	 * @return array<string, \Sabre\VObject\Component\VEvent>
	 */
	private function personalEvents(string $uid = 'alice'): array {
		return array_map(
			static fn (array $event) => Reader::read($event['ics'])->VEVENT,
			$this->service()->personalEvents($uid),
		);
	}

	/**
	 * @return array<string, \Sabre\VObject\Component\VEvent>
	 */
	private function teamEvents(): array {
		return array_map(
			static fn (array $event) => Reader::read($event['ics'])->VEVENT,
			$this->service()->teamEvents(self::VIEWER),
		);
	}

	public function testItHoldsTheEmployeesLeaveAsTransparentAllDayEvents(): void {
		$this->requestMapper->method('findInForceBetween')->willReturn([
			$this->leave(1, 'alice'),
			$this->leave(2, 'zoe'),
			$this->leave(3, 'bob', self::ANNUAL, '2026-12-31', '2027-01-04'),
			$this->leave(4, '90817'),
		]);

		$events = $this->teamEvents();

		self::assertSame(['absence-team-1.ics', 'absence-team-3.ics', 'absence-team-4.ics'], array_keys($events));
		$event = $events['absence-team-1.ics'];
		self::assertSame('absence-team-1', (string)$event->UID);
		self::assertSame('20260706', (string)$event->DTSTART);
		self::assertSame('20260711', (string)$event->DTEND);
		self::assertSame('TRANSPARENT', (string)$event->TRANSP);
		self::assertSame('20270105', (string)$events['absence-team-3.ics']->DTEND);
		self::assertSame('Numeric Example · Vacation', (string)$events['absence-team-4.ics']->SUMMARY);
	}

	public function testTheDescriptionSaysWhoCoversAndWhen(): void {
		$this->requestMapper->method('findInForceBetween')->willReturn([$this->leave(1, 'alice'), $this->leave(2, 'bob'), $this->leave(3, '90817')]);
		$this->covering = [
			1 => [Replacement::covering('kim', '2026-07-06', '2026-07-10')],
			2 => [Replacement::covering('kim', '2026-07-06', '2026-07-07'), Replacement::covering('lou', '2026-07-08', '2026-07-10')],
		];

		$events = $this->teamEvents();

		self::assertSame('Replacement: Kim Example', (string)$events['absence-team-1.ics']->DESCRIPTION);
		self::assertSame("Replacements:\nKim Example, from July 6, 2026 to July 7, 2026\nLou Example, from July 8, 2026 to July 10, 2026", (string)$events['absence-team-2.ics']->DESCRIPTION);
		self::assertNull($events['absence-team-3.ics']->DESCRIPTION);
	}

	public static function years(): array {
		return [
			'2026' => [2026, '2025-01-01', '2027-12-31'],
			'2027' => [2027, '2026-01-01', '2028-12-31'],
		];
	}

	#[DataProvider('years')]
	public function testItCoversThePreviousTheCurrentAndTheNextYear(int $year, string $from, string $to): void {
		$this->clock = $this->createMock(ClockService::class);
		$this->clock->method('serverYear')->willReturn($year);
		$this->requestMapper->expects(self::once())->method('findInForceBetween')->with($from, $to)->willReturn([]);

		self::assertSame([], $this->service()->teamEvents(self::VIEWER));
	}

	public static function titles(): array {
		return [
			'vacation' => [self::ANNUAL, 'Alice Example · Vacation'],
			'sick leave' => [self::SICK, 'Alice Example · Sick'],
			'a category of sick leave' => [self::DOCTORS_NOTE, 'Alice Example · Absent'],
			'unpaid' => [self::UNPAID, 'Alice Example · Absent'],
			'family leave' => [self::FAMILY, 'Alice Example · Absent'],
			'confidential' => [self::MATERNITY, 'Alice Example · Absent'],
			'added by HR' => [self::TRAINING, 'Alice Example · Absent'],
			'unknown' => [99, 'Alice Example · Absent'],
			'sick leave the person hides' => [self::SICK, 'Alice Example · Absent', ['alice' => true]],
			'sick leave somebody else hides' => [self::SICK, 'Alice Example · Sick', ['bob' => true]],
			'sick leave the admin keeps from colleagues' => [self::SICK, 'Alice Example · Absent', [], false],
			'vacation the admin does not hide' => [self::ANNUAL, 'Alice Example · Vacation', [], false],
		];
	}

	/** @param array<string, bool> $hidingSick */
	#[DataProvider('titles')]
	public function testTitlesSayVacationSickOrAbsent(int $typeId, string $title, array $hidingSick = [], bool $colleaguesSeeSick = true): void {
		$this->hidingSick = $hidingSick;
		$this->colleaguesSeeSick = $colleaguesSeeSick;
		$this->requestMapper->method('findInForceBetween')->willReturn([$this->leave(1, 'alice', $typeId)]);

		self::assertSame($title, (string)$this->teamEvents()['absence-team-1.ics']->SUMMARY);
	}

	public function testItSpeaksTheViewersLanguage(): void {
		$this->translations = ['Absent' => 'Abwesend', 'Vacation' => 'Urlaub', 'Sick' => 'Krank', 'Team absences' => 'Team-Abwesenheiten'];
		$this->requestMapper->method('findInForceBetween')->willReturn([$this->leave(1, 'alice', self::UNPAID), $this->leave(2, 'bob'), $this->leave(3, '90817', self::SICK)]);

		$events = $this->teamEvents();

		self::assertSame('Alice Example · Abwesend', (string)$events['absence-team-1.ics']->SUMMARY);
		self::assertSame('Bob Example · Urlaub', (string)$events['absence-team-2.ics']->SUMMARY);
		self::assertSame('Numeric Example · Krank', (string)$events['absence-team-3.ics']->SUMMARY);
		self::assertSame('Team-Abwesenheiten', $this->service()->teamCalendarName(self::VIEWER));
	}

	public static function audiences(): array {
		return [
			'employee or HR' => [true, true, true, true],
			'switched off' => [false, true, true, false],
			'not set up' => [true, false, true, false],
			'neither employee nor HR' => [true, true, false, false],
		];
	}

	#[DataProvider('audiences')]
	public function testOnlyEmployeesAndHrGetItWhileItIsOnAndTheAppIsSetUp(bool $on, bool $configured, bool $employeeOrHr, bool $expected): void {
		$this->config = $this->createMock(ConfigService::class);
		$this->config->method('isCalDavSharedEnabled')->willReturn($on);
		$this->config->method('isConfigured')->willReturn($configured);
		$this->permission = $this->createMock(PermissionService::class);
		$this->permission->method('isEmployeeOrHr')->with(self::VIEWER)->willReturn($employeeOrHr);
		$this->requestMapper->expects($expected ? self::once() : self::never())->method('findInForceBetween')->willReturn([$this->leave(1, 'alice')]);

		$service = $this->service();

		self::assertSame($expected, $service->hasTeamCalendar(self::VIEWER));
		self::assertSame($expected ? ['absence-team-1.ics'] : [], array_keys($service->teamEvents(self::VIEWER)));
	}

	public function testTheWeekdaysSomeoneDoesNotWorkRepeatWeeklyPerContractPeriod(): void {
		$this->translations = ['Non-working day' => 'Kein Arbeitstag'];
		$this->requestMapper->method('findInForceBetween')->willReturn([]);
		$this->periods = [
			'alice' => [
				['from' => '2023-03-01', 'weekdays' => [1, 2, 3], 'percent' => 60],
				['from' => '2024-02-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
				['from' => '2025-03-01', 'weekdays' => [1, 2, 3], 'percent' => 60],
				['from' => '2026-07-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80],
			],
			'bob' => [['from' => '2020-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]],
			'zoe' => [['from' => '2020-01-01', 'weekdays' => [1], 'percent' => 20]],
		];

		$events = array_values($this->teamEvents());

		self::assertSame([
			['20250306', 'FREQ=WEEKLY;BYDAY=TH,FR;UNTIL=20260630'],
			['20260703', 'FREQ=WEEKLY;BYDAY=FR;UNTIL=20271231'],
		], array_map(static fn ($event): array => [(string)$event->DTSTART, (string)$event->RRULE], $events));
		foreach ($events as $event) {
			self::assertSame('Alice Example · Kein Arbeitstag', (string)$event->SUMMARY);
			self::assertSame('TRANSPARENT', (string)$event->TRANSP);
		}
	}

	public function testTheDaysOffDoNotTellWhenTheContractEnds(): void {
		$this->requestMapper->method('findInForceBetween')->willReturn([]);
		$this->periods = ['alice' => [['from' => '2026-01-05', 'weekdays' => [1, 2, 3, 4], 'percent' => 80]]];

		$event = array_values($this->teamEvents())[0];

		self::assertSame('FREQ=WEEKLY;BYDAY=FR;UNTIL=20271231', (string)$event->RRULE);
		self::assertSame($event->serialize(), array_values($this->teamEvents())[0]->serialize());
	}

	public function testThePersonalCalendarIsCalledMyAbsencesInTheOwnersLanguage(): void {
		$this->translations = ['My absences' => 'Meine Abwesenheiten'];

		self::assertSame('Meine Abwesenheiten', $this->service()->personalCalendarName(self::VIEWER));
		self::assertSame('My absences', $this->service()->personalCalendarName('alice'));
	}

	public static function personalTitles(): array {
		return [
			'vacation' => [self::ANNUAL, 'Vacation'],
			'sick leave' => [self::SICK, 'Sick'],
			'a category of sick leave' => [self::DOCTORS_NOTE, 'Absent'],
			'unpaid' => [self::UNPAID, 'Absent'],
			'family leave' => [self::FAMILY, 'Absent'],
			'confidential' => [self::MATERNITY, 'Absent'],
			'added by HR' => [self::TRAINING, 'Absent'],
			'unknown' => [99, 'Absent'],
			'sick leave the person hides' => [self::SICK, 'Absent', ['alice' => true]],
			'sick leave somebody else hides' => [self::SICK, 'Sick', ['bob' => true]],
			'sick leave the admin keeps from colleagues' => [self::SICK, 'Absent', [], false],
		];
	}

	/**
	 * The owner's calendar delegates read the personal calendar, so its titles
	 * say no more than colleagues may see.
	 *
	 * @param array<string, bool> $hidingSick
	 */
	#[DataProvider('personalTitles')]
	public function testThePersonalCalendarSaysVacationSickOrAbsent(int $typeId, string $title, array $hidingSick = [], bool $colleaguesSeeSick = true): void {
		$this->hidingSick = $hidingSick;
		$this->colleaguesSeeSick = $colleaguesSeeSick;
		$this->requestMapper->method('findInForceForEmployee')->with('alice')->willReturn([$this->leave(1, 'alice', $typeId)]);

		self::assertSame($title, (string)$this->personalEvents()['absence-1.ics']->SUMMARY);
	}

	public function testNothingElseInAPersonalEventNamesTheType(): void {
		$this->requestMapper->method('findInForceForEmployee')->willReturn([$this->leave(1, 'alice', self::DOCTORS_NOTE), $this->leave(2, 'alice', self::UNPAID)]);
		$this->covering = [1 => [Replacement::covering('kim', '2026-07-06', '2026-07-10')]];

		$events = $this->service()->personalEvents('alice');

		foreach ($events as $event) {
			self::assertStringNotContainsStringIgnoringCase("Doctor's note", $event['ics']);
			self::assertStringNotContainsStringIgnoringCase('Unpaid', $event['ics']);
		}
		$event = Reader::read($events['absence-1.ics']['ics'])->VEVENT;
		self::assertSame('Replacement: Kim Example', (string)$event->DESCRIPTION);
		self::assertSame('OPAQUE', (string)$event->TRANSP);
	}

	public function testThePersonalCalendarSpeaksTheOwnersLanguage(): void {
		$this->translations = ['Absent' => 'Abwesend', 'Vacation' => 'Urlaub'];
		$this->requestMapper->method('findInForceForEmployee')->willReturn([$this->leave(1, self::VIEWER), $this->leave(2, self::VIEWER, self::UNPAID)]);

		$events = $this->personalEvents(self::VIEWER);

		self::assertSame('Urlaub', (string)$events['absence-1.ics']->SUMMARY);
		self::assertSame('Abwesend', (string)$events['absence-2.ics']->SUMMARY);
	}
}
