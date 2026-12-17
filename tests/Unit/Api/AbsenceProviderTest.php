<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Api;

use OCA\Absence\Api\Absence;
use OCA\Absence\Api\AbsenceProvider;
use OCA\Absence\Db\Holiday;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\LeaveVisibility;
use OCA\Absence\Service\PersonalDefaultsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AbsenceProviderTest extends TestCase {
	private LeaveRequestMapper&MockObject $requestMapper;
	private PersonalDefaultsService&MockObject $personalDefaults;
	private ConfigService&MockObject $config;
	private EmployeeService&MockObject $employees;
	private EmployeeDirectory&MockObject $directory;
	private HolidayService&MockObject $holidays;
	private IEventDispatcher&MockObject $dispatcher;
	private ClockService&MockObject $clock;
	private string $today = '2026-12-01';
	private AbsenceProvider $provider;
	private bool $colleaguesSeeSick = true;
	/** @var list<string> */
	private array $hidingSick = [];

	protected function setUp(): void {
		parent::setUp();
		$this->requestMapper = $this->createMock(LeaveRequestMapper::class);
		$types = [
			1 => $this->type(1, 'annual', false),
			2 => $this->type(2, 'sick', false),
			3 => $this->type(3, 'unpaid', false),
			4 => $this->type(4, 'doctors_note', true),
			8 => $this->type(8, 'parental', true),
		];
		$leaveTypeMapper = $this->createMock(LeaveTypeMapper::class);
		$leaveTypeMapper->method('findAll')->willReturn(array_values($types));
		$leaveTypeMapper->method('find')->willReturnCallback(static fn (int $id): LeaveType => $types[$id] ?? throw new DoesNotExistException('none'));
		$this->personalDefaults = $this->createMock(PersonalDefaultsService::class);
		$this->config = $this->createMock(ConfigService::class);
		$this->employees = $this->createMock(EmployeeService::class);
		$this->directory = $this->createMock(EmployeeDirectory::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->holidays = $this->createMock(HolidayService::class);
		$this->config->method('colleaguesSeeSickLeave')->willReturnCallback(fn (): bool => $this->colleaguesSeeSick);
		$this->config->method('isSickShownAsOutOfOffice')->willReturnCallback(fn (string $uid): bool => in_array($uid, $this->hidingSick, true));
		$visibility = new LeaveVisibility($leaveTypeMapper, $this->config, $this->createMock(IUserConfig::class));
		$this->clock = $this->createMock(ClockService::class);
		$this->clock->method('serverToday')->willReturnCallback(fn (): string => $this->today);
		$this->provider = new AbsenceProvider($this->requestMapper, $leaveTypeMapper, $this->personalDefaults, $this->holidays, $this->employees, $this->config, $this->directory, $visibility, $this->dispatcher, $this->clock);
	}

	private function type(int $id, string $key, bool $hrOnly): LeaveType {
		$type = new LeaveType();
		$type->setId($id);
		$type->setKey($key);
		$type->setLabel(ucfirst($key));
		$type->setHrOnly($hrOnly);
		return $type;
	}

	private function request(int $id, int $typeId, string $start, string $status): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId($id);
		$request->setEmployeeUid('alice');
		$request->setTypeId($typeId);
		$request->setStartDate($start);
		$request->setEndDate($start);
		$request->setWorkingDays(1.0);
		$request->setStatus($status);
		return $request;
	}

	public function testFieldsOverrideTheStoredOnes(): void {
		$absence = $this->provider->toAbsence($this->request(10, 1, '2026-03-10', LeaveRequest::STATUS_APPROVED), ['startDate' => '2026-03-02', 'endDate' => '2026-03-04', 'workingDays' => 3.0]);
		self::assertSame(['2026-03-02', '2026-03-04', 3.0], [$absence->startDate, $absence->endDate, $absence->workingDays]);
	}

	public function testVacationIsNamed(): void {
		$absence = $this->provider->toAbsence($this->request(5, 1, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertSame(['annual', 'Annual'], [$absence->typeKey, $absence->typeLabel]);
	}

	public function testSickLeaveIsNamedWhileColleaguesMaySeeIt(): void {
		$absence = $this->provider->toAbsence($this->request(5, 2, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertSame(['sick', 'Sick'], [$absence->typeKey, $absence->typeLabel]);
	}

	public function testSickLeaveTheAdminKeepsFromColleaguesIsNotNamed(): void {
		$this->colleaguesSeeSick = false;
		$absence = $this->provider->toAbsence($this->request(5, 2, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertSame([null, null], [$absence->typeKey, $absence->typeLabel]);
		self::assertSame(['2026-02-02', Absence::STATUS_APPROVED], [$absence->startDate, $absence->status]);
		self::assertSame([null, null], [$absence->jsonSerialize()['typeKey'], $absence->jsonSerialize()['typeLabel']]);
	}

	public function testSickLeaveThePersonHidesIsNotNamed(): void {
		$this->hidingSick = ['alice'];
		$absence = $this->provider->toAbsence($this->request(5, 2, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertSame([null, null], [$absence->typeKey, $absence->typeLabel]);
	}

	/**
	 * @return array<string, array{int}>
	 */
	public static function absentTypes(): array {
		return [
			'unpaid' => [3],
			'a category of sick leave' => [4],
			'confidential' => [8],
			'unknown' => [99],
		];
	}

	#[DataProvider('absentTypes')]
	public function testEveryOtherTypeIsNotNamed(int $typeId): void {
		$absence = $this->provider->toAbsence($this->request(5, $typeId, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertSame([null, null], [$absence->typeKey, $absence->typeLabel]);
	}

	public function testTheTypeBeforeAnEditFollowsTheSameRule(): void {
		$request = $this->request(5, 1, '2026-02-02', LeaveRequest::STATUS_APPROVED);
		self::assertNull($this->provider->toAbsence($request, ['typeId' => 8])->typeKey);
		self::assertSame('sick', $this->provider->toAbsence($request, ['typeId' => 2])->typeKey);
	}

	public function testWorkSettingsComeFromThePersonalDefaults(): void {
		$this->personalDefaults->method('resolve')->with('alice')->willReturn([
			'workWeekdays' => '4,2,3,9,2',
			'holidayCountry' => 'de',
			'holidayRegion' => 'by',
		]);
		self::assertSame(
			['workWeekdays' => [2, 3, 4], 'holidayCountry' => 'DE', 'holidayRegion' => 'BY'],
			$this->provider->getWorkingDaysSettings('alice'),
		);
	}

	public function testWorkSettingsWithoutHolidayRegion(): void {
		$this->personalDefaults->method('resolve')->willReturn([
			'workWeekdays' => '1,2,3,4,5',
			'holidayCountry' => '',
			'holidayRegion' => '',
		]);
		$settings = $this->provider->getWorkingDaysSettings('bob');
		self::assertNull($settings['holidayCountry']);
		self::assertNull($settings['holidayRegion']);
	}

	public function testStatuses(): void {
		self::assertSame(Absence::STATUS_APPROVED, AbsenceProvider::status(LeaveRequest::STATUS_WITHDRAWAL_PENDING));
		self::assertSame(Absence::STATUS_PENDING, AbsenceProvider::status(LeaveRequest::STATUS_PENDING));
		self::assertSame(Absence::STATUS_CLOSED, AbsenceProvider::status(LeaveRequest::STATUS_REJECTED));
		self::assertSame(Absence::STATUS_CLOSED, AbsenceProvider::status(LeaveRequest::STATUS_CANCELLED));
	}

	public function testAvailabilityFollowsTheContractLeaveAndHolidays(): void {
		$this->directory->method('filterActive')->willReturn(['robin']);
		$this->config->method('getRegionCodes')->willReturn(['robin' => 'DE-BY']);
		$this->employees->method('getContract')->willReturn(['start' => '2026-03-03', 'end' => null, 'periods' => [
			['from' => '2026-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
		]]);
		$holiday = new Holiday();
		$holiday->setDate('2026-03-05');
		$this->holidays->method('forRegions')->with(['DE-BY'], '2026-03-02', '2026-03-08')->willReturn([$holiday]);
		$leave = $this->request(7, 1, '2026-03-04', LeaveRequest::STATUS_APPROVED);
		$leave->setEmployeeUid('robin');
		$this->requestMapper->method('findForEmployeesInRange')->with(['robin'], '2026-03-02', '2026-03-08', LeaveRequest::USED_STATUSES)->willReturn([$leave]);

		self::assertSame(['robin' => [
			'2026-03-02' => false, // before the contract starts
			'2026-03-03' => true,
			'2026-03-04' => false, // approved leave
			'2026-03-05' => false, // public holiday of the region
			'2026-03-06' => true,
			'2026-03-07' => false, // not a working day
			'2026-03-08' => false,
		]], $this->provider->getAvailability(['robin'], '2026-03-02', '2026-03-08'));
	}

	public function testAvailabilityDoesNotTellTheContractEnd(): void {
		$periods = [
			['from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
			['from' => '2026-07-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80],
		];
		$this->directory->method('filterActive')->willReturn(['leaving', 'staying']);
		$this->employees->method('getContract')->willReturnMap([
			['leaving', ['start' => '2026-03-02', 'end' => '2026-12-29', 'periods' => $periods]],
			['staying', ['start' => '2026-03-02', 'end' => null, 'periods' => $periods]],
		]);

		$availability = $this->provider->getAvailability(['leaving', 'staying'], '2026-12-28', '2027-01-03');

		self::assertSame([
			'2026-12-28' => true,
			'2026-12-29' => true,
			'2026-12-30' => true,
			'2026-12-31' => true,
			'2027-01-01' => false, // a Friday, not in the last period
			'2027-01-02' => false,
			'2027-01-03' => false,
		], $availability['leaving']);
		self::assertSame($availability['staying'], $availability['leaving']);
	}

	public function testAvailabilityEndsOnceTheContractEndHasPassed(): void {
		$this->today = '2026-12-30';
		$this->directory->method('filterActive')->willReturn(['left']);
		$this->employees->method('getContract')->willReturn(
			['start' => '2026-03-02', 'end' => '2026-12-29', 'periods' => [['from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]],
		);

		$availability = $this->provider->getAvailability(['left'], '2026-12-28', '2026-12-31');

		self::assertSame([
			'2026-12-28' => true,
			'2026-12-29' => true,
			'2026-12-30' => false,
			'2026-12-31' => false,
		], $availability['left']);
	}

	public function testWorkingTimeSharesTellThePercentageOnlyWhenItChanges(): void {
		$this->config->method('getWorkingTimeApps')->willReturn(['supporttriage']);
		$this->directory->method('filterActive')->willReturn(['robin', 'kim']);
		$this->employees->method('getContract')->willReturnMap([
			['robin', ['start' => '2024-03-01', 'end' => '2027-12-31', 'periods' => [
				['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
				['from' => '2025-01-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 100],
				['from' => '2026-07-01', 'weekdays' => [1, 2, 3], 'percent' => 60],
			]]],
			['kim', ['start' => '2025-01-01', 'end' => null, 'periods' => [
				['from' => '2025-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => null],
			]]],
		]);
		$this->dispatcher->expects(self::once())->method('dispatchTyped')->with(self::callback(
			static fn (CriticalActionPerformedEvent $event): bool => $event->getParameters() === ['userIds' => 'robin, kim', 'appId' => 'supporttriage'],
		));

		self::assertSame([
			'robin' => ['2024-03-01' => 100, '2026-07-01' => 60],
			'kim' => ['2025-01-01' => null],
		], $this->provider->getWorkingTimeShares('supporttriage', ['robin', 'kim', 'robin']));
	}

	public function testWorkingTimeSharesTellAnAppNotAllowedNothing(): void {
		$this->config->method('getWorkingTimeApps')->willReturn(['supporttriage']);
		$this->directory->expects(self::never())->method('filterActive');
		$this->dispatcher->expects(self::never())->method('dispatchTyped');

		self::assertSame([], $this->provider->getWorkingTimeShares('deck', ['robin']));
	}
}
