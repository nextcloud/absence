<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\ContractPeriodMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\Presence;
use OCA\Absence\Db\PresenceMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\LeaveVisibility;
use OCA\Absence\Service\OutOfOfficeSync;
use OCA\Absence\Service\PresenceService;
use OCA\Absence\Service\UserStatusSync;
use OCA\Absence\Service\WorkingHoursSync;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Which status the leave of a person asks for today (§10.1), and for whom the
 * app sets one at all. Robin's today is 2026-12-07.
 */
class PresenceServiceTest extends TestCase {
	private const TODAY = '2026-12-07';
	private const TYPES = ['annual', 'sick', 'doctors_note', 'child_sick', 'work_prohibition', 'unpaid', 'special', 'maternity', 'parental', 'family'];
	private const CONFIDENTIAL = ['doctors_note', 'child_sick', 'work_prohibition', 'maternity', 'parental'];

	private bool $enabled = true;
	private bool $sickAsOutOfOffice = false;
	private bool $colleaguesSeeSick = true;
	private bool $active = true;
	private bool $appEnabled = true;
	private bool $accountEnabled = true;
	private bool $fail = false;
	/** @var list<LeaveRequest> */
	private array $leave = [];
	/** @var array<string, Presence> */
	private array $stored = [];
	/** @var list<array{string, ?string, ?string}> uid, set, wanted */
	private array $synced = [];
	/** @var list<string> */
	private array $todayAskedFor = [];
	/** @var list<array{string, ?string, ?string}> uid, first day of the wanted leave, kind */
	private array $outOfOffice = [];
	/** @var list<array{string, ?list<int>}> */
	private array $workingHours = [];
	/** @var array<string, list<int>> the contract weekdays by uid */
	private array $weekdays = [];
	private UserStatusSync&MockObject $userStatus;
	private LoggerInterface&MockObject $logger;
	private LeaveRequestMapper&MockObject $requests;
	private PresenceService $service;

	protected function setUp(): void {
		parent::setUp();
		$config = $this->createMock(ConfigService::class);
		$config->method('isPresenceSyncEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$config->method('isSickShownAsOutOfOffice')->willReturnCallback(fn (): bool => $this->sickAsOutOfOffice);
		$config->method('colleaguesSeeSickLeave')->willReturnCallback(fn (): bool => $this->colleaguesSeeSick);

		$this->requests = $this->createMock(LeaveRequestMapper::class);
		$this->requests->method('findInForceForEmployee')->willReturnCallback(fn (): array => $this->leave);
		$this->requests->method('findInForceBetween')->willReturnCallback(fn (): array => $this->leave);

		$types = $this->createMock(LeaveTypeMapper::class);
		$types->method('find')->willReturnCallback(static function (int $id): LeaveType {
			$type = new LeaveType();
			$type->setId($id);
			$type->setKey(self::TYPES[$id - 1]);
			$type->setHrOnly(in_array(self::TYPES[$id - 1], self::CONFIDENTIAL, true));
			return $type;
		});

		$presences = $this->createMock(PresenceMapper::class);
		$presences->method('findOrNew')->willReturnCallback(fn (string $uid): Presence => $this->stored[$uid] ?? $this->presence($uid, null));
		$presences->method('findAllByUid')->willReturnCallback(fn (): array => $this->stored);

		$directory = $this->createMock(EmployeeDirectory::class);
		$directory->method('isActive')->willReturnCallback(fn (): bool => $this->active);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(fn (): bool => $this->appEnabled);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturnCallback(fn (): bool => $this->accountEnabled);
			return $user;
		});

		$clock = $this->createMock(ClockService::class);
		$clock->method('serverToday')->willReturn(self::TODAY);
		$clock->method('todayFor')->willReturnCallback(function (string $uid): string {
			$this->todayAskedFor[] = $uid;
			return self::TODAY;
		});

		$this->userStatus = $this->createMock(UserStatusSync::class);
		$this->userStatus->method('sync')->willReturnCallback(function (IUser $user, ?string $set, ?string $wanted): ?string {
			if ($this->fail) {
				throw new \RuntimeException('user_status gone');
			}
			$this->synced[] = [$user->getUID(), $set, $wanted];
			return $wanted;
		});
		$this->logger = $this->createMock(LoggerInterface::class);

		$outOfOffice = $this->createMock(OutOfOfficeSync::class);
		$outOfOffice->method('sync')->willReturnCallback(function (IUser $user, string $today, ?int $setFor, ?string $signature, ?LeaveRequest $wanted, ?string $kind): array {
			$this->outOfOffice[] = [$user->getUID(), $wanted?->getStartDate(), $kind];
			return [$wanted?->getId(), $wanted !== null ? 'signature' : null];
		});
		$workingHours = $this->createMock(WorkingHoursSync::class);
		$workingHours->method('sync')->willReturnCallback(function (string $uid, ?string $applied, ?array $weekdays): ?string {
			$this->workingHours[] = [$uid, $weekdays];
			return $weekdays !== null ? implode(',', $weekdays) : $applied;
		});
		$employees = $this->createMock(EmployeeService::class);
		$employees->method('weekdaysOn')->willReturnCallback(fn (string $uid): ?array => $this->weekdays[$uid] ?? null);
		$periods = $this->createMock(ContractPeriodMapper::class);
		$periods->method('findEmployeeUids')->willReturnCallback(fn (): array => array_keys($this->weekdays));

		$this->service = new PresenceService($config, $this->requests, new LeaveVisibility($types, $config, $this->createMock(IUserConfig::class)), $presences, $directory, $apps, $users, $clock, $this->userStatus, $outOfOffice, $workingHours, $employees, $periods, $this->logger);
	}

	/** @return array<string, array{string, string}> */
	public static function typeStatuses(): array {
		return [
			'annual leave is a vacation' => ['annual', UserStatusSync::VACATIONING],
			'sick leave is sick' => ['sick', UserStatusSync::SICK_LEAVE],
			'a doctor\'s note is out of office' => ['doctors_note', UserStatusSync::OUT_OF_OFFICE],
			'a sick child is out of office' => ['child_sick', UserStatusSync::OUT_OF_OFFICE],
			'a work prohibition is out of office' => ['work_prohibition', UserStatusSync::OUT_OF_OFFICE],
			'unpaid leave is out of office' => ['unpaid', UserStatusSync::OUT_OF_OFFICE],
			'special leave is out of office' => ['special', UserStatusSync::OUT_OF_OFFICE],
			'family leave is out of office' => ['family', UserStatusSync::OUT_OF_OFFICE],
			'confidential leave is out of office' => ['maternity', UserStatusSync::OUT_OF_OFFICE],
		];
	}

	#[DataProvider('typeStatuses')]
	public function testEachTypeShowsAsItsStatus(string $key, string $status): void {
		$this->leave = [$this->request($key, '2026-12-07', '2026-12-11')];

		$this->service->reconcile('robin');

		self::assertSame([['robin', null, $status]], $this->synced);
	}

	public function testSickLeaveShowsAsOutOfOfficeWhenThePersonHidesIt(): void {
		$this->sickAsOutOfOffice = true;
		$this->leave = [$this->request('sick', '2026-12-01', '2026-12-07')];

		$this->service->reconcile('robin');

		self::assertSame([['robin', null, UserStatusSync::OUT_OF_OFFICE]], $this->synced);
		self::assertSame([['robin', '2026-12-01', UserStatusSync::OUT_OF_OFFICE]], $this->outOfOffice);
	}

	public function testSickLeaveShowsAsOutOfOfficeWhenTheAdminKeepsItFromColleagues(): void {
		$this->colleaguesSeeSick = false;
		$this->leave = [$this->request('sick', '2026-12-01', '2026-12-07')];

		$this->service->reconcile('robin');

		self::assertSame([['robin', null, UserStatusSync::OUT_OF_OFFICE]], $this->synced);
	}

	public function testOnlyLeaveCoveringTheirOwnTodayCounts(): void {
		$this->stored['robin'] = $this->presence('robin', UserStatusSync::VACATIONING);
		$this->leave = [
			$this->request('annual', '2026-12-01', '2026-12-06'),
			$this->request('annual', '2026-12-08', '2026-12-10'),
		];

		$this->service->reconcile('robin');

		self::assertSame([['robin', UserStatusSync::VACATIONING, null]], $this->synced, 'ended yesterday, starts tomorrow: back to their own');
		self::assertSame(['robin'], $this->todayAskedFor, 'in their own timezone');
	}

	/** @return array<string, array{string}> */
	public static function notShown(): array {
		return [
			'the setting is off' => ['enabled'],
			'the account is disabled' => ['accountEnabled'],
			'not an active employee' => ['active'],
			'the app is not enabled for them' => ['appEnabled'],
		];
	}

	#[DataProvider('notShown')]
	public function testNothingIsShownAndWhatWasSetGoes(string $off): void {
		$this->{$off} = false;
		$this->stored['robin'] = $this->presence('robin', UserStatusSync::VACATIONING);
		$this->leave = [$this->request('annual', '2026-12-07', '2026-12-07')];

		$this->service->reconcile('robin');

		self::assertSame([['robin', UserStatusSync::VACATIONING, null]], $this->synced);
	}

	public function testAFailureNeverReachesTheLeaveWorkflow(): void {
		$this->leave = [$this->request('annual', '2026-12-07', '2026-12-07')];
		$this->fail = true;
		$this->logger->expects(self::once())->method('warning');

		$this->service->reconcile('robin');
	}

	public function testEverybodyRunCoversThePeopleOnLeaveAndThoseWithSomethingSet(): void {
		$this->stored['kim'] = $this->presence('kim', UserStatusSync::SICK_LEAVE);
		$this->leave = [$this->request('annual', '2026-12-07', '2026-12-09')];

		$this->service->reconcileAll();

		self::assertSame([
			['kim', UserStatusSync::SICK_LEAVE, null],
			['robin', null, UserStatusSync::VACATIONING],
		], $this->synced);
	}

	public function testWithTheSettingOffTheEverybodyRunOnlyRemoves(): void {
		$this->enabled = false;
		$this->stored['kim'] = $this->presence('kim', UserStatusSync::SICK_LEAVE);
		$this->leave = [$this->request('annual', '2026-12-07', '2026-12-09')];
		$this->requests->expects(self::never())->method('findInForceBetween');

		$this->service->reconcileAll();

		self::assertSame([['kim', UserStatusSync::SICK_LEAVE, null]], $this->synced);
	}

	public function testTheOutOfOfficeCoversTheCurrentLeaveElseTheNextOne(): void {
		$this->leave = [
			$this->request('annual', '2026-12-01', '2026-12-06'),
			$this->request('sick', '2026-12-09', '2026-12-10'),
		];

		$this->service->reconcile('robin');

		self::assertSame([['robin', null, null]], $this->synced, 'no status before the leave');
		self::assertSame([['robin', '2026-12-09', UserStatusSync::SICK_LEAVE]], $this->outOfOffice);
	}

	public function testTheWorkingHoursFollowTheContractOfTheirToday(): void {
		$this->weekdays['robin'] = [1, 2, 3, 4];

		$this->service->reconcileAll();

		self::assertSame([['robin', [1, 2, 3, 4]]], $this->workingHours);
	}

	#[DataProvider('notShown')]
	public function testTheWorkingHoursAreLeftAloneFor(string $off): void {
		$this->{$off} = false;
		$this->weekdays['robin'] = [1, 2, 3, 4];

		$this->service->reconcile('robin');

		self::assertSame([['robin', null]], $this->workingHours);
		self::assertSame([['robin', null, null]], $this->outOfOffice);
	}

	private function request(string $key, string $start, string $end, string $owner = 'robin'): LeaveRequest {
		$request = new LeaveRequest();
		$request->setEmployeeUid($owner);
		$request->setTypeId((int)array_search($key, self::TYPES, true) + 1);
		$request->setStartDate($start);
		$request->setEndDate($end);
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		return $request;
	}

	private function presence(string $uid, ?string $status): Presence {
		$presence = new Presence();
		$presence->setEmployeeUid($uid);
		$presence->setStatusMessage($status);
		return $presence;
	}
}
