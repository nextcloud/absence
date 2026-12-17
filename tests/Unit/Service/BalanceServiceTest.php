<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\Entitlement;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\BalanceService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Tests\Unit\ClockMockTrait;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BalanceServiceTest extends TestCase {
	use ClockMockTrait;
	use L10nMockTrait;

	private LeaveRequestMapper&MockObject $requestMapper;
	private EntitlementMapper&MockObject $entitlementMapper;
	private LeaveTypeMapper&MockObject $leaveTypeMapper;
	private ConfigService&MockObject $config;
	private HolidayService&MockObject $holidays;
	/** @var array{start: ?string, end: ?string, periods: list<array{from: string, weekdays: list<int>, percent: ?int}>} */
	private array $contract = ['start' => null, 'end' => null, 'periods' => []];
	private BalanceService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->requestMapper = $this->createMock(LeaveRequestMapper::class);
		$this->entitlementMapper = $this->createMock(EntitlementMapper::class);
		$this->leaveTypeMapper = $this->createMock(LeaveTypeMapper::class);
		$this->config = $this->createMock(ConfigService::class);
		$employees = $this->createMock(EmployeeService::class);
		$employees->method('getContract')->willReturnCallback(fn (): array => $this->contract);
		$this->holidays = $this->createMock(HolidayService::class);
		$this->service = new BalanceService(
			$this->requestMapper,
			$this->entitlementMapper,
			$this->leaveTypeMapper,
			$this->config,
			$this->clockAtRealTime(),
			$employees,
			$this->holidays,
			$this->l10nMock(),
		);
	}

	private function annualType(int $id = 1): LeaveType {
		$type = new LeaveType();
		$type->setId($id);
		$type->setKey('annual');
		$type->setLabel('Annual leave');
		$type->setCountsAgainstBalance(true);
		return $type;
	}

	private function request(int $id, string $status, float $days, ?int $supersedesId = null, string $start = '2026-08-03'): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId($id);
		$request->setEmployeeUid('alice');
		$request->setTypeId(1);
		$request->setStartDate($start);
		$request->setEndDate($start);
		$request->setWorkingDays($days);
		$request->setStatus($status);
		$request->setSupersedesId($supersedesId);
		return $request;
	}

	/**
	 * The single annual-type balance row for alice in 2026 with a 30-day base.
	 *
	 * @param LeaveRequest[] $requests
	 * @return array<string,mixed>
	 */
	private function annualRow(array $requests): array {
		$this->requestMapper->method('findAllForEmployee')->with('alice')->willReturn($requests);
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$entitlement = new Entitlement();
		$entitlement->setId(7);
		$entitlement->setEmployeeUid('alice');
		$entitlement->setYear(2026);
		$entitlement->setTypeId(1);
		$entitlement->setBaseDays(30.0);
		// Entitlements are fetched once per employee, not once per leave type.
		$this->entitlementMapper->method('findForEmployee')->with('alice', 2026)->willReturn([$entitlement]);

		$rows = $this->service->getBalance('alice', 2026)['balances'];
		$this->assertCount(1, $rows);
		return $rows[0];
	}

	public function testPendingSupersedingEditOnlyCountsTheExtraDays(): void {
		$row = $this->annualRow([
			$this->request(10, LeaveRequest::STATUS_APPROVED, 5.0),
			$this->request(11, LeaveRequest::STATUS_PENDING, 8.0, 10, '2026-08-10'),
		]);
		$this->assertSame(5.0, $row['used']);
		$this->assertSame(3.0, $row['pending']);
		// 30 − 5 used − 3 genuinely pending; before the fix this was 30 − 5 − 8 = 17.
		$this->assertSame(22.0, $row['available']);
	}

	public function testPendingShrinkingEditAddsNothingPending(): void {
		$row = $this->annualRow([
			$this->request(10, LeaveRequest::STATUS_APPROVED, 5.0),
			$this->request(11, LeaveRequest::STATUS_PENDING, 3.0, 10, '2026-08-10'),
		]);
		$this->assertSame(5.0, $row['used']);
		$this->assertSame(0.0, $row['pending']);
		$this->assertSame(25.0, $row['available']);
	}

	public function testUnrelatedPendingRequestCountsInFull(): void {
		$row = $this->annualRow([
			$this->request(10, LeaveRequest::STATUS_APPROVED, 5.0),
			$this->request(11, LeaveRequest::STATUS_PENDING, 8.0, null, '2026-09-07'),
		]);
		$this->assertSame(5.0, $row['used']);
		$this->assertSame(8.0, $row['pending']);
		$this->assertSame(17.0, $row['available']);
	}

	public function testSupersedingEditOfClosedOriginalCountsInFull(): void {
		// The original is no longer counted anywhere, so there is nothing to net against.
		$row = $this->annualRow([
			$this->request(10, LeaveRequest::STATUS_CANCELLED, 5.0),
			$this->request(11, LeaveRequest::STATUS_PENDING, 8.0, 10, '2026-08-10'),
		]);
		$this->assertSame(0.0, $row['used']);
		$this->assertSame(8.0, $row['pending']);
		$this->assertSame(22.0, $row['available']);
	}

	public function testEnsureEntitlementForAnnualUsesConfiguredDefault(): void {
		$this->entitlementMapper->method('findFor')->willThrowException(new DoesNotExistException(''));
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($this->annualType());
		$this->config->method('getDefaultEntitlement')->willReturn(25.0);
		$this->entitlementMapper->method('insert')->willReturnArgument(0);

		$entitlement = $this->service->ensureEntitlement('alice', 2027, 1);
		$this->assertSame(25.0, $entitlement->getBaseDays());
	}

	/**
	 * @return array<string, array{int, float}>
	 */
	public static function contractYears(): array {
		return [
			'year before the start' => [2026, 0.0],
			'year of the start' => [2027, 25.0],
			'year of the end' => [2028, 25.0],
			'year after the end' => [2029, 0.0],
		];
	}

	#[DataProvider('contractYears')]
	public function testTheDefaultOnlyCoversTheYearsOfTheContract(int $year, float $expected): void {
		$this->contract = ['start' => '2027-05-01', 'end' => '2028-01-31', 'periods' => []];
		$this->entitlementMapper->method('findFor')->willThrowException(new DoesNotExistException(''));
		$this->entitlementMapper->method('findForEmployee')->willReturn([]);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($this->annualType());
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$this->config->method('getDefaultEntitlement')->willReturn(25.0);
		$this->entitlementMapper->method('insert')->willReturnArgument(0);

		$this->assertSame($expected, $this->service->getBalance('alice', $year)['balances'][0]['entitlement']);
		$this->assertSame($expected, $this->service->ensureEntitlement('alice', $year, 1)->getBaseDays());
	}

	public function testEnsureEntitlementRejectsAnUnknownLeaveType(): void {
		// The type lookup runs inside the handler for the missing-entitlement case, so a
		// DoesNotExistException raised there is not caught by it. It used to escape as a
		// 500 instead of the 422 a stale type id deserves.
		$this->entitlementMapper->method('findFor')->willThrowException(new DoesNotExistException(''));
		$this->leaveTypeMapper->method('find')->with(99)->willThrowException(new DoesNotExistException(''));

		$this->entitlementMapper->expects(self::never())->method('insert');

		$this->expectException(ValidationException::class);
		$this->service->ensureEntitlement('alice', 2027, 99);
	}

	public function testEnsureEntitlementForOtherTypesStartsAtZero(): void {
		$type = new LeaveType();
		$type->setId(2);
		$type->setKey('special');
		$type->setCountsAgainstBalance(true);
		$this->entitlementMapper->method('findFor')->willThrowException(new DoesNotExistException(''));
		$this->leaveTypeMapper->method('find')->with(2)->willReturn($type);
		$this->config->method('getDefaultEntitlement')->willReturn(25.0);
		$this->entitlementMapper->method('insert')->willReturnArgument(0);

		$entitlement = $this->service->ensureEntitlement('alice', 2027, 2);
		$this->assertSame(0.0, $entitlement->getBaseDays());
	}

	// ---- batch path: SQL aggregates + the netting correction ----

	public function testBatchBalancesBucketAggregatesByStatus(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$this->entitlementMapper->method('findForYear')->willReturn([]);
		$this->config->method('getDefaultEntitlement')->willReturn(28.0);
		$this->requestMapper->method('aggregateWorkingDaysForYear')
			->with(['alice'], 2026)
			->willReturn([
				['employee_uid' => 'alice', 'type_id' => 1, 'status' => LeaveRequest::STATUS_APPROVED, 'days' => 10.0],
				['employee_uid' => 'alice', 'type_id' => 1, 'status' => LeaveRequest::STATUS_PENDING, 'days' => 3.0],
				['employee_uid' => 'alice', 'type_id' => 1, 'status' => LeaveRequest::STATUS_WITHDRAWAL_PENDING, 'days' => 2.0],
			]);
		$this->requestMapper->method('findPendingSupersedingForYear')->willReturn([]);

		$rows = $this->service->getBalancesForEmployees(['alice'], 2026);

		// WITHDRAWAL_PENDING leave is still in force, so it counts as used, not
		// pending: used = 10 approved + 2 withdrawal-pending. That keeps remaining
		// (= entitlement − used) honest, which is what year-end carry-over reads.
		self::assertSame(12.0, $rows['alice'][0]['used']);
		self::assertSame(3.0, $rows['alice'][0]['pending']);
		self::assertSame(16.0, $rows['alice'][0]['remaining']);
		self::assertSame(13.0, $rows['alice'][0]['available']);
	}

	public function testBatchBalancesNetPendingSupersedingEdits(): void {
		// The aggregate counted the 7-day edit in full; only the 2 extra days over
		// its still-approved 5-day original are genuinely pending — the same
		// arithmetic the row-based path applies (§5.3).
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$this->entitlementMapper->method('findForYear')->willReturn([]);
		$this->config->method('getDefaultEntitlement')->willReturn(28.0);
		$this->requestMapper->method('aggregateWorkingDaysForYear')->willReturn([
			['employee_uid' => 'alice', 'type_id' => 1, 'status' => LeaveRequest::STATUS_APPROVED, 'days' => 5.0],
			['employee_uid' => 'alice', 'type_id' => 1, 'status' => LeaveRequest::STATUS_PENDING, 'days' => 7.0],
		]);
		$edit = $this->request(2, LeaveRequest::STATUS_PENDING, 7.0, supersedesId: 1);
		$edit->setEmployeeUid('alice');
		$original = $this->request(1, LeaveRequest::STATUS_APPROVED, 5.0);
		$original->setEmployeeUid('alice');
		$this->requestMapper->method('findPendingSupersedingForYear')->willReturn([$edit]);
		$this->requestMapper->method('findByIds')->with([1])->willReturn([1 => $original]);

		$rows = $this->service->getBalancesForEmployees(['alice'], 2026);

		self::assertSame(5.0, $rows['alice'][0]['used']);
		self::assertSame(2.0, $rows['alice'][0]['pending']);
	}

	public function testBatchNettingIgnoresAnEditWhoseOriginalIsClosed(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$this->entitlementMapper->method('findForYear')->willReturn([]);
		$this->config->method('getDefaultEntitlement')->willReturn(28.0);
		$this->requestMapper->method('aggregateWorkingDaysForYear')->willReturn([
			['employee_uid' => 'alice', 'type_id' => 1, 'status' => LeaveRequest::STATUS_PENDING, 'days' => 7.0],
		]);
		$edit = $this->request(2, LeaveRequest::STATUS_PENDING, 7.0, supersedesId: 1);
		$edit->setEmployeeUid('alice');
		$original = $this->request(1, LeaveRequest::STATUS_CANCELLED, 5.0);
		$original->setEmployeeUid('alice');
		$this->requestMapper->method('findPendingSupersedingForYear')->willReturn([$edit]);
		$this->requestMapper->method('findByIds')->willReturn([1 => $original]);

		$rows = $this->service->getBalancesForEmployees(['alice'], 2026);

		self::assertSame(7.0, $rows['alice'][0]['pending']);
	}

	/**
	 * @return array<string, array{float, list<int>, array<int, float>}>
	 */
	public static function shares(): array {
		return [
			'by working days' => [5.0, [4, 1], [4.0, 1.0]],
			'whole days stay whole when the dates cover more working days' => [5.0, [3, 3], [3.0, 2.0]],
			'the largest remainders get the days left' => [4.0, [1, 1, 3], [1.0, 1.0, 2.0]],
			'a half day saved before full days stays a half day' => [2.5, [3, 2], [1.5, 1.0]],
			'no whole number of half days is split as it is' => [0.3, [1, 2], [0.1, 0.2]],
		];
	}

	/**
	 * @param list<int> $weights
	 * @param array<int, float> $expected
	 */
	#[DataProvider('shares')]
	public function testDaysAreSharedOverMonthsInWholeDays(float $days, array $weights, array $expected): void {
		$shares = BalanceService::share($days, $weights);

		self::assertEqualsWithDelta($expected, $shares, 0.0001);
		self::assertEqualsWithDelta($days, array_sum($shares), 0.0001);
	}

	public function testNothingIsSharedWithoutWeights(): void {
		self::assertSame([], BalanceService::share(2.0, [0, 0]));
	}

	private function leave(int $id, string $start, string $end, float $days): LeaveRequest {
		$request = $this->request($id, LeaveRequest::STATUS_APPROVED, $days, null, $start);
		$request->setEndDate($end);
		return $request;
	}

	public function testAYearWithoutDaysKeepsItsLeaveOverNewYear(): void {
		// 2024 is from before the app was used: no days. Its Christmas leave stays
		// there, so 2025 has room for 6 of the next Christmas, and 1 goes to 2026.
		$requests = [
			$this->leave(1, '2024-10-21', '2024-10-30', 8.0),
			$this->leave(2, '2024-12-23', '2025-01-03', 7.0),
			$this->leave(3, '2025-06-02', '2025-07-01', 22.0),
			$this->leave(4, '2025-12-22', '2026-01-02', 7.0),
		];
		$this->requestMapper->method('findAcrossNewYear')->willReturn([$requests[1], $requests[3]]);
		$this->requestMapper->method('findAllForEmployee')->willReturn($requests);
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$entitlements = [];
		foreach ([2024 => 0.0, 2025 => 28.0, 2026 => 30.0] as $year => $base) {
			$entitlement = new Entitlement();
			$entitlement->setId($year);
			$entitlement->setEmployeeUid('alice');
			$entitlement->setYear($year);
			$entitlement->setTypeId(1);
			$entitlement->setBaseDays($base);
			$entitlements[] = $entitlement;
		}
		$this->entitlementMapper->method('findForEmployee')->willReturn($entitlements);

		$used = [];
		foreach ($this->service->getBalance('alice')['balances'] as $row) {
			$used[$row['year']] = $row['used'];
		}

		self::assertSame([2024 => 15.0, 2025 => 28.0, 2026 => 1.0], [2024 => $used[2024], 2025 => $used[2025], 2026 => $used[2026]]);
	}

	public function testDaysInNextYearAreWhatTheFirstYearHasNoRoomFor(): void {
		$requests = [
			$this->leave(1, '2025-06-02', '2025-06-27', 24.0),
			$this->leave(2, '2025-12-22', '2026-01-02', 7.0),
			$this->leave(3, '2026-03-02', '2026-03-06', 5.0),
		];
		$this->requestMapper->method('findAcrossNewYear')->willReturn([$requests[1]]);
		$this->requestMapper->method('findAllForEmployee')->willReturn($requests);
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$entitlement = new Entitlement();
		$entitlement->setId(1);
		$entitlement->setEmployeeUid('alice');
		$entitlement->setYear(2025);
		$entitlement->setTypeId(1);
		$entitlement->setBaseDays(28.0);
		$this->entitlementMapper->method('findForEmployee')->willReturn([$entitlement]);

		// 4 of the 28 days are left in 2025: 3 of the Christmas leave go to 2026
		self::assertSame(3.0, $this->service->daysInNextYear($requests[1]));
		self::assertSame(0.0, $this->service->daysInNextYear($requests[2]));
	}

	public function testUsedDaysByMonthFollowTheDatesAndTheWorkingDays(): void {
		$requests = [
			$this->leave(1, '2025-06-02', '2025-06-27', 18.0),
			// 7 working days in December and 6 in January (25 December and 1 January are holidays), 10 of the 12 days fit in 2025
			$this->leave(2, '2025-12-22', '2026-01-09', 12.0),
			// Wednesday to Tuesday over a month end: 4 working days in August and 1 in September
			$this->leave(3, '2026-08-26', '2026-09-01', 5.0),
		];
		$this->requestMapper->method('findAcrossNewYear')->willReturn([$requests[1]]);
		$this->requestMapper->method('findAllForEmployee')->willReturn($requests);
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$entitlements = [];
		foreach ([2025 => 28.0, 2026 => 30.0] as $year => $base) {
			$entitlement = new Entitlement();
			$entitlement->setId($year);
			$entitlement->setEmployeeUid('alice');
			$entitlement->setYear($year);
			$entitlement->setTypeId(1);
			$entitlement->setBaseDays($base);
			$entitlements[] = $entitlement;
		}
		$this->entitlementMapper->method('findForEmployee')->willReturn($entitlements);
		$this->holidays->method('forPeople')->willReturn(['alice' => [['date' => '2025-12-25', 'label' => 'Christmas'], ['date' => '2026-01-01', 'label' => 'New Year']]]);

		$rows = [];
		foreach ($this->service->getBalance('alice', null, true)['balances'] as $row) {
			$rows[$row['year']] = [$row['used'], $row['usedByMonth'] ?? null];
		}

		// The balance counts 10 in 2025 and 2 in 2026, the months show when they were taken
		self::assertSame([7.0, [6.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 4.0, 1.0, 0.0, 0.0, 0.0]], $rows[2026]);
		self::assertSame([28.0, [0.0, 0.0, 0.0, 0.0, 0.0, 18.0, 0.0, 0.0, 0.0, 0.0, 0.0, 6.0]], $rows[2025]);
	}

	public function testLeaveOverNewYearShowsInTheMonthsItIsTakenInEvenWhenTheOldYearCountsAllOfIt(): void {
		// 7 working days in December (25 December is a holiday) and 6 in January (1 January is one)
		$requests = [$this->leave(1, '2025-12-22', '2026-01-09', 13.0)];
		$this->requestMapper->method('findAcrossNewYear')->willReturn($requests);
		$this->requestMapper->method('findAllForEmployee')->willReturn($requests);
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->annualType()]);
		$entitlements = [];
		foreach ([2025, 2026] as $year) {
			$entitlement = new Entitlement();
			$entitlement->setId($year);
			$entitlement->setEmployeeUid('alice');
			$entitlement->setYear($year);
			$entitlement->setTypeId(1);
			$entitlement->setBaseDays(30.0);
			$entitlements[] = $entitlement;
		}
		$this->entitlementMapper->method('findForEmployee')->willReturn($entitlements);
		$this->holidays->method('forPeople')->willReturn(['alice' => [['date' => '2025-12-25', 'label' => 'Christmas'], ['date' => '2026-01-01', 'label' => 'New Year']]]);

		$rows = [];
		foreach ($this->service->getBalance('alice', null, true)['balances'] as $row) {
			$rows[$row['year']] = [$row['used'], $row['usedByMonth'] ?? null];
		}

		// 2025 has room for all 13 days, so it counts them, but January still shows the 6 taken then
		self::assertSame([13.0, [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 7.0]], $rows[2025]);
		self::assertSame([0.0, [6.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0]], $rows[2026]);
	}

	public function testUsedDaysByMonthAreOnlyAddedWhenAsked(): void {
		self::assertArrayNotHasKey('usedByMonth', $this->annualRow([$this->request(1, LeaveRequest::STATUS_APPROVED, 2.0)]));
	}
}
