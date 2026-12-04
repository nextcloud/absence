<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Api;

use OCA\Absence\Api\Absence;
use OCA\Absence\Api\AbsenceProvider;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\PersonalDefaultsService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AbsenceProviderTest extends TestCase {
	private LeaveRequestMapper&MockObject $requestMapper;
	private PersonalDefaultsService&MockObject $personalDefaults;
	private ConfigService&MockObject $config;
	private EmployeeService&MockObject $employees;
	private EmployeeDirectory&MockObject $directory;
	private IEventDispatcher&MockObject $dispatcher;
	private AbsenceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		$this->requestMapper = $this->createMock(LeaveRequestMapper::class);
		$leaveTypeMapper = $this->createMock(LeaveTypeMapper::class);
		$leaveTypeMapper->method('findAll')->willReturn([
			$this->type(1, 'annual', false),
			$this->type(2, 'sick', false),
			$this->type(8, 'parental', true),
		]);
		$this->personalDefaults = $this->createMock(PersonalDefaultsService::class);
		$this->config = $this->createMock(ConfigService::class);
		$this->employees = $this->createMock(EmployeeService::class);
		$this->directory = $this->createMock(EmployeeDirectory::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->provider = new AbsenceProvider($this->requestMapper, $leaveTypeMapper, $this->personalDefaults, $this->createMock(HolidayService::class), $this->employees, $this->config, $this->directory, $this->dispatcher);
	}

	private function visibility(string $visibility): void {
		$this->config->method('getSharedCalendarVisibility')->willReturn($visibility);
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

	public function testNeutralVisibilityNamesNoType(): void {
		// A colleague's sick leave stays "Absent" for other apps as on the shared calendar
		$this->visibility(ConfigService::VISIBILITY_NEUTRAL);
		$absence = $this->provider->toAbsence($this->request(5, 2, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertNull($absence->typeKey);
		self::assertNull($absence->typeLabel);
		self::assertSame(['2026-02-02', Absence::STATUS_APPROVED], [$absence->startDate, $absence->status]);
		self::assertSame([null, null], [$absence->jsonSerialize()['typeKey'], $absence->jsonSerialize()['typeLabel']]);
	}

	public function testRevealNamesTheType(): void {
		$this->visibility(ConfigService::VISIBILITY_REVEAL);
		$absence = $this->provider->toAbsence($this->request(5, 2, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertSame(['sick', 'Sick'], [$absence->typeKey, $absence->typeLabel]);
	}

	public function testRevealNeverNamesAConfidentialCategory(): void {
		// §5.7: nobody outside HR learns that this is parental leave
		$this->visibility(ConfigService::VISIBILITY_REVEAL);
		$absence = $this->provider->toAbsence($this->request(5, 8, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertNull($absence->typeKey);
		self::assertNull($absence->typeLabel);
		self::assertSame(Absence::STATUS_APPROVED, $absence->status);
	}

	public function testRevealNamesNoUnknownType(): void {
		$this->visibility(ConfigService::VISIBILITY_REVEAL);
		$absence = $this->provider->toAbsence($this->request(6, 99, '2026-02-02', LeaveRequest::STATUS_APPROVED));
		self::assertNull($absence->typeKey);
	}

	public function testTheTypeBeforeAnEditFollowsTheSameRule(): void {
		$this->visibility(ConfigService::VISIBILITY_REVEAL);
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
			static fn (CriticalActionPerformedEvent $event): bool => $event->getParameters() === ['robin, kim', 'supporttriage'],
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
