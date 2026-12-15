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
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\LeaveVisibility;
use OCA\Absence\Service\ManagerResolver;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CoverageServiceTest extends TestCase {
	use L10nMockTrait;

	private const ANNUAL = 1;
	private const SICK = 2;
	private const UNPAID = 3;
	private const DOCTORS_NOTE = 4;
	private const TYPE_KEYS = [self::ANNUAL => 'annual', self::SICK => 'sick', self::UNPAID => 'unpaid', self::DOCTORS_NOTE => 'doctors_note'];

	private LeaveRequestMapper&MockObject $requestMapper;
	private ManagerResolver&MockObject $managerResolver;
	private PermissionService&MockObject $permission;
	private ConfigService&MockObject $config;
	private IUserManager&MockObject $userManager;
	private LeaveTypeMapper&MockObject $leaveTypeMapper;
	/** @var int[] type ids the mapper reports as confidential for this test */
	private array $hrOnlyTypeIds = [];
	private bool $colleaguesSeeSick = true;
	/** @var array<string, bool> uid => whether they hide their sick leave, for those who chose */
	private array $hidingSick = [];
	private IUserConfig&MockObject $userConfig;
	private CoverageService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->requestMapper = $this->createMock(LeaveRequestMapper::class);
		$this->managerResolver = $this->createMock(ManagerResolver::class);
		$this->permission = $this->createMock(PermissionService::class);
		$this->config = $this->createMock(ConfigService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		// Names come from the accounts a test hands out
		$this->userManager->method('getDisplayName')->willReturnCallback(fn (string $uid): ?string => $this->userManager->get($uid)?->getDisplayName());
		$this->leaveTypeMapper = $this->createMock(LeaveTypeMapper::class);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturnCallback(fn (): array => $this->hrOnlyTypeIds);
		$this->leaveTypeMapper->method('find')->willReturnCallback(static function (int $id): LeaveType {
			$type = new LeaveType();
			$type->setId($id);
			$type->setKey(self::TYPE_KEYS[$id] ?? throw new DoesNotExistException('none'));
			$type->setHrOnly($id === self::DOCTORS_NOTE);
			return $type;
		});
		$this->config->method('colleaguesSeeSickLeave')->willReturnCallback(fn (): bool => $this->colleaguesSeeSick);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->userConfig->method('getValuesByUsers')->willReturnCallback(fn (): array => $this->hidingSick);
		$this->service = new CoverageService(
			$this->requestMapper,
			$this->leaveTypeMapper,
			$this->managerResolver,
			$this->permission,
			$this->config,
			new LeaveVisibility($this->leaveTypeMapper, $this->config, $this->userConfig),
			new EmployeeDirectory(
				$this->userManager,
				$this->createMock(IGroupManager::class),
				$this->createMock(ConfigService::class),
				$this->createMock(\Psr\Log\LoggerInterface::class),
			),
			$this->userManager,
			$this->l10nMock(),
			$this->createMock(ReplacementMapper::class),
		);
	}

	private function request(int $id, string $employeeUid, int $typeId = self::UNPAID): LeaveRequest {
		$r = new LeaveRequest();
		$r->setId($id);
		$r->setEmployeeUid($employeeUid);
		$r->setTypeId($typeId);
		$r->setStartDate('2026-01-10');
		$r->setEndDate('2026-01-12');
		$r->setStatus(LeaveRequest::STATUS_APPROVED);
		return $r;
	}

	private function leave(int $id, string $employeeUid, string $start, string $end, ?string $managerUid = null): LeaveRequest {
		$r = $this->request($id, $employeeUid);
		$r->setStartDate($start);
		$r->setEndDate($end);
		$r->setManagerUid($managerUid);
		$r->setStatus(LeaveRequest::STATUS_PENDING);
		return $r;
	}

	public function testOthersOffForNamesTheTeamMatesOffDuringEachRequestOfAQueue(): void {
		$this->managerResolver->method('getPeers')->willReturnMap([
			['alice', ['bob', 'charlie']],
			['charlie', ['alice', 'bob']],
			['frank', ['grace']],
		]);
		$this->userManager->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn(ucfirst($uid) . ' Test');
			return $user;
		});
		$alice = $this->leave(1, 'alice', '2026-12-21', '2026-12-24', 'dave');
		$charlie = $this->leave(2, 'charlie', '2027-01-11', '2027-01-15', 'dave');
		$frank = $this->leave(3, 'frank', '2026-12-21', '2026-12-21', 'eve');

		// One read for the whole queue, over the dates of all its requests
		$this->requestMapper->expects(self::once())->method('findForEmployeesInRange')
			->with(self::callback(static function (array $uids): bool {
				sort($uids);
				return $uids === ['alice', 'bob', 'charlie', 'grace'];
			}), '2026-12-21', '2027-01-15')
			->willReturn([
				$alice,
				$charlie,
				$this->leave(10, 'bob', '2026-12-21', '2026-12-23'),
				$this->leave(11, 'bob', '2026-12-24', '2026-12-24'),
				$this->leave(12, 'grace', '2026-12-18', '2026-12-21'),
			]);

		$result = $this->service->othersOffFor([$alice, $charlie, $frank]);

		self::assertSame([
			1 => ['Bob Test'],
			2 => [],
			3 => ['Grace Test'],
		], $result);
	}

	public function testTheTeamOfARequestIsTheCurrentOneNotTheManagerAskedAtTheTime(): void {
		// The request was made under dave, the employee has moved to eve's team since.
		$this->managerResolver->method('getDirectReports')->willReturnMap([['dave', ['alice', 'bob']], ['alice', []]]);
		$this->managerResolver->method('getPeers')->with('alice')->willReturn(['grace']);
		$this->userManager->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn(ucfirst($uid) . ' Test');
			return $user;
		});
		$alice = $this->leave(1, 'alice', '2026-12-21', '2026-12-24', 'dave');
		$read = [];
		$this->requestMapper->method('findForEmployeesInRange')->willReturnCallback(
			function (array $uids) use (&$read): array {
				$read[] = $uids;
				return [$this->leave(10, 'bob', '2026-12-21', '2026-12-23'), $this->leave(12, 'grace', '2026-12-22', '2026-12-22')];
			},
		);

		self::assertSame([1 => ['Grace Test']], $this->service->othersOffFor([$alice]));
		$this->service->getRequestCoverage($alice);
		self::assertSame([['grace'], ['grace']], $read);
	}

	public function testALeadIsCoveredByTheTeamTheyLeadNotByTheOtherLeads(): void {
		// Dave leads alice and bob, and shares his own manager with erin
		$this->managerResolver->method('getDirectReports')->willReturnMap([['dave', ['alice', 'bob']], ['alice', []]]);
		$this->managerResolver->method('getPeers')->willReturnMap([['dave', ['erin']], ['alice', ['bob']]]);
		$this->userManager->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn(ucfirst($uid) . ' Test');
			return $user;
		});
		$dave = $this->leave(1, 'dave', '2026-12-21', '2026-12-24', 'frank');
		$alice = $this->leave(2, 'alice', '2026-12-21', '2026-12-24', 'dave');
		$read = [];
		$this->requestMapper->method('findForEmployeesInRange')->willReturnCallback(
			function (array $uids) use (&$read): array {
				$read[] = $uids;
				return [$this->leave(10, 'bob', '2026-12-21', '2026-12-23'), $this->leave(11, 'erin', '2026-12-22', '2026-12-22')];
			},
		);

		self::assertSame([1 => ['Bob Test'], 2 => ['Bob Test']], $this->service->othersOffFor([$dave, $alice]));
		$this->service->getRequestCoverage($dave);
		self::assertSame(['alice', 'bob'], $read[1]);
	}

	public function testOthersOffForAnEmptyQueueReadsNothing(): void {
		$this->requestMapper->expects(self::never())->method('findForEmployeesInRange');

		self::assertSame([], $this->service->othersOffFor([]));
	}

	/**
	 * @return array<string, array{?int, string}> by employee: typeId and shownAs
	 */
	private function coverageFor(?string $viewer, LeaveRequest ...$requests): array {
		$this->config->method('getMaxConcurrentAbsences')->willReturn(0);
		$this->requestMapper->method('findForEmployeesInRange')->willReturn($requests);
		$result = $this->service->getCoverage(array_map(static fn (LeaveRequest $r): string => $r->getEmployeeUid(), $requests), '2026-01-01', '2026-01-31', null, $viewer);
		$byUid = [];
		foreach ($result['events'] as $event) {
			$byUid[$event['employeeUid']] = [$event['typeId'], $event['shownAs']];
		}
		return $byUid;
	}

	public function testAColleagueSeesVacationSickOrAbsentAndNoType(): void {
		$this->permission->method('isHr')->willReturn(false);
		$this->managerResolver->method('getDirectReports')->willReturn([]);

		self::assertSame([
			'alice' => [null, 'vacation'],
			'bob' => [null, 'sick'],
			'charlie' => [null, 'absent'],
			'dave' => [null, 'absent'],
		], $this->coverageFor(
			'peer',
			$this->request(1, 'alice', self::ANNUAL),
			$this->request(2, 'bob', self::SICK),
			$this->request(3, 'charlie', self::UNPAID),
			$this->request(4, 'dave', self::DOCTORS_NOTE),
		));
	}

	public function testOwnLeaveKeepsItsType(): void {
		$this->permission->method('isHr')->willReturn(false);
		$this->managerResolver->method('getDirectReports')->willReturn([]);

		self::assertSame([
			'viewer' => [self::UNPAID, 'absent'],
			'colleague' => [null, 'absent'],
		], $this->coverageFor('viewer', $this->request(1, 'viewer'), $this->request(2, 'colleague')));
	}

	public function testHrSeesTheType(): void {
		// HR record sick leave and can open any request to read its type, so hiding it
		// on the who's-off timeline protects nothing
		$this->permission->method('isHr')->with('viewer')->willReturn(true);

		self::assertSame(['colleague' => [self::SICK, 'sick']], $this->coverageFor('viewer', $this->request(2, 'colleague', self::SICK)));
	}

	public function testAManagerSeesTheTypeOfTheirOwnReports(): void {
		$this->permission->method('isHr')->willReturn(false);
		$this->managerResolver->method('getDirectReports')->with('boss')->willReturn(['report']);

		self::assertSame([
			'report' => [self::SICK, 'sick'],
			'somebody-elses-report' => [null, 'sick'],
		], $this->coverageFor('boss', $this->request(2, 'report', self::SICK), $this->request(3, 'somebody-elses-report', self::SICK)));
	}

	/** @return array<string, array{array<string, bool>, bool, array<string, array{null, string}>}> */
	public static function hiddenSickLeave(): array {
		return [
			'by the person' => [['alice' => true, 'bob' => false], true, ['alice' => [null, 'absent'], 'bob' => [null, 'sick']]],
			'by the admin for everyone' => [[], false, ['alice' => [null, 'absent'], 'bob' => [null, 'absent']]],
		];
	}

	/**
	 * @param array<string, bool> $hidingSick
	 * @param array<string, array{null, string}> $expected
	 */
	#[DataProvider('hiddenSickLeave')]
	public function testHiddenSickLeaveIsAbsent(array $hidingSick, bool $colleaguesSeeSick, array $expected): void {
		$this->permission->method('isHr')->willReturn(false);
		$this->managerResolver->method('getDirectReports')->willReturn([]);
		$this->hidingSick = $hidingSick;
		$this->colleaguesSeeSick = $colleaguesSeeSick;

		self::assertSame($expected, $this->coverageFor('peer', $this->request(1, 'alice', self::SICK), $this->request(2, 'bob', self::SICK)));
	}

	public function testAnAnonymousCallerLearnsNoType(): void {
		// No viewer to check permissions against, so fail closed rather than reveal.
		$this->permission->expects(self::never())->method('isHr');

		self::assertSame(['colleague' => [null, 'vacation']], $this->coverageFor(null, $this->request(2, 'colleague', self::ANNUAL)));
	}

	public function testTheDaysAreAnObjectInJsonAlsoWhenNobodyIsOff(): void {
		$this->config->method('getMaxConcurrentAbsences')->willReturn(0);
		$this->requestMapper->method('findForEmployeesInRange')->willReturn([]);

		$result = $this->service->getCoverage(['colleague'], '2026-01-01', '2026-01-31', null, 'viewer');

		self::assertSame('{}', json_encode($result['byDate']));
		self::assertSame(0, $result['maxConcurrent']);
	}

	public function testTheDaysCountTheApprovedAbsences(): void {
		$this->config->method('getMaxConcurrentAbsences')->willReturn(0);
		$this->requestMapper->method('findForEmployeesInRange')->willReturn([
			$this->request(2, 'colleague'),
		]);

		$result = $this->service->getCoverage(['colleague'], '2026-01-01', '2026-01-31', null, 'viewer');

		self::assertSame(['2026-01-10' => 1, '2026-01-11' => 1, '2026-01-12' => 1], $result['byDate']);
	}

	/** @return array<string, array{int, int, bool}> */
	public static function thresholds(): array {
		return [
			'below the threshold' => [3, 2, false],
			'at the threshold' => [2, 2, true],
			'no threshold set' => [0, 2, false],
		];
	}

	#[DataProvider('thresholds')]
	public function testADayAtTheThresholdIsAConflict(int $threshold, int $off, bool $conflict): void {
		$this->config->method('getMaxConcurrentAbsences')->willReturn($threshold);
		$requests = array_map(fn (int $i): LeaveRequest => $this->request($i, 'colleague' . $i), range(1, $off));
		$this->requestMapper->method('findForEmployeesInRange')->willReturn($requests);

		$result = $this->service->getCoverage(['colleague1', 'colleague2'], '2026-01-01', '2026-01-31', null, 'viewer');

		self::assertSame($conflict, $result['conflict']);
	}

	public function testRejectsInvalidRange(): void {
		$this->expectException(ValidationException::class);
		$this->service->getCoverage(['viewer'], '2026-13-99', '2026-01-31', null, 'viewer');
	}

	public function testAConfidentialTypeIsNeutralEvenForOneself(): void {
		// §5.7: self-view and the manager relationship stop mattering for
		// confidential categories.
		$this->hrOnlyTypeIds = [3];
		$this->permission->method('isHr')->willReturn(false);
		$this->requestMapper->method('findForEmployeesInRange')->willReturn([$this->request(1, 'viewer')]);

		$result = $this->service->getCoverage(['viewer'], '2026-01-01', '2026-01-31', null, 'viewer');

		self::assertNull($result['events'][0]['typeId']);
	}

	public function testAConfidentialTypeIsVisibleToHr(): void {
		$this->hrOnlyTypeIds = [3];
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$this->requestMapper->method('findForEmployeesInRange')->willReturn([$this->request(1, 'colleague')]);

		$result = $this->service->getCoverage(['colleague'], '2026-01-01', '2026-01-31', null, 'hr');

		self::assertSame(3, $result['events'][0]['typeId']);
	}

	/**
	 * Bob's leave status, whether the caller is HR, whether Bob is their peer,
	 * whether the team calendar is on and the app set up, and the answer.
	 *
	 * @return array<string, array{string, bool, bool, bool, bool, ?bool}>
	 */
	public static function awayCases(): array {
		return [
			'HR, leave asked for' => [LeaveRequest::STATUS_PENDING, true, false, false, true, true],
			'a teammate, leave asked for' => [LeaveRequest::STATUS_ESCALATED, false, true, false, true, true],
			'anybody else, shared calendar, approved' => [LeaveRequest::STATUS_APPROVED, false, false, true, true, true],
			'anybody else, shared calendar, withdrawal pending' => [LeaveRequest::STATUS_WITHDRAWAL_PENDING, false, false, true, true, true],
			'anybody else, shared calendar, leave asked for' => [LeaveRequest::STATUS_PENDING, false, false, true, true, false],
			'anybody else, shared calendar, escalated' => [LeaveRequest::STATUS_ESCALATED, false, false, true, true, false],
			'anybody else, team calendar off' => [LeaveRequest::STATUS_APPROVED, false, false, false, true, null],
			'anybody else, app not set up' => [LeaveRequest::STATUS_APPROVED, false, false, true, false, null],
		];
	}

	#[DataProvider('awayCases')]
	public function testAwayCountsOnlyWhatTheCallerSeesElsewhere(string $status, bool $hr, bool $peer, bool $shared, bool $configured, ?bool $expected): void {
		$this->givenEmployees();
		$this->permission->method('isHr')->willReturn($hr);
		$this->managerResolver->method('getPeers')->with('alice')->willReturn($peer ? ['bob'] : []);
		$this->config->method('isCalDavSharedEnabled')->willReturn($shared);
		$this->config->method('isConfigured')->willReturn($configured);
		$bob = $this->leave(1, 'bob', '2027-03-08', '2027-03-10');
		$bob->setStatus($status);
		$this->requestMapper->method('findForEmployeesInRange')->willReturnCallback(
			static fn (array $uids, string $from, string $to, array $statuses): array => in_array($bob->getStatus(), $statuses, true) ? [$bob] : [],
		);

		self::assertSame($expected, $this->service->isAway('alice', 'bob', '2027-03-08', '2027-03-12'));
	}

	public function testNobodyIsToldWhetherSomebodyIsAnEmployee(): void {
		$this->givenEmployees();
		$this->permission->method('isHr')->willReturn(true);
		$this->requestMapper->expects(self::never())->method('findForEmployeesInRange');

		self::assertNull($this->service->isAway('hr', 'nobody', '2027-03-08', '2027-03-12'));
	}

	public function testABadRangeIsRefusedAlikeForEmployeesAndOthers(): void {
		$this->givenEmployees();
		$messages = [];
		foreach (['bob', 'nobody'] as $uid) {
			try {
				$this->service->isAway('alice', $uid, '2027-01-01', '2028-01-03');
			} catch (ValidationException $e) {
				$messages[$uid] = $e->getMessage();
			}
		}

		self::assertSame(['bob' => 'The selected date range is too large.', 'nobody' => 'The selected date range is too large.'], $messages);
	}

	/**
	 * Every caller is an employee, and every uid but "nobody" is one.
	 */
	private function givenEmployees(): void {
		$this->permission->method('isEmployeeOrHr')->willReturn(true);
		$this->userManager->method('get')->willReturnCallback(fn (string $uid): ?IUser => $uid === 'nobody' ? null : $this->createMock(IUser::class));
	}
}
