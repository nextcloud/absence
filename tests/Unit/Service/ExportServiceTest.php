<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\RequestEvent;
use OCA\Absence\Db\RequestEventMapper;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\ExportService;
use OCA\Absence\Service\PeopleFilter;
use OCA\Absence\Service\ReportService;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ExportServiceTest extends TestCase {
	use L10nMockTrait;
	private LeaveRequestMapper&MockObject $requestMapper;
	private RequestEventMapper&MockObject $eventMapper;
	private LeaveTypeMapper&MockObject $leaveTypeMapper;
	private ReportService&MockObject $reportService;
	private IUserManager&MockObject $userManager;
	private PeopleFilter&MockObject $people;
	private ExportService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->requestMapper = $this->createMock(LeaveRequestMapper::class);
		$this->eventMapper = $this->createMock(RequestEventMapper::class);
		$this->leaveTypeMapper = $this->createMock(LeaveTypeMapper::class);
		$this->reportService = $this->createMock(ReportService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->people = $this->createMock(PeopleFilter::class);
		$this->service = new ExportService(
			$this->requestMapper,
			$this->eventMapper,
			$this->leaveTypeMapper,
			$this->reportService,
			$this->people,
			$this->userManager,
			$this->l10nMock(),
		);
	}

	public function testRequestsCsvNeutralizesFormulaInjection(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);

		$request = new LeaveRequest();

		$request->setCreatedAt(new \DateTime('2026-01-01 08:00:00'));
		$request->setId(1);
		$request->setEmployeeUid('evil');
		$request->setTypeId(7);
		$request->setStartDate('2026-01-05');
		$request->setEndDate('2026-01-06');
		$request->setWorkingDays(2.0);
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->requestMapper->method('findAllInRange')->willReturn([$request]);

		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn('=HYPERLINK("https://evil/")');
		$this->userManager->method('get')->willReturn($user);

		$csv = $this->service->requestsCsv('2026-01-01', '2026-01-31')['content'];

		// The dangerous cell must be prefixed with an apostrophe so spreadsheets treat it as text.
		self::assertStringContainsString('\'=HYPERLINK', $csv);
		self::assertStringNotContainsString(',=HYPERLINK', $csv);
	}

	/** @return array<string, array{string, string}> display name => the cell the export writes */
	public static function formulaCells(): array {
		return [
			'equals' => ['=1+2', '"\'=1+2"'],
			'plus' => ['+1+2', '"\'+1+2"'],
			'minus' => ['-1+2', '"\'-1+2"'],
			'at' => ['@SUM(A1)', '"\'@SUM(A1)"'],
			'tab' => ["\t=1+2", "\"'\t=1+2\""],
			'carriage return' => ["\r=1+2", "\"'\r=1+2\""],
			'after spaces' => ['  =1+2', '"\'  =1+2"'],
			'after a quote' => ['"=1+2', '"\'""=1+2"'],
			'after a single quote' => ["'=1+2", "\"''=1+2\""],
			'after a separator' => ['Sam,=1+2', '"Sam,=1+2"'],
			'plain text' => ['Alex Sample', '"Alex Sample"'],
			'a hyphen inside' => ['Anne-Marie Sample', '"Anne-Marie Sample"'],
		];
	}

	/**
	 * A cell that a spreadsheet would read as a formula, also after leading
	 * spaces or quotes, is made text, and every field is quoted so no value
	 * spills into the next cell.
	 */
	#[DataProvider('formulaCells')]
	public function testRequestsCsvWritesEveryCellAsText(string $displayName, string $cell): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$this->requestMapper->method('findAllInRange')->willReturn([$this->approvedRequest(1, 'sam')]);
		$this->userManager->method('get')->willReturn($this->user($displayName, null));

		$lines = explode("\n", $this->service->requestsCsv('2026-01-01', '2026-01-31')['content']);

		self::assertStringStartsWith('"ID","Employee","Account ID",', substr($lines[0], 3));
		self::assertStringStartsWith('"1",' . $cell . ',"sam",""', $lines[1]);
	}

	public function testBalancesCsvKeepsNegativeNumbersNumeric(): void {
		$row = $this->balanceRow('sam', 'Sam Okoro', 'Vacation');
		$row['manualAdjustment'] = -2.0;
		$this->reportService->method('balancesReport')->willReturn([$row]);

		$lines = explode("\n", $this->service->balancesCsv(2026)['content']);

		self::assertStringContainsString(',"-2",', $lines[1]);
	}

	public function testRequestsCsvRejectsInvalidDate(): void {
		$this->expectException(ValidationException::class);
		$this->service->requestsCsv('not-a-date', '2026-01-31');
	}

	public function testRequestsCsvRejectsExcessiveRange(): void {
		$this->expectException(ValidationException::class);
		$this->service->requestsCsv('1970-01-01', '2200-01-01');
	}

	public function testRequestsCsvFiltersByGroup(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$alice = new LeaveRequest();
		$alice->setCreatedAt(new \DateTime('2026-01-01 08:00:00'));
		$alice->setId(1);
		$alice->setEmployeeUid('alice');
		$alice->setTypeId(1);
		$alice->setStartDate('2026-01-05');
		$alice->setEndDate('2026-01-06');
		$alice->setWorkingDays(2.0);
		$alice->setStatus(LeaveRequest::STATUS_APPROVED);
		$bob = clone $alice;
		$bob->setId(2);
		$bob->setEmployeeUid('bob');
		$this->requestMapper->method('findAllInRange')->willReturn([$alice, $bob]);
		$this->people->method('uids')->with(['group' => 'team', 'manager' => null, 'region' => null])->willReturn(['alice' => true]);

		$export = $this->service->requestsCsv('2026-01-01', '2026-01-31', ['group' => 'team']);

		self::assertStringContainsString('alice', $export['content']);
		self::assertStringNotContainsString('bob', $export['content']);
		self::assertStringContainsString('team', $export['filename']);
	}

	public function testRequestsCsvKeepsTheTypeTheStatusesAndThePersonAsked(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$request = static function (int $id, string $uid, int $typeId, string $status): LeaveRequest {
			$request = new LeaveRequest();
			$request->setCreatedAt(new \DateTime('2026-01-01 08:00:00'));
			$request->setId($id);
			$request->setEmployeeUid($uid);
			$request->setTypeId($typeId);
			$request->setStartDate('2026-01-05');
			$request->setEndDate('2026-01-06');
			$request->setWorkingDays(2.0);
			$request->setStatus($status);
			return $request;
		};
		$this->requestMapper->method('findAllInRange')->willReturn([
			$request(1, 'alice', 1, LeaveRequest::STATUS_APPROVED),
			$request(2, 'alice', 2, LeaveRequest::STATUS_APPROVED),
			$request(3, 'alice', 1, LeaveRequest::STATUS_CANCELLED),
			$request(4, 'bob', 1, LeaveRequest::STATUS_PENDING),
			$request(5, 'carol', 1, LeaveRequest::STATUS_APPROVED),
		]);
		$this->people->method('uids')->willReturn(['alice' => true, 'bob' => true]);
		$ids = fn (array $filter): array => array_map(
			static fn (string $line): string => trim(explode(',', $line)[0], '"'),
			array_slice(array_filter(explode("\n", trim($this->service->requestsCsv('2026-01-01', '2026-01-31', $filter)['content']))), 1),
		);

		self::assertSame(['1', '4'], array_values($ids(['typeId' => 1, 'statuses' => [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_PENDING]])));
		self::assertSame(['1', '2', '3'], array_values($ids(['employeeUid' => 'alice'])));
		// somebody the people filter leaves out stays out
		self::assertSame([], $ids(['employeeUid' => 'carol']));
	}

	public function testBalancesCsvPassesTheGroupToTheReport(): void {
		$this->reportService->expects(self::once())->method('balancesReport')
			->with(2026, 'team')->willReturn([]);

		$this->service->balancesCsv(2026, 'team');
	}

	private function user(string $displayName, ?string $email): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn($displayName);
		$user->method('getEMailAddress')->willReturn($email);
		return $user;
	}

	private function approvedRequest(int $id, string $employeeUid): LeaveRequest {
		$request = new LeaveRequest();
		$request->setCreatedAt(new \DateTime('2026-01-01 08:00:00'));
		$request->setId($id);
		$request->setEmployeeUid($employeeUid);
		$request->setTypeId(1);
		$request->setStartDate('2026-01-05');
		$request->setEndDate('2026-01-06');
		$request->setWorkingDays(2.0);
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		return $request;
	}

	/** @return list<list<string>> the cells of every line */
	private function cells(string $csv): array {
		$lines = explode("\n", trim(substr($csv, 3)));
		return array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
	}

	/** @return array<string,mixed> */
	private function balanceRow(string $uid, string $displayName, string $typeLabel): array {
		return [
			'employeeUid' => $uid, 'displayName' => $displayName, 'year' => 2026, 'typeLabel' => $typeLabel,
			'entitlement' => 30.0, 'baseDays' => 30.0, 'carryOverDays' => 0.0, 'manualAdjustment' => 0.0,
			'used' => 2.0, 'pending' => 0.0, 'remaining' => 28.0, 'available' => 28.0,
		];
	}

	public function testRequestsCsvTellsTwoPeopleWithTheSameNameApart(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$this->requestMapper->method('findAllInRange')->willReturn([
			$this->approvedRequest(1, 'jmiller'),
			$this->approvedRequest(2, 'jmiller2'),
		]);
		$users = [
			'jmiller' => $this->user('Jo Miller', 'jo.miller@example.com'),
			'jmiller2' => $this->user('Jo Miller', 'jo.miller2@example.com'),
		];
		// One lookup per row, as before the columns were added.
		$this->userManager->expects(self::exactly(2))->method('get')
			->willReturnCallback(static fn (string $uid): ?IUser => $users[$uid] ?? null);

		$rows = $this->cells($this->service->requestsCsv('2026-01-01', '2026-01-31')['content']);

		self::assertSame(
			['ID', 'Employee', 'Account ID', 'Email', 'Manager', 'Type', 'Start', 'End', 'Working days', 'Status', 'Entered by', 'Entered at', 'Approved by', 'Approved at', 'Declined by', 'Declined at', 'Cancelled by', 'Cancelled at'],
			$rows[0],
		);
		self::assertSame(['1', 'Jo Miller', 'jmiller', 'jo.miller@example.com', '', '1', '2026-01-05', '2026-01-06', '2', 'APPROVED', '', '2026-01-01 08:00', '', '', '', '', '', ''], $rows[1]);
		self::assertSame(['Jo Miller', 'jmiller2', 'jo.miller2@example.com'], array_slice($rows[2], 1, 3));
	}

	public function testRequestsCsvSaysWhoEnteredAndWhoApprovedEachRequest(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$asked = $this->approvedRequest(1, 'alice');
		$asked->setCreatedAt(new \DateTime('2026-01-02 09:00:00'));
		$recorded = $this->approvedRequest(2, 'bob');
		$recorded->setCreatedAt(new \DateTime('2026-01-03 10:00:00'));
		$this->requestMapper->method('findAllInRange')->willReturn([$asked, $recorded]);
		$this->userManager->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => ['alice' => 'Alice Adams', 'dave' => 'Dave Doe', 'eve' => 'Eve Evans'][$uid]);
		$event = static function (int $requestId, string $type, ?string $actor, string $at): RequestEvent {
			$e = new RequestEvent();
			$e->setRequestId($requestId);
			$e->setEventType($type);
			$e->setActorUid($actor);
			$e->setCreatedAt(new \DateTime($at));
			return $e;
		};
		$this->eventMapper->expects(self::once())->method('findOfTypesForRequests')->with([1, 2])->willReturn([
			$event(1, 'request_created', 'alice', '2026-01-02 09:00:00'),
			$event(2, 'request_created', 'eve', '2026-01-03 10:00:00'),
			$event(1, 'request_approved', 'eve', '2026-01-04 11:00:00'),
			// a later approval, after an edit, is the one that counts
			$event(1, 'request_approved', 'dave', '2026-01-05 12:00:00'),
		]);

		$rows = $this->cells($this->service->requestsCsv('2026-01-01', '2026-01-31')['content']);

		self::assertSame(['Alice Adams', '2026-01-02 09:00', 'Dave Doe', '2026-01-05 12:00', '', '', '', ''], array_slice($rows[1], 10));
		// recorded by HR: entered, never approved
		self::assertSame(['Eve Evans', '2026-01-03 10:00', '', '', '', '', '', ''], array_slice($rows[2], 10));
	}

	public function testRequestsCsvSaysWhoDeclinedAndWhoCancelled(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$declined = $this->approvedRequest(1, 'alice');
		$declined->setStatus(LeaveRequest::STATUS_REJECTED);
		$cancelled = $this->approvedRequest(2, 'alice');
		$cancelled->setStatus(LeaveRequest::STATUS_CANCELLED);
		$withdrawn = $this->approvedRequest(3, 'alice');
		$withdrawn->setStatus(LeaveRequest::STATUS_CANCELLED);
		$this->requestMapper->method('findAllInRange')->willReturn([$declined, $cancelled, $withdrawn]);
		$this->userManager->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => ['alice' => 'Alice Adams', 'dave' => 'Dave Doe'][$uid]);
		$event = static function (int $requestId, string $type, string $actor, string $at): RequestEvent {
			$e = new RequestEvent();
			$e->setRequestId($requestId);
			$e->setEventType($type);
			$e->setActorUid($actor);
			$e->setCreatedAt(new \DateTime($at));
			return $e;
		};
		$this->eventMapper->method('findOfTypesForRequests')->willReturn([
			$event(1, 'request_rejected', 'dave', '2026-01-02 09:00:00'),
			$event(2, 'request_approved', 'dave', '2026-01-02 10:00:00'),
			$event(2, 'request_cancelled', 'alice', '2026-01-03 11:00:00'),
			// the manager agreed to take back approved leave
			$event(3, 'withdrawal_approved', 'dave', '2026-01-04 12:00:00'),
		]);

		$rows = $this->cells($this->service->requestsCsv('2026-01-01', '2026-01-31')['content']);

		self::assertSame(['', '', 'Dave Doe', '2026-01-02 09:00', '', ''], array_slice($rows[1], 12));
		self::assertSame(['Dave Doe', '2026-01-02 10:00', '', '', 'Alice Adams', '2026-01-03 11:00'], array_slice($rows[2], 12));
		self::assertSame(['', '', '', '', 'Dave Doe', '2026-01-04 12:00'], array_slice($rows[3], 12));
	}

	public function testRequestsCsvKeepsTheAccountIdOfADeletedAccount(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$this->requestMapper->method('findAllInRange')->willReturn([$this->approvedRequest(1, 'gone')]);
		$this->userManager->method('get')->willReturn(null);

		$rows = $this->cells($this->service->requestsCsv('2026-01-01', '2026-01-31')['content']);

		self::assertSame(['gone', 'gone', ''], array_slice($rows[1], 1, 3));
	}

	public function testRequestsCsvNeutralizesAFormulaInTheAccountIdAndTheEmail(): void {
		$this->leaveTypeMapper->method('findAll')->willReturn([]);
		$this->requestMapper->method('findAllInRange')->willReturn([$this->approvedRequest(1, '=cmd')]);
		$this->userManager->method('get')->willReturn($this->user('Sam Okoro', '+sum(a1)@example.com'));

		$rows = $this->cells($this->service->requestsCsv('2026-01-01', '2026-01-31')['content']);

		self::assertSame(['Sam Okoro', "'=cmd", "'+sum(a1)@example.com"], array_slice($rows[1], 1, 3));
	}

	public function testBalancesCsvIdentifiesEachPersonAndLooksThemUpOnce(): void {
		$this->reportService->method('balancesReport')->willReturn([
			$this->balanceRow('jmiller', 'Jo Miller', 'Vacation'),
			$this->balanceRow('jmiller', 'Jo Miller', 'Special leave'),
			$this->balanceRow('jmiller2', 'Jo Miller', 'Vacation'),
			$this->balanceRow('gone', 'gone', 'Vacation'),
			$this->balanceRow('@evil', 'Sam Okoro', 'Vacation'),
		]);
		$users = [
			'jmiller' => $this->user('Jo Miller', 'jo.miller@example.com'),
			'jmiller2' => $this->user('Jo Miller', null),
			'@evil' => $this->user('Sam Okoro', '=1+1@example.com'),
		];
		// Five rows, four people: nobody is looked up twice.
		$this->userManager->expects(self::exactly(4))->method('get')
			->willReturnCallback(static fn (string $uid): ?IUser => $users[$uid] ?? null);

		$rows = $this->cells($this->service->balancesCsv(2026)['content']);

		self::assertSame(
			['Employee', 'Account ID', 'Email', 'Year', 'Type', 'Entitlement', 'Base', 'Carry-over', 'Adjustment', 'Used', 'Pending', 'Remaining', 'Available'],
			$rows[0],
		);
		self::assertSame(['Jo Miller', 'jmiller', 'jo.miller@example.com', '2026', 'Vacation', '30', '30', '0', '0', '2', '0', '28', '28'], $rows[1]);
		self::assertSame(['Jo Miller', 'jmiller', 'jo.miller@example.com', '2026', 'Special leave'], array_slice($rows[2], 0, 5));
		self::assertSame(['Jo Miller', 'jmiller2', ''], array_slice($rows[3], 0, 3));
		self::assertSame(['gone', 'gone', ''], array_slice($rows[4], 0, 3));
		self::assertSame(['Sam Okoro', "'@evil", "'=1+1@example.com"], array_slice($rows[5], 0, 3));
	}
}
