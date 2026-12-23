<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Api\Absence;
use OCA\Absence\Api\AbsenceProvider;
use OCA\Absence\Controller\RequestController;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Db\RequestComment;
use OCA\Absence\Db\RequestCommentMapper;
use OCA\Absence\Db\RequestEvent;
use OCA\Absence\Db\RequestEventMapper;
use OCA\Absence\Event\LeaveRequestChangedEvent;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\ActivityPublisher;
use OCA\Absence\Service\AttachmentService;
use OCA\Absence\Service\BalanceService;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\LeaveVisibility;
use OCA\Absence\Service\ManagerAvailability;
use OCA\Absence\Service\ManagerResolver;
use OCA\Absence\Service\NoticeService;
use OCA\Absence\Service\NotificationService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\PersonalDefaultsService;
use OCA\Absence\Service\ReplacementService;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Service\WorkingDayCounter;
use OCA\Absence\Tests\Unit\ClockMockTrait;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCA\Absence\Tests\Unit\TraceArgumentsTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RequestServiceTest extends TestCase {
	/** The `updatedAt` a decider saw, as the API serialises it. */
	private const SEEN = '2026-02-01T10:05:00+00:00';
	use ClockMockTrait;
	use L10nMockTrait;
	use TraceArgumentsTrait;

	private LeaveRequestMapper&MockObject $requestMapper;
	private RequestCommentMapper&MockObject $commentMapper;
	private RequestEventMapper&MockObject $eventMapper;
	private LeaveTypeMapper&MockObject $leaveTypeMapper;
	private EmployeeDirectory&MockObject $employees;
	/** @var string[] uids the directory should report as guests for a given test */
	private array $guestUids = [];
	private ManagerResolver&MockObject $managerResolver;
	private PermissionService&MockObject $permission;
	private CoverageService&MockObject $coverage;
	private BalanceService&MockObject $balances;
	private NoticeService&MockObject $notice;
	private NotificationService&MockObject $notifications;
	private ReplacementMapper&MockObject $replacementMapper;
	/** @var array<int, list<Replacement>> who covers, by request id */
	private array $covering = [];
	/** @var array<int, list<array{string, string, string}>> what was saved, uid and days by request id */
	private array $savedCovering = [];
	private ActivityPublisher&MockObject $activity;
	private ConfigService&MockObject $config;
	private AttachmentService&MockObject $attachments;
	private IUserManager&MockObject $userManager;
	private LoggerInterface&MockObject $logger;
	private IDBConnection&MockObject $db;
	private ILockingProvider&MockObject $lockingProvider;
	private IEventDispatcher&MockObject $eventDispatcher;
	private RequestService $service;
	/** @var array<int,LeaveRequest> rows somebody else changed after the service loaded them, by id */
	private array $changedSince = [];

	/** @var list<string> accounts disabled in a test */
	private array $disabledUids = [];
	private WorkingDayCounter&MockObject $workingDayCounter;

	protected function setUp(): void {
		parent::setUp();
		$this->db = $this->createMock(IDBConnection::class);
		$this->lockingProvider = $this->createMock(ILockingProvider::class);
		$this->requestMapper = $this->createMock(LeaveRequestMapper::class);
		// The locked re-read inside the transaction sees the same row as the first
		// read, unless a test puts a newer one in $changedSince.
		$this->requestMapper->method('findForUpdate')->willReturnCallback(
			fn (int $id): LeaveRequest => $this->changedSince[$id] ?? $this->requestMapper->find($id),
		);
		$this->commentMapper = $this->createMock(RequestCommentMapper::class);
		$this->eventMapper = $this->createMock(RequestEventMapper::class);
		$this->leaveTypeMapper = $this->createMock(LeaveTypeMapper::class);
		$this->managerResolver = $this->createMock(ManagerResolver::class);
		$this->permission = $this->createMock(PermissionService::class);
		$this->coverage = $this->createMock(CoverageService::class);
		$this->balances = $this->createMock(BalanceService::class);
		$this->balances->method('getBalance')->willReturn(['balances' => []]);
		$this->notice = $this->createMock(NoticeService::class);
		$this->notifications = $this->createMock(NotificationService::class);
		$this->activity = $this->createMock(ActivityPublisher::class);
		$this->config = $this->createMock(ConfigService::class);
		$this->attachments = $this->createMock(AttachmentService::class);
		$this->attachments->method('listForRequest')->willReturn([]);
		// Everyone is an employee unless a test says otherwise, so the existing
		// cases keep testing what they were written to test.
		$this->employees = $this->createMock(EmployeeDirectory::class);
		$this->employees->method('isEmployee')->willReturnCallback(
			fn (string $uid): bool => !in_array($uid, $this->guestUids, true),
		);
		$this->employees->method('isActive')->willReturnCallback(
			fn (string $uid): bool => !in_array($uid, [...$this->guestUids, ...$this->disabledUids], true),
		);
		$this->employees->method('canonicalUid')->willReturnArgument(0);
		$this->userManager = $this->createMock(IUserManager::class);
		// Names come from the accounts a test hands out
		$this->userManager->method('getDisplayName')->willReturnCallback(fn (string $uid): ?string => $this->userManager->get($uid)?->getDisplayName());
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->workingDayCounter = $this->createMock(WorkingDayCounter::class);
		$this->rebuildService();
	}

	/**
	 * Rebuild the service against the current mocks.
	 *
	 * Called from setUp(), and again by any test that needs to reprogram a
	 * collaborator with expects() — those cannot be layered onto a mock the
	 * constructor has already been handed.
	 */
	private function rebuildService(): void {
		$this->replacementMapper = $this->createMock(ReplacementMapper::class);
		$this->replacementMapper->method('findForRequests')->willReturnCallback(
			fn (array $ids): array => array_intersect_key($this->covering, array_flip($ids)),
		);
		$this->replacementMapper->method('replaceForRequest')->willReturnCallback(function (int $id, array $replacements): void {
			$this->savedCovering[$id] = array_map(static fn (Replacement $r): array => [$r->getReplacementUid(), $r->getFirstDay(), $r->getLastDay()], $replacements);
		});
		$this->service = new RequestService(
			$this->requestMapper,
			$this->commentMapper,
			$this->eventMapper,
			$this->leaveTypeMapper,
			$this->managerResolver,
			$this->permission,
			$this->clockAtRealTime(),
			$this->coverage,
			$this->balances,
			$this->notice,
			$this->notifications,
			$this->activity,
			$this->employees,
			$this->attachments,
			$this->userManager,
			$this->l10nMock(),
			$this->logger,
			$this->db,
			$this->lockingProvider,
			new AbsenceProvider($this->requestMapper, $this->leaveTypeMapper, $this->createMock(PersonalDefaultsService::class), $this->createMock(HolidayService::class), $this->createMock(EmployeeService::class), $this->config, $this->createMock(EmployeeDirectory::class), new LeaveVisibility($this->leaveTypeMapper, $this->config, $this->createMock(IUserConfig::class)), $this->eventDispatcher, $this->createMock(ClockService::class)),
			$this->eventDispatcher,
			new ReplacementService($this->replacementMapper, $this->employees, $this->userManager, $this->l10nMock()),
			$this->config,
			$this->workingDayCounter,
			new ManagerAvailability($this->requestMapper, $this->config),
		);
	}

	private function type(int $id, bool $employeeRequestable): LeaveType {
		$type = new LeaveType();
		$type->setId($id);
		$type->setKey('t' . $id);
		$type->setLabel('Type ' . $id);
		$type->setEnabled(true);
		$type->setEmployeeRequestable($employeeRequestable);
		return $type;
	}

	private function pendingOwnRequest(): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId(5);
		$request->setEmployeeUid('emp');
		$request->setTypeId(1);
		$request->setStartDate('2026-02-10');
		$request->setEndDate('2026-02-12');
		$request->setWorkingDays(3.0);
		$request->setStatus(LeaveRequest::STATUS_PENDING);
		$request->setUpdatedAt(new \DateTime(self::SEEN));
		return $request;
	}

	public function testHrCannotRecordLeaveForAGuest(): void {
		// Guests are external accounts with no entitlement, so there is no leave to
		// record for them — not even by HR, who may record for anyone else (§2.2).
		$this->guestUids = ['ext'];
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($this->type(1, true));
		$this->permission->method('isHr')->with('hr')->willReturn(true);

		$this->requestMapper->expects(self::never())->method('insert');

		$this->expectException(ValidationException::class);
		$this->service->create('hr', [
			'typeId' => 1,
			'startDate' => '2026-03-02',
			'endDate' => '2026-03-03',
			'workingDays' => 2.0,
			'employeeUid' => 'ext',
		]);
	}

	public function testAGuestCannotBeNominatedAsReplacement(): void {
		// Cover during an absence is a colleague's duty; a guest cannot take it on.
		// The guest is a perfectly real account — "does this uid exist" would wave it
		// through, so only the employee check can reject it.
		$this->guestUids = ['ext'];
		$this->userManager->method('userExists')->willReturn(true);
		$type = $this->type(1, true);
		$type->setRequiresReplacement(true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);

		$this->requestMapper->expects(self::never())->method('insert');

		// Dated forward off the test clock: leave entirely in the past is rejected
		// before the replacement is ever resolved, which would pass this test for
		// the wrong reason (and start doing so silently as the year rolls over).
		$start = date('Y-m-d', strtotime('+30 days'));
		$this->expectException(ValidationException::class);
		$this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
			'replacementUid' => 'ext',
		]);
	}

	public function testDetailCarriesTheEmployeeBalanceForTheYearTheLeaveStartsIn(): void {
		// Seeing that somebody took three days says nothing about whether they have
		// any left; the detail view is where that question gets answered now.
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canViewBalanceOf')->with('hr', 'emp')->willReturn(true);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);

		// The request starts in 2026, so 2026's allowance is the relevant one.
		$this->balances = $this->createMock(BalanceService::class);
		$this->balances->expects(self::once())->method('getBalance')->with('emp', 2026)
			->willReturn(['balances' => [
				['typeId' => 9, 'entitlement' => 10.0, 'used' => 1.0, 'pending' => 0.0, 'remaining' => 9.0, 'available' => 9.0],
				['typeId' => 1, 'entitlement' => 28.0, 'used' => 6.0, 'pending' => 3.0, 'remaining' => 22.0, 'available' => 19.0],
			]]);
		$this->rebuildService();

		$detail = $this->service->getDetail('hr', 5);

		self::assertSame(2026, $detail['balance']['year']);
		self::assertSame(22.0, $detail['balance']['remaining']);
		self::assertSame(19.0, $detail['balance']['available']);
		self::assertNull($detail['balance']['following']);
	}

	public function testDetailOfLeaveOverNewYearAlsoCarriesTheFollowingYearsBalance(): void {
		$request = $this->pendingOwnRequest();
		$request->setStartDate('2026-12-21');
		$request->setEndDate('2027-01-08');
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canViewBalanceOf')->with('hr', 'emp')->willReturn(true);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);

		$this->balances = $this->createMock(BalanceService::class);
		$this->balances->method('getBalance')->willReturnMap([
			['emp', 2026, false, ['employeeUid' => 'emp', 'balances' => [['typeId' => 1, 'entitlement' => 28.0, 'used' => 24.0, 'pending' => 0.0, 'remaining' => 4.0, 'available' => 4.0]]]],
			['emp', 2027, false, ['employeeUid' => 'emp', 'balances' => [['typeId' => 1, 'entitlement' => 30.0, 'used' => 0.0, 'pending' => 2.0, 'remaining' => 30.0, 'available' => 28.0]]]],
		]);
		$this->rebuildService();

		$balance = $this->service->getDetail('hr', 5)['balance'];

		self::assertSame(2026, $balance['year']);
		self::assertSame(4.0, $balance['available']);
		self::assertSame(['year' => 2027, 'used' => 0.0, 'pending' => 2.0, 'available' => 28.0], $balance['following']);
	}

	public function testDetailSaysWhatTheDatesAddUpToSoAReviewerSeesAnOffCount(): void {
		// 3 days typed for dates that hold 4 working days
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canViewBalanceOf')->willReturn(true);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);
		$this->workingDayCounter->method('count')->with('emp', '2026-02-10', '2026-02-12')->willReturn(4);

		self::assertSame(4, $this->service->getDetail('hr', 5)['countedDays']);
	}

	public function testDetailLeavesOutTheCountForAHalfDaySavedBeforeFullDays(): void {
		$request = $this->pendingOwnRequest();
		$request->setWorkingDays(2.5);
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canViewBalanceOf')->willReturn(true);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);
		$this->workingDayCounter->expects(self::never())->method('count');

		self::assertNull($this->service->getDetail('hr', 5)['countedDays']);
	}

	public function testDetailWithholdsTheBalanceFromSomeoneWhoMayNotSeeIt(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		// A colleague may read the request without being entitled to the allowance.
		$this->permission->method('canViewBalanceOf')->willReturn(false);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);

		$this->balances->expects(self::never())->method('getBalance');

		$detail = $this->service->getDetail('peer', 5);
		self::assertNull($detail['balance']);
		self::assertNull($detail['countedDays']);
	}

	/** @return array<string, array{bool, bool, ?bool}> */
	public static function noteViewers(): array {
		return [
			'the manager, told it was provided' => [true, false, true],
			'the manager, told it was not' => [true, false, false],
			'who sees the file itself' => [true, true, null],
			'on leave that is not sick leave' => [false, false, null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('noteViewers')]
	public function testDetailSaysWhetherTheDoctorsNoteWasProvidedToWhoCannotOpenIt(bool $sick, bool $seesFiles, ?bool $expected): void {
		$request = $this->pendingOwnRequest();
		$type = $this->type(1, false);
		$type->setKey($sick ? LeaveType::SICK_KEY : 'annual');
		$this->leaveTypeMapper->method('find')->willReturn($type);
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);
		$this->attachments->method('canSee')->willReturn($seesFiles);
		$this->attachments->method('isProvided')->with(5)->willReturn($expected ?? true);

		self::assertSame($expected, $this->service->getDetail('boss', 5)['noteProvided']);
	}

	/** Sick leave of `emp` that HR changes; in force today unless it ended these days ago */
	private function ownSickLeave(int $endedDaysAgo = 0): LeaveRequest {
		$request = $this->pendingOwnRequest();
		$request->setStartDate(date('Y-m-d', strtotime('-' . ($endedDaysAgo + 2) . ' days')));
		$request->setEndDate(date('Y-m-d', strtotime('-' . $endedDaysAgo . ' days')));
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setTypeId(3);
		$sick = $this->type(3, false);
		$sick->setKey(LeaveType::SICK_KEY);
		$this->leaveTypeMapper->method('find')->willReturn($sick);
		$this->decidable($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->permission->method('sickLeaveWatchers')->with(self::anything(), 'hr')->willReturn(['boss']);
		return $request;
	}

	public function testTheManagerHearsTheSickLeaveWasCancelled(): void {
		$this->ownSickLeave();
		$this->notifications->expects(self::once())->method('notifySickChanged')
			->with(self::anything(), NotificationService::SUBJECT_SICK_CANCELLED, ['boss']);

		$this->service->cancel('hr', 5);
	}

	public function testTheManagerHearsHrMovedTheSickLeave(): void {
		$this->ownSickLeave();
		$this->notifications->expects(self::once())->method('notifySickChanged')
			->with(self::anything(), NotificationService::SUBJECT_SICK_DATES_CHANGED, ['boss']);

		$this->service->update('hr', 5, ['endDate' => date('Y-m-d', strtotime('+1 day'))]);
	}

	public function testNobodyHearsHrCorrectedPastSickLeave(): void {
		$this->ownSickLeave(endedDaysAgo: 30);
		$this->notifications->expects(self::never())->method('notifySickChanged');

		$this->service->update('hr', 5, ['endDate' => date('Y-m-d', strtotime('-29 days'))]);
	}

	public function testNobodyHearsHrCancelledPastSickLeave(): void {
		$this->ownSickLeave(endedDaysAgo: 30);
		$this->notifications->expects(self::never())->method('notifySickChanged');

		$this->service->cancel('hr', 5);
	}

	public function testNobodyHearsOfAnHrEditThatLeavesTheSickDaysAlone(): void {
		$this->ownSickLeave();
		$this->notifications->expects(self::never())->method('notifySickChanged');

		$this->service->update('hr', 5, ['reason' => 'itest']);
	}

	public function testDetailHasNoShortNoticeNorCoverageForSomeoneWhoMayNotDecide(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(false);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);

		$detail = $this->service->getDetail('emp', 5);

		self::assertNull($detail['shortNotice']);
		self::assertArrayNotHasKey('coverage', $detail);
	}

	public function testDetailHasNoBalanceForLeaveThatCountsAgainstNothing(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canViewBalanceOf')->willReturn(true);
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$this->eventMapper->method('findForRequest')->willReturn([]);

		// Unpaid and special leave have no ceiling, so "how many are left" has no answer.
		$this->balances = $this->createMock(BalanceService::class);
		$this->balances->method('getBalance')->willReturn(['balances' => [
			['typeId' => 1, 'entitlement' => null, 'used' => 2.0, 'pending' => 0.0, 'remaining' => null, 'available' => null],
		]]);
		$this->rebuildService();

		self::assertNull($this->service->getDetail('hr', 5)['balance']);
	}

	public function testDetailNamesTheDeciderTheCommentAuthorsAndThePeopleInTheHistory(): void {
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setDecidedBy('lead');
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$comments = [];
		foreach (['lead', 'emp', 'lead'] as $authorUid) {
			$comment = new RequestComment();
			$comment->setAuthorUid($authorUid);
			$comments[] = $comment;
		}
		$this->commentMapper->method('findForRequest')->willReturn($comments);
		$events = [];
		foreach (['emp', 'gone', 'lead'] as $actorUid) {
			$event = new RequestEvent();
			$event->setActorUid($actorUid);
			$events[] = $event;
		}
		$this->eventMapper->method('findForRequest')->willReturn($events);
		$lookups = [];
		$this->userManager->method('get')->willReturnCallback(
			function (string $uid) use (&$lookups): ?IUser {
				$lookups[] = $uid;
				if ($uid === 'gone') {
					return null;
				}
				$user = $this->createMock(IUser::class);
				$user->method('getDisplayName')->willReturn(['lead' => 'Robin Vale', 'emp' => 'Sam Okoro'][$uid]);
				return $user;
			},
		);

		$detail = $this->service->getDetail('emp', 5);

		self::assertSame('Robin Vale', $detail['decidedByName']);
		self::assertSame(['Robin Vale', 'Sam Okoro', 'Robin Vale'], array_column($detail['comments'], 'authorName'));
		self::assertSame(['lead', 'emp', 'lead'], array_column($detail['comments'], 'authorUid'));
		// An account that no longer exists is named as such, not by its uid.
		self::assertSame(['Sam Okoro', 'Deleted account', 'Robin Vale'], array_column($detail['history'], 'actorName'));
		// The six comments and events cost one lookup per person.
		$forThreads = array_slice($lookups, 2);
		self::assertEqualsCanonicalizing(['lead', 'emp', 'gone'], $forThreads);
	}

	public function testHistoryWithoutAnActorNamesADeletedAccountUnlessItWasImportedAndNeverTheJobsAccount(): void {
		$this->requestMapper->method('find')->with(5)->willReturn($this->pendingOwnRequest());
		$this->permission->method('canView')->willReturn(true);
		$events = [];
		foreach ([[null, 'request_approved'], [null, RequestEvent::TYPE_IMPORTED], [RequestEvent::ACTOR_SYSTEM, 'request_escalated']] as [$actorUid, $type]) {
			$event = new RequestEvent();
			$event->setActorUid($actorUid);
			$event->setEventType($type);
			$events[] = $event;
		}
		$this->eventMapper->method('findForRequest')->willReturn($events);
		// Somebody has the uid the escalation job writes
		$this->userManager->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn('Account ' . $uid);
			return $user;
		});

		$detail = $this->service->getDetail('emp', 5);

		self::assertSame(['Deleted account', null, null], array_column($detail['history'], 'actorName'));
	}

	public function testApplyingForOwnLeaveStillDemandsAReplacement(): void {
		// §5.1 unchanged for self-service: the employee knows who can cover and is
		// asked to arrange it before going.
		$type = $this->type(1, true);
		$type->setRequiresReplacement(true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);

		$this->requestMapper->expects(self::never())->method('insert');

		$start = date('Y-m-d', strtotime('+30 days'));
		$this->expectException(ValidationException::class);
		$this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
		]);
	}

	public function testHrRecordingForSomeoneElseNeedsNoReplacement(): void {
		// HR is stating a fact about somebody else's absence, often after it happened,
		// and cannot nominate cover on their behalf — so the type's requirement does
		// not apply to them.
		$type = $this->type(1, true);
		$type->setRequiresReplacement(true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$created = $this->service->create('hr', [
			'typeId' => 1,
			'employeeUid' => 'emp',
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
		]);

		self::assertSame('emp', $created->getEmployeeUid());
	}

	public function testAReplacementIsValidatedEvenWhenTheTypeDoesNotDemandOne(): void {
		// Only the *demand* is conditional. Skipping the checks when the type happened
		// not to require a replacement let a guest be recorded as covering.
		$this->guestUids = ['ext'];
		$this->userManager->method('userExists')->willReturn(true);
		$type = $this->type(1, true);
		$type->setRequiresReplacement(false);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);

		$this->requestMapper->expects(self::never())->method('insert');

		$start = date('Y-m-d', strtotime('+30 days'));
		$this->expectException(ValidationException::class);
		$this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
			'replacementUid' => 'ext',
		]);
	}

	public function testEmployeeCannotReclassifyIntoHrOnlyType(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		// Target type 9 is HR-recorded (not self-requestable).
		$this->leaveTypeMapper->method('find')->with(9)->willReturn($this->type(9, false));

		// The reclassification must be rejected and nothing persisted.
		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ForbiddenException::class);
		$this->service->update('emp', 5, ['typeId' => 9]);
	}

	public function testApprovingWithdrawalNotifiesReplacement(): void {
		// Approved leave with a nominated replacement, now awaiting withdrawal approval.
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_WITHDRAWAL_PENDING);
		$request->setManagerUid('mgr');
		$this->covering[5] = [Replacement::covering('rep', '2026-02-10', '2026-02-12')];
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);

		// The replacement was told they cover (§5.1) — withdrawing must tell them to stop.
		$this->notifications->expects(self::once())->method('notifyReplacementCancelled');

		$result = $this->service->approve('mgr', 5, null, self::SEEN);
		self::assertSame(LeaveRequest::STATUS_CANCELLED, $result->getStatus());
	}

	public function testRejectingWithdrawalSendsWithdrawalRejectedNotification(): void {
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_WITHDRAWAL_PENDING);
		$request->setManagerUid('mgr');
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);

		// A declined withdrawal is not an approval — no "your leave was approved 🎉".
		$this->notifications->expects(self::once())->method('notifyWithdrawalRejected');
		$this->notifications->expects(self::never())->method('notifyDecision');

		$result = $this->service->reject('mgr', 5, 'We need you that week', self::SEEN);
		self::assertSame(LeaveRequest::STATUS_APPROVED, $result->getStatus());
	}

	public function testSecondSupersedingEditIsRejected(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->requestMapper->method('find')->with(5)->willReturn($original);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->willReturn(false);

		// One edit is already in flight for this approved request.
		$pendingEdit = new LeaveRequest();
		$pendingEdit->setId(6);
		$pendingEdit->setSupersedesId(5);
		$pendingEdit->setStatus(LeaveRequest::STATUS_PENDING);
		$this->requestMapper->method('findBySupersedesId')->with(5)->willReturn([$pendingEdit]);

		// A second one must not be created: both could be approved and overlap.
		$this->requestMapper->expects(self::never())->method('insert');

		$this->expectException(ConflictException::class);
		$this->service->update('emp', 5, ['startDate' => '2026-03-02', 'endDate' => '2026-03-04']);
	}

	public function testWithdrawalIsRefusedWhileAnEditIsPending(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->requestMapper->method('find')->with(5)->willReturn($original);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->willReturn(false);

		// An edit of this approved leave is already awaiting a decision.
		$pendingEdit = new LeaveRequest();
		$pendingEdit->setId(6);
		$pendingEdit->setSupersedesId(5);
		$pendingEdit->setStatus(LeaveRequest::STATUS_PENDING);
		$this->requestMapper->method('findBySupersedesId')->with(5)->willReturn([$pendingEdit]);

		// Moving the original to WITHDRAWAL_PENDING here used to be allowed. Approving
		// the edit would then find the original no longer APPROVED, decline to retire
		// it, and leave the same leave counted twice — as used by the edit and as
		// pending by the original.
		$this->requestMapper->expects(self::never())->method('update');
		$this->notifications->expects(self::never())->method('notifyWithdrawal');

		$this->expectException(ConflictException::class);
		$this->service->cancel('emp', 5);
	}

	public function testHrCancellingApprovedLeaveCancelsTheEditWaitingOnIt(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->decidable($original);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');

		$pendingEdit = new LeaveRequest();
		$pendingEdit->setId(6);
		$pendingEdit->setEmployeeUid('emp');
		$pendingEdit->setSupersedesId(5);
		$pendingEdit->setStatus(LeaveRequest::STATUS_PENDING);
		$rejectedEdit = new LeaveRequest();
		$rejectedEdit->setId(7);
		$rejectedEdit->setEmployeeUid('emp');
		$rejectedEdit->setSupersedesId(5);
		$rejectedEdit->setStatus(LeaveRequest::STATUS_REJECTED);
		$this->requestMapper->method('findBySupersedesId')->with(5)->willReturn([$rejectedEdit, $pendingEdit]);
		$updated = [];
		$this->requestMapper->method('update')->willReturnCallback(function (LeaveRequest $request) use (&$updated): LeaveRequest {
			$updated[] = $request->getId();
			return $request;
		});
		$recorded = [];
		$this->eventMapper->method('insert')->willReturnCallback(function (RequestEvent $event) use (&$recorded): RequestEvent {
			$recorded[] = [$event->getRequestId(), $event->getEventType(), $event->getDetail()];
			return $event;
		});
		// The manager's "needs a decision" on the edit goes, with the one on the leave
		$dismissed = [];
		$this->notifications->method('dismiss')->willReturnCallback(function (LeaveRequest $request) use (&$dismissed): void {
			$dismissed[] = $request->getId();
		});

		$this->service->cancel('hr', 5);

		// Approving the edit later would have brought the cancelled leave back
		self::assertSame(LeaveRequest::STATUS_CANCELLED, $pendingEdit->getStatus());
		self::assertSame('hr', $pendingEdit->getDecidedBy());
		self::assertSame(LeaveRequest::STATUS_REJECTED, $rejectedEdit->getStatus());
		self::assertSame([5, 6], $updated);
		self::assertSame([5, 6], $dismissed);
		self::assertContains([6, 'request_cancelled', 'Cancelled along with the leave it changes'], $recorded);
	}

	public function testApprovingAnEditRetiresAnOriginalAwaitingWithdrawal(): void {
		// The pair the guard above now prevents can still exist in rows written before
		// it, so approving the edit has to close the original rather than walk past it.
		$edit = $this->pendingOwnRequest();
		$edit->setId(6);
		$edit->setSupersedesId(5);
		$edit->setManagerUid('mgr');

		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_WITHDRAWAL_PENDING);

		$this->requestMapper->method('find')->willReturnMap([[6, $edit], [5, $original]]);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);

		$result = $this->service->approve('mgr', 6, null, self::SEEN);

		self::assertSame(LeaveRequest::STATUS_APPROVED, $result->getStatus());
		self::assertSame(LeaveRequest::STATUS_CANCELLED, $original->getStatus(),
			'the superseded original must not stay in force alongside the approved edit');
	}

	// ------------------------------------------------ atomicity and locking ----

	public function testApprovingAnEditRetiresTheOriginalInOneTransaction(): void {
		// The whole point: approving the edit and cancelling the request it
		// supersedes must commit together, or the employee ends up holding two
		// overlapping approved requests and is charged for both.
		$original = $this->pendingOwnRequest();
		$original->setId(5);
		$original->setStatus(LeaveRequest::STATUS_APPROVED);

		$edit = $this->pendingOwnRequest();
		$edit->setId(6);
		$edit->setSupersedesId(5);
		$edit->setStatus(LeaveRequest::STATUS_PENDING);

		$this->requestMapper->method('find')->willReturnMap([[6, $edit], [5, $original]]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->requestMapper->method('update')->willReturnArgument(0);

		$this->db->expects(self::once())->method('beginTransaction');
		$this->db->expects(self::once())->method('commit');
		$this->db->expects(self::never())->method('rollBack');

		$this->service->approve('boss', 6, null, self::SEEN);

		$this->assertSame(LeaveRequest::STATUS_APPROVED, $edit->getStatus());
		$this->assertSame(LeaveRequest::STATUS_CANCELLED, $original->getStatus());
	}

	/** @return array<string, array{int, list<array{string, string, bool}>}> */
	public static function openTransactions(): array {
		return [
			'its own transaction' => [0, [['request_approved', 'approved', false]]],
			// The caller's commit is still to come, so nothing is announced yet
			'inside the caller\'s transaction' => [1, []],
		];
	}

	/**
	 * A listener that reads the request back must see the committed state.
	 *
	 * @param list<array{string, string, bool}> $expected
	 */
	#[DataProvider('openTransactions')]
	public function testOtherAppsHearAboutADecisionOnlyOnceItIsCommitted(int $depth, array $expected): void {
		$request = $this->pendingOwnRequest();
		$request->setId(6);
		$request->setStatus(LeaveRequest::STATUS_PENDING);
		$this->requestMapper->method('find')->with(6)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->requestMapper->method('update')->willReturnArgument(0);

		$this->db->method('beginTransaction')->willReturnCallback(function () use (&$depth): void {
			$depth++;
		});
		$this->db->method('commit')->willReturnCallback(function () use (&$depth): void {
			$depth--;
		});
		$this->db->method('inTransaction')->willReturnCallback(function () use (&$depth): bool {
			return $depth > 0;
		});

		// Recorded, not asserted, in the listener: a failing listener is caught
		$dispatched = [];
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event) use (&$dispatched, &$depth): void {
			if ($event instanceof LeaveRequestChangedEvent) {
				$dispatched[] = [$event->getAction(), $event->getAbsence()->status, $depth > 0];
			}
		});
		$this->rebuildService();

		$this->service->approve('boss', 6, null, self::SEEN);

		self::assertSame($expected, $dispatched);
	}

	public function testTheChangeEventNamesNoTypeColleaguesSeeAsAbsent(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->leaveTypeMapper->method('findAll')->willReturn([$this->type(1, true)]);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$absences = [];
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event) use (&$absences): void {
			if ($event instanceof LeaveRequestChangedEvent) {
				$absences[] = $event->getAbsence();
			}
		});
		$this->rebuildService();

		$this->service->approve('boss', 5, null, self::SEEN);

		self::assertSame([[Absence::STATUS_APPROVED, null, null]], array_map(
			static fn (Absence $absence): array => [$absence->status, $absence->typeKey, $absence->typeLabel],
			$absences,
		));
	}

	public function testARolledBackChangeIsNeverAnnounced(): void {
		$request = $this->pendingOwnRequest();
		$request->setId(6);
		$request->setStatus(LeaveRequest::STATUS_PENDING);
		$this->requestMapper->method('find')->with(6)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->requestMapper->method('update')->willThrowException(new \RuntimeException('nope'));
		$this->eventDispatcher->expects(self::never())->method('dispatchTyped');
		$this->rebuildService();

		$this->expectException(\RuntimeException::class);
		$this->service->approve('boss', 6, null, self::SEEN);
	}

	public function testReplacingTheReplacementReleasesThePreviousOne(): void {
		// retireSuperseded() cancels the original with a direct write, so it never
		// passes through transitionToCancelled() where the replacement is normally
		// released. Without this the colleague who agreed to cover the old dates is
		// left believing they still do, while somebody else is told they cover.
		$original = $this->pendingOwnRequest();
		$original->setId(5);
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->covering[5] = [Replacement::covering('ada', '2026-02-10', '2026-02-12')];

		$edit = $this->pendingOwnRequest();
		$edit->setId(6);
		$edit->setSupersedesId(5);
		$edit->setStatus(LeaveRequest::STATUS_PENDING);
		$this->covering[6] = [Replacement::covering('grace', '2026-02-10', '2026-02-12')];

		$this->requestMapper->method('find')->willReturnMap([[6, $edit], [5, $original]]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->requestMapper->method('update')->willReturnArgument(0);

		$released = null;
		$this->notifications->method('notifyReplacementCancelled')
			->willReturnCallback(function (LeaveRequest $r, array $replacements) use (&$released): void {
				$released = array_map(static fn (Replacement $replacement): string => $replacement->getReplacementUid(), $replacements);
			});

		$this->service->approve('boss', 6, null, self::SEEN);

		$this->assertSame(['ada'], $released);
	}

	public function testKeepingTheSameReplacementDoesNotNotifyThem(): void {
		// They still cover. "No longer covering" immediately followed by "you are
		// covering" is noise, not information.
		$original = $this->pendingOwnRequest();
		$original->setId(5);
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->covering[5] = [Replacement::covering('ada', '2026-02-10', '2026-02-12')];

		$edit = $this->pendingOwnRequest();
		$edit->setId(6);
		$edit->setSupersedesId(5);
		$edit->setStatus(LeaveRequest::STATUS_PENDING);
		$this->covering[6] = [Replacement::covering('ada', '2026-02-10', '2026-02-12')];

		$this->requestMapper->method('find')->willReturnMap([[6, $edit], [5, $original]]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->requestMapper->method('update')->willReturnArgument(0);

		$this->notifications->expects(self::never())->method('notifyReplacementCancelled');

		$this->service->approve('boss', 6, null, self::SEEN);
	}

	public function testAFailedWriteRollsTheTransactionBack(): void {
		$edit = $this->pendingOwnRequest();
		$edit->setId(6);
		$edit->setStatus(LeaveRequest::STATUS_PENDING);
		$this->requestMapper->method('find')->with(6)->willReturn($edit);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->requestMapper->method('update')->willThrowException(new \RuntimeException('database is on fire'));

		$this->db->expects(self::once())->method('beginTransaction');
		$this->db->expects(self::once())->method('rollBack');
		$this->db->expects(self::never())->method('commit');
		// A rolled-back approval must not tell anybody their leave was approved.
		$this->notifications->expects(self::never())->method('notifyDecision');

		$this->expectException(\RuntimeException::class);
		$this->service->approve('boss', 6, null, self::SEEN);
	}

	public function testDecidingReleasesTheEmployeeLockEvenWhenTheWriteFails(): void {
		// A leaked lock would block every later change to this employee's leave.
		$edit = $this->pendingOwnRequest();
		$edit->setId(6);
		$edit->setStatus(LeaveRequest::STATUS_PENDING);
		$this->requestMapper->method('find')->with(6)->willReturn($edit);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->requestMapper->method('update')->willThrowException(new \RuntimeException('nope'));

		$this->lockingProvider->expects(self::once())->method('acquireLock');
		$this->lockingProvider->expects(self::once())->method('releaseLock');

		$this->expectException(\RuntimeException::class);
		$this->service->approve('boss', 6, null, self::SEEN);
	}

	public function testACompetingWriteOnTheSameEmployeeIsRejectedAsAConflict(): void {
		$edit = $this->pendingOwnRequest();
		$edit->setId(6);
		$edit->setStatus(LeaveRequest::STATUS_PENDING);
		$this->requestMapper->method('find')->with(6)->willReturn($edit);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->lockingProvider->method('acquireLock')
			->willThrowException(new LockedException('absence/employee/emp'));

		// Rather than proceeding on a stale read of the employee's other requests.
		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ConflictException::class);
		$this->service->approve('boss', 6, null, self::SEEN);
	}

	public function testAddCommentRejectsOverlongBody(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->commentMapper->expects(self::never())->method('insert');

		$this->expectException(ValidationException::class);
		$this->service->addComment('emp', 5, str_repeat('a', 4001));
	}

	public function testAddCommentNotifiesTheEmployeeAndTheManager(): void {
		// A comment is otherwise only visible to whoever thinks to open the Comments
		// tab, so a manager's question could sit unread until the request expired.
		$request = $this->pendingOwnRequest();
		// The manager today, not the one the request was made under
		$request->setManagerUid('former-boss');
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn('boss');
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->commentMapper->method('insert')->willReturnArgument(0);
		// Not escalated, so HR is not dragged into a conversation they are not part of.
		$this->permission->expects(self::never())->method('getHrUids');

		$this->notifications->expects(self::once())->method('notifyComment')
			->with($request, self::callback(static fn (RequestComment $c): bool => $c->getAuthorUid() === 'boss' && $c->getBody() === 'Can you move this a day later?'), ['emp', 'boss']);

		$this->service->addComment('boss', 5, 'Can you move this a day later?');
	}

	public function testAddCommentOnAnEscalatedRequestAlsoReachesHr(): void {
		// Once HR has been pulled in they are a party to the discussion — a question
		// they asked has to come back to them, not just to the line manager.
		$request = $this->pendingOwnRequest();
		$request->setManagerUid('boss');
		$request->setEscalated(true);
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn('boss');
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('getHrUids')->willReturn(['hr1', 'hr2']);
		$this->commentMapper->method('insert')->willReturnArgument(0);

		$this->notifications->expects(self::once())->method('notifyComment')
			->with($request, self::callback(static fn (RequestComment $c): bool => $c->getAuthorUid() === 'emp' && $c->getBody() === 'Any news on this?'), ['emp', 'boss', 'hr1', 'hr2']);

		$this->service->addComment('emp', 5, 'Any news on this?');
	}

	public function testOnceSomebodyInHrTookAnEscalatedRequestUpOnlyTheyHearOfComments(): void {
		$request = $this->pendingOwnRequest();
		$request->setManagerUid('boss');
		$request->setEscalated(true);
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn('boss');
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('getHrUids')->willReturn(['hr1', 'hr2', 'hr3']);
		$this->commentMapper->method('insert')->willReturnArgument(0);
		$asked = new RequestComment();
		$asked->setAuthorUid('hr2');
		$this->commentMapper->method('findForRequest')->willReturn([$asked]);

		$this->notifications->expects(self::once())->method('notifyComment')
			->with($request, self::anything(), ['emp', 'boss', 'hr2']);

		$this->service->addComment('emp', 5, 'Here is the certificate.');
	}

	public function testDecliningAWithdrawalPassesTheReasonToTheEmployee(): void {
		// The reason is recorded as a comment, not in decision_comment, so unless it
		// travels with the notification the employee is told "declined" and nothing more.
		$request = $this->pendingOwnRequest();
		$request->setManagerUid('boss');
		$request->setStatus(LeaveRequest::STATUS_WITHDRAWAL_PENDING);
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);

		$this->notifications->expects(self::once())->method('notifyWithdrawalRejected')
			->with($request, 'We have nobody to cover that week.', 'boss');

		$this->service->reject('boss', 5, 'We have nobody to cover that week.', self::SEEN);
	}

	public function testWorkingDaysMayNotExceedTheCalendarSpan(): void {
		// §7: the count is entered by hand, so 40 typed for 4 must be a clean 422
		// instead of a wrecked balance. Three calendar days hold at most three
		// working days.
		$type = $this->type(1, true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->requestMapper->expects(self::never())->method('insert');

		$start = date('Y-m-d', strtotime('+30 days'));
		$end = date('Y-m-d', strtotime('+32 days'));
		$this->expectException(ValidationException::class);
		$this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $end,
			'workingDays' => 4.0,
		]);
	}

	public function testHalfAWorkingDayIsRefused(): void {
		// §3.3: leave is taken in full days only.
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($this->type(1, true));
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->requestMapper->expects(self::never())->method('insert');

		$start = date('Y-m-d', strtotime('+30 days'));
		$end = date('Y-m-d', strtotime('+32 days'));
		$this->expectException(ValidationException::class);
		$this->expectExceptionMessage('whole number');
		$this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $end,
			'workingDays' => 1.5,
		]);
	}

	public function testEditingLeaveKeepsAHalfDayStoredBefore(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$original->setWorkingDays(2.5);
		$this->decidable($original);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$end = date('Y-m-d', strtotime('+32 days'));
		$edit = $this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $end, 'workingDays' => 2.5]);

		self::assertSame(2.5, $edit->getWorkingDays());
	}

	public function testEditingLeaveToAnotherHalfDayIsRefused(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$original->setWorkingDays(2.5);
		$this->decidable($original);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->expects(self::never())->method('insert');

		$start = date('Y-m-d', strtotime('+30 days'));
		$end = date('Y-m-d', strtotime('+32 days'));
		$this->expectException(ValidationException::class);
		$this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $end, 'workingDays' => 1.5]);
	}

	public function testHrCorrectingLeaveKeepsAHalfDayStoredBefore(): void {
		$request = $this->pendingOwnRequest();
		$request->setWorkingDays(2.5);
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('hr')->willReturn(true);

		$edit = $this->service->update('hr', 5, ['reason' => 'Corrected', 'workingDays' => 2.5]);

		self::assertSame(2.5, $edit->getWorkingDays());
	}

	public function testAFullSpanOfWorkingDaysIsAccepted(): void {
		// The boundary is inclusive: every calendar day a working day is legitimate.
		$type = $this->type(1, true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$end = date('Y-m-d', strtotime('+32 days'));
		$created = $this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $end,
			'workingDays' => 3.0,
		]);

		self::assertSame(3.0, $created->getWorkingDays());
	}

	public function testEscalationYieldsToAConcurrentDecision(): void {
		// The job picked this request from a list read moments earlier; by the time
		// it acts, the manager has decided it. The conditional flip refuses, and no
		// notification announces an escalation that never happened.
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('markEscalated')->willReturn(false);
		$this->requestMapper->expects(self::never())->method('update');
		$this->notifications->expects(self::never())->method('notifyEscalation');

		$this->service->escalate($request);

		self::assertSame(LeaveRequest::STATUS_PENDING, $request->getStatus());
	}

	public function testTheRequestOfSomebodyWhoLeftIsNotEscalated(): void {
		$this->disabledUids = ['emp'];
		$this->requestMapper->expects(self::never())->method('markEscalated');
		$this->notifications->expects(self::never())->method('notifyEscalation');

		$this->service->escalate($this->pendingOwnRequest());
	}

	public function testNobodyRecordsLeaveForSomebodyWhoLeft(): void {
		$this->disabledUids = ['emp'];
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->permission->method('isHr')->willReturn(true);
		$this->requestMapper->expects(self::never())->method('insert');
		$this->expectException(ValidationException::class);

		$start = date('Y-m-d', strtotime('+30 days'));
		$this->service->create('hr', ['typeId' => 1, 'employeeUid' => 'emp', 'startDate' => $start, 'endDate' => $start, 'workingDays' => 1]);
	}

	public function testEscalationFlipsAndNotifiesWhenStillPending(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('markEscalated')->with(5)->willReturn(true);
		$this->permission->method('getHrUids')->willReturn(['hr1']);
		$this->notifications->expects(self::once())->method('notifyEscalation')
			->with($request, ['hr1']);

		$this->service->escalate($request);

		self::assertSame(LeaveRequest::STATUS_ESCALATED, $request->getStatus());
		self::assertTrue($request->getEscalated());
	}

	public function testAListCanBeNarrowedToSeveralStatuses(): void {
		$this->managerResolver->method('getDirectReports')->willReturn(['emp']);
		$this->requestMapper->expects(self::once())->method('findFiltered')
			->with(['status' => ['PENDING', 'WITHDRAWAL_PENDING'], 'employeeUids' => ['emp']], 200, 0)
			->willReturn([]);

		$this->service->list('mgr', ['scope' => 'reports', 'status' => 'PENDING, WITHDRAWAL_PENDING'], 200, 0);
	}

	public function testAListRefusesAStatusItDoesNotKnow(): void {
		$this->requestMapper->expects(self::never())->method('findFiltered');

		$this->expectException(ValidationException::class);
		$this->service->list('mgr', ['scope' => 'reports', 'status' => 'PENDING,DONE'], 200, 0);
	}

	public function testAConfidentialAbsenceIsWithheldFromItsOwnEmployee(): void {
		// §5.7: the employee sees that the absence exists — dates and status —
		// but not the category, the reason or anything HR wrote about it.
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setTypeId(9);
		$request->setReason('Maternity leave until March');
		$this->requestMapper->method('find')->willReturn($request);
		$this->requestMapper->method('findFiltered')->willReturn([$request]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([9]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->permission->method('isHrOnlyRequest')->willReturn(true);

		$detail = $this->service->getDetail('emp', 5);
		self::assertNull($detail['typeId']);
		self::assertNull($detail['reason']);
		self::assertSame([], $detail['history']);
		self::assertSame([], $detail['comments']);
		self::assertFalse($detail['canModify']);

		$rows = $this->service->listSerialized('emp', ['scope' => 'mine'], null, null);
		self::assertNull($rows[0]['typeId']);
		self::assertNull($rows[0]['reason']);
		self::assertSame($request->getStartDate(), $rows[0]['startDate']);
	}

	public function testWhoRecordedAConfidentialAbsenceIsWithheldFromNonHr(): void {
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setTypeId(9);
		$request->setDecidedBy('hr1');
		$this->requestMapper->method('find')->willReturn($request);
		$this->requestMapper->method('findFiltered')->willReturn([$request]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([9]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr2');
		$this->permission->method('isHrOnlyRequest')->willReturn(true);
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn('Robin Vale');
		$this->userManager->method('get')->willReturn($user);

		foreach ([
			$this->service->getDetail('emp', 5),
			$this->service->listSerialized('emp', ['scope' => 'mine'], null, null)[0],
			$this->service->serializeForActor('emp', $request),
		] as $data) {
			self::assertNull($data['decidedBy']);
			self::assertArrayNotHasKey('decidedByName', $data);
		}
		self::assertSame('Robin Vale', $this->service->serializeForActor('hr2', $request)['decidedByName']);
	}

	private function queued(int $id, string $employeeUid, string $status, string $start, string $createdAt, string $updatedAt): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId($id);
		$request->setEmployeeUid($employeeUid);
		$request->setTypeId(1);
		$request->setStartDate($start);
		$request->setEndDate($start);
		$request->setWorkingDays(3.0);
		$request->setStatus($status);
		$request->setCreatedAt(new \DateTime($createdAt, new \DateTimeZone('UTC')));
		$request->setUpdatedAt(new \DateTime($updatedAt, new \DateTimeZone('UTC')));
		return $request;
	}

	public function testTheDecisionQueueSaysHowLongEachRequestWaitsWhatIsLeftAndWhoElseIsOff(): void {
		$pending = $this->queued(5, 'alice', LeaveRequest::STATUS_PENDING, '2026-12-21', '2026-11-15 10:00', '2026-11-15 10:00');
		$withdrawal = $this->queued(6, 'bob', LeaveRequest::STATUS_WITHDRAWAL_PENDING, '2027-01-11', '2026-10-01 09:00', '2026-11-16 08:30');
		$decided = $this->queued(7, 'charlie', LeaveRequest::STATUS_APPROVED, '2026-12-01', '2026-10-01 09:00', '2026-10-02 09:00');
		$notMine = $this->queued(8, 'dave', LeaveRequest::STATUS_PENDING, '2026-12-01', '2026-11-01 09:00', '2026-11-01 09:00');
		$this->requestMapper->method('findFiltered')->willReturn([$pending, $withdrawal, $decided, $notMine]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([]);
		$this->permission->method('canDecide')->willReturnCallback(
			static fn (string $actor, LeaveRequest $r): bool => $r->getEmployeeUid() !== 'dave',
		);
		$this->permission->method('canViewBalanceOf')->willReturn(true);
		$this->balances->method('getBalancesForEmployees')->willReturnCallback(static fn (array $uids, int $year): array => match ($year) {
			2026 => ['alice' => [
				['typeId' => 2, 'entitlement' => 5.0, 'available' => 1.0],
				['typeId' => 1, 'entitlement' => 28.0, 'available' => 16.0],
			]],
			2027 => ['bob' => [['typeId' => 1, 'entitlement' => 28.0, 'available' => 20.0]]],
			default => [],
		});
		$this->coverage->method('othersOffFor')->willReturnCallback(static fn (array $requests): array => array_fill_keys(
			array_map(static fn (LeaveRequest $r): int => $r->getId(), $requests),
			['Bob Keller'],
		));

		$rows = $this->service->listSerialized('boss', ['scope' => 'reports', 'decision' => true], null, null);

		self::assertSame([
			'waitingSince' => '2026-11-15T10:00:00+00:00',
			'availableAfter' => 16.0,
			'othersOff' => ['Bob Keller'],
		], $rows[0]['decision']);
		// Approving a withdrawal gives the days back, and it waits since it was asked for
		self::assertSame('2026-11-16T08:30:00+00:00', $rows[1]['decision']['waitingSince']);
		self::assertSame(23.0, $rows[1]['decision']['availableAfter']);
		self::assertArrayNotHasKey('decision', $rows[2], 'Nothing left to decide');
		self::assertArrayNotHasKey('decision', $rows[3], 'Not for this actor to decide');
	}

	public function testTheDecisionQueueLeavesOutABalanceTheActorMayNotRead(): void {
		$pending = $this->queued(5, 'alice', LeaveRequest::STATUS_ESCALATED, '2026-12-21', '2026-11-15 10:00', '2026-11-15 10:00');
		$this->requestMapper->method('findFiltered')->willReturn([$pending]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([]);
		$this->permission->method('canDecide')->willReturn(true);
		$this->permission->method('canViewBalanceOf')->willReturn(false);
		$this->balances->expects(self::never())->method('getBalancesForEmployees');
		$this->coverage->method('othersOffFor')->willReturn([]);

		$rows = $this->service->listSerialized('boss', ['scope' => 'reports', 'decision' => true], null, null);

		self::assertNull($rows[0]['decision']['availableAfter']);
		self::assertSame([], $rows[0]['decision']['othersOff']);
	}

	public function testAPlainListCarriesNoDecisionInfo(): void {
		$this->requestMapper->method('findFiltered')->willReturn([$this->pendingOwnRequest()]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([]);
		$this->permission->method('canDecide')->willReturn(true);
		$this->coverage->expects(self::never())->method('othersOffFor');

		$rows = $this->service->listSerialized('boss', ['scope' => 'reports'], null, null);

		self::assertArrayNotHasKey('decision', $rows[0]);
	}

	public function testAConfidentialAbsenceIsFullyVisibleToHr(): void {
		$request = $this->pendingOwnRequest();
		$request->setTypeId(9);
		$request->setReason('Maternity leave until March');
		$this->requestMapper->method('findFiltered')->willReturn([$request]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([9]);
		$this->permission->method('isHr')->with('hr')->willReturn(true);

		$rows = $this->service->listSerialized('hr', ['scope' => 'hr'], null, null);
		self::assertSame(9, $rows[0]['typeId']);
		self::assertSame('Maternity leave until March', $rows[0]['reason']);
	}

	public function testOnlyHrCanSetTheDisabilityFlag(): void {
		// §5.8: a crafted self-service payload must not set it — and must not
		// fail the request either; the flag is simply ignored.
		$type = $this->type(1, true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$created = $this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
			'replacementUid' => 'aisha',
			'disability' => true,
		]);

		self::assertFalse($created->getDisability());
	}

	public function testHrSetsTheDisabilityFlagWhenRecording(): void {
		$type = $this->type(1, true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$created = $this->service->create('hr', [
			'typeId' => 1,
			'employeeUid' => 'emp',
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
			'disability' => true,
		]);

		self::assertTrue($created->getDisability());
	}

	public function testTheDisabilityFlagIsWithheldFromNonHrViewers(): void {
		$request = $this->pendingOwnRequest();
		$request->setDisability(true);
		$this->requestMapper->method('findFiltered')->willReturn([$request]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([]);
		$this->permission->method('isHr')->willReturnCallback(
			static fn (string $uid): bool => $uid === 'hr',
		);

		$own = $this->service->listSerialized('emp', ['scope' => 'mine'], null, null);
		self::assertNull($own[0]['disability']);

		$hr = $this->service->listSerialized('hr', ['scope' => 'hr'], null, null);
		self::assertTrue($hr[0]['disability']);
	}

	public function testSerializeForActorWithholdsTheDisabilityFlagFromNonHr(): void {
		// The write endpoints (approve/reject/update/cancel) return their result
		// through serializeForActor, so a mutation response must not leak what a
		// read would withhold — the disability flag (§5.8) among it.
		$request = $this->pendingOwnRequest();
		$request->setDisability(true);
		$this->permission->method('isHr')->willReturn(false);
		$this->permission->method('isHrOnlyRequest')->willReturn(false);

		$data = $this->service->serializeForActor('boss', $request);

		self::assertNull($data['disability']);
		self::assertSame(1, $data['typeId']); // an ordinary type is still shown
	}

	public function testSerializeForActorWithholdsAConfidentialCategoryFromNonHr(): void {
		$request = $this->pendingOwnRequest();
		$request->setTypeId(9);
		$request->setReason('Maternity leave until March');
		$request->setDisability(true);
		$this->permission->method('isHr')->willReturn(false);
		$this->permission->method('isHrOnlyRequest')->willReturn(true);

		$data = $this->service->serializeForActor('boss', $request);

		self::assertNull($data['typeId']);
		self::assertNull($data['reason']);
		self::assertNull($data['disability']);
	}

	public function testSerializeForActorGivesHrTheFullRecord(): void {
		$request = $this->pendingOwnRequest();
		$request->setTypeId(9);
		$request->setReason('Maternity leave until March');
		$request->setDisability(true);
		$this->permission->method('isHr')->willReturn(true);

		$data = $this->service->serializeForActor('hr', $request);

		self::assertSame(9, $data['typeId']);
		self::assertSame('Maternity leave until March', $data['reason']);
		self::assertTrue($data['disability']);
	}

	public function testAddCommentOnAConfidentialRequestReachesHrOnly(): void {
		// The comment thread on a confidential absence is HR-only (§5.7): getDetail
		// hides it from the employee and manager, so its body must not be pushed to
		// them by notification/email either. Only HR is notified.
		$request = $this->pendingOwnRequest();
		$request->setManagerUid('boss');
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('isHr')->willReturn(true);
		$this->permission->method('isHrOnlyRequest')->willReturn(true);
		$this->permission->method('getHrUids')->willReturn(['hr1', 'hr2']);
		$this->commentMapper->method('insert')->willReturnArgument(0);

		$this->notifications->expects(self::once())->method('notifyComment')
			->with($request, self::callback(static fn (RequestComment $c): bool => $c->getAuthorUid() === 'hr1' && $c->getBody() === 'Keep on file.'), ['hr1', 'hr2']);

		$this->service->addComment('hr1', 5, 'Keep on file.');
	}

	public function testAnEditAnnouncesTheDatesItReplaced(): void {
		// A rota listening to the event must be able to free the old days.
		$request = $this->pendingOwnRequest();
		$oldStart = $request->getStartDate();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$events = [];
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event) use (&$events): void {
			if (!$event instanceof LeaveRequestChangedEvent) {
				return;
			}
			$events[] = $event;
		});
		$this->rebuildService();

		$this->service->update('hr', 5, ['startDate' => '2026-03-10', 'endDate' => '2026-03-12', 'workingDays' => 3.0]);

		self::assertCount(1, $events);
		self::assertSame('request_hr_edited', $events[0]->getAction());
		self::assertSame('2026-03-10', $events[0]->getAbsence()->startDate);
		self::assertSame(substr($oldStart, 0, 10), $events[0]->getPreviousAbsence()?->startDate);
	}

	public function testCommentsAreNotAnnounced(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->commentMapper->method('insert')->willReturnArgument(0);
		$events = [];
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event) use (&$events): void {
			$events[] = $event::class;
		});
		$this->rebuildService();

		$this->service->addComment($request->getEmployeeUid(), 5, 'See you next week');

		self::assertNotContains(LeaveRequestChangedEvent::class, $events);
		self::assertContains(CriticalActionPerformedEvent::class, $events);
	}

	public function testAnActionGoesToTheAuditLogWithItsActorAndRequest(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->commentMapper->method('insert')->willReturnArgument(0);
		$audited = [];
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event) use (&$audited): void {
			if ($event instanceof CriticalActionPerformedEvent) {
				$audited[] = vsprintf($event->getLogMessage(), $event->getParameters());
			}
		});
		$this->rebuildService();

		$this->service->addComment('emp', 5, 'See you next week');

		self::assertSame(['Absence request 5: comment_added by emp'], $audited);
	}

	public function testTheServerLogCarriesIdsAndTheActionOnly(): void {
		$request = $this->pendingOwnRequest();
		$request->setReason('Knee surgery');
		$request->setDisability(true);
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->commentMapper->method('insert')->willReturnArgument(0);
		$logged = [];
		$this->logger->method('info')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged[] = [$message, $context];
		});
		$this->rebuildService();

		$this->service->addComment('emp', 5, 'See you next week');

		self::assertSame([['Absence action: comment_added', [
			'app' => 'absence',
			'action' => 'comment_added',
			'actor' => 'emp',
			'requestId' => 5,
			'employee' => 'emp',
		]]], $logged);
	}

	public function testHrSettingTheDisabilityFlagIsRecordedInTheHistory(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$recorded = [];
		$this->eventMapper->method('insert')->willReturnCallback(function (RequestEvent $event) use (&$recorded): RequestEvent {
			$recorded[$event->getEventType()] = [$event->getActorUid(), $event->getDetail()];
			return $event;
		});

		$this->service->update('hr', 5, ['disability' => true]);

		self::assertSame(['hr', 'Set'], $recorded['disability_changed'] ?? null);
	}

	public function testAnHrEditThatLeavesTheDisabilityFlagAloneRecordsNoFlagEntry(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$types = [];
		$this->eventMapper->method('insert')->willReturnCallback(function (RequestEvent $event) use (&$types): RequestEvent {
			$types[] = $event->getEventType();
			return $event;
		});

		$this->service->update('hr', 5, ['reason' => 'itest', 'disability' => false]);

		self::assertNotContains('disability_changed', $types);
	}

	public function testAnHrEditOfTheDisabilityFlagAloneLeavesNothingTheEmployeeOrManagerReads(): void {
		// The whole form comes back unchanged with the flag set, as the dialog sends it
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$types = [];
		$this->eventMapper->method('insert')->willReturnCallback(function (RequestEvent $event) use (&$types): RequestEvent {
			$types[] = $event->getEventType();
			return $event;
		});
		$this->activity->expects(self::never())->method('publish');

		$this->service->update('hr', 5, [
			'startDate' => '2026-02-10',
			'endDate' => '2026-02-12',
			'workingDays' => 3,
			'reason' => '',
			'replacementUid' => '',
			'disability' => true,
		]);

		self::assertSame(['disability_changed'], $types);
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:int}>
	 */
	public static function confidentialHrEdits(): array {
		return [
			'reason' => [['reason' => 'Itest new reason'], 0],
			'dates' => [['startDate' => '2026-02-11', 'endDate' => '2026-02-12', 'workingDays' => 2], 1],
		];
	}

	/**
	 * The employee of a confidential request (§5.7) sees its dates, not its reason.
	 *
	 * @param array<string,mixed> $changes
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('confidentialHrEdits')]
	public function testAnHrEditOfAConfidentialRequestIsAnnouncedOnlyWhenTheEmployeeSeesIt(array $changes, int $announced): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->leaveTypeMapper->method('hrOnlyTypeIds')->willReturn([1]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('hr')->willReturn(true);
		$recorded = [];
		$this->eventMapper->method('insert')->willReturnCallback(function (RequestEvent $event) use (&$recorded): RequestEvent {
			$recorded[$event->getEventType()] = $event->getConfidential();
			return $event;
		});
		$this->activity->expects(self::exactly($announced))->method('publish');

		$this->service->update('hr', 5, $changes);

		// HR's own record of the edit stays
		self::assertSame(['request_hr_edited' => true], $recorded);
	}

	public function testTheDisabilityFlagHistoryIsShownToHrOnly(): void {
		$request = $this->pendingOwnRequest();
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$created = new RequestEvent();
		$created->setEventType('request_created');
		$flag = new RequestEvent();
		$flag->setEventType('disability_changed');
		$this->eventMapper->method('findForRequest')->willReturn([$created, $flag]);

		$forEmployee = array_column($this->service->getDetail('emp', 5)['history'], 'eventType');
		$forHr = array_column($this->service->getDetail('hr', 5)['history'], 'eventType');

		self::assertSame(['request_created'], $forEmployee);
		self::assertSame(['request_created', 'disability_changed'], $forHr);
	}

	public function testARequestThatFailsToSaveLogsATraceWithoutWhatWasWritten(): void {
		$this->keepTraceArguments();
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($this->type(1, true));
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->managerResolver->method('getManagerUid')->willReturn('boss');
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnCallback(static function (): never {
			throw new \RuntimeException('Itest database gone');
		});
		$logged = null;
		$this->logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged = $context['exception'] ?? null;
		});
		$controller = new RequestController('absence', $this->createMock(IRequest::class), 'emp', $this->service, $this->l10nMock(), $this->logger);
		$start = date('Y-m-d', strtotime('+30 days'));

		$controller->create(1, $start, $start, 1.0, 'Itest private reason');

		self::assertInstanceOf(\RuntimeException::class, $logged);
		$arguments = $this->traceArguments($logged);
		self::assertContains('emp', $arguments);
		self::assertSame([], array_filter($arguments, static fn ($value): bool => is_string($value) && str_contains($value, 'Itest private')));
	}

	private function managerOnLeaveUntil(string $end): void {
		$leave = new LeaveRequest();
		$leave->setStartDate(date('Y-m-d', strtotime('-1 day')));
		$leave->setEndDate($end);
		$this->requestMapper->method('findApprovedCovering')->willReturnCallback(static fn (string $uid, string $day): ?LeaveRequest => $day <= $end ? $leave : null);
	}

	public function testARequestForLaterWaitsForTheManagerOnLeave(): void {
		// Back long before the leave starts: the manager decides it, not HR
		$type = $this->type(1, true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->managerResolver->method('getManagerUid')->willReturn('boss');
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->managerOnLeaveUntil(date('Y-m-d', strtotime('+3 days')));
		// What the old rule asked: away today
		$this->requestMapper->method('hasApprovedAbsenceCovering')->willReturn(true);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->notifications->expects(self::never())->method('notifyEscalation');

		$start = date('Y-m-d', strtotime('+60 days'));
		$created = $this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
			'replacementUid' => 'aisha',
		]);

		self::assertSame(LeaveRequest::STATUS_PENDING, $created->getStatus());
	}

	public function testARequestRoutesToHrWhileTheManagerIsAway(): void {
		// §5.4a: the decider is on approved leave today — waiting out the whole
		// escalation window would only delay the answer HR gives anyway.
		$type = $this->type(1, true);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($type);
		$this->permission->method('isHr')->with('emp')->willReturn(false);
		$this->permission->method('getHrUids')->willReturn(['hr1']);
		$this->managerResolver->method('getManagerUid')->willReturn('boss');
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$start = date('Y-m-d', strtotime('+30 days'));
		$this->managerOnLeaveUntil(date('Y-m-d', strtotime('+40 days')));
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->notifications->expects(self::once())->method('notifyEscalation');

		$created = $this->service->create('emp', [
			'typeId' => 1,
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
			'replacementUid' => 'aisha',
		]);

		self::assertSame(LeaveRequest::STATUS_ESCALATED, $created->getStatus());
		self::assertTrue($created->getEscalated());
	}

	/** @return iterable<string, array{string, bool}> */
	public static function editRoutingCases(): iterable {
		yield 'to HR while the manager is away past its start' => ['+40 days', true];
		yield 'to the manager who is back before it starts' => ['+3 days', false];
	}

	#[DataProvider('editRoutingCases')]
	public function testAnEditOfApprovedLeaveGoesWhereANewRequestWould(string $managerAwayUntil, bool $toHr): void {
		// The edit asks for approval like a new request does, so it goes where
		// a new request would go (§5.4a)
		$start = date('Y-m-d', strtotime('+30 days'));
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$original->setStartDate($start);
		$original->setEndDate($start);
		$original->setWorkingDays(1.0);
		$this->requestMapper->method('find')->with(5)->willReturn($original);
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->managerOnLeaveUntil(date('Y-m-d', strtotime($managerAwayUntil)));
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->leaveTypeMapper->method('find')->with(1)->willReturn($this->type(1, true));
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->willReturn(false);
		$this->permission->method('getHrUids')->willReturn(['hr1']);
		$this->managerResolver->method('getManagerUid')->willReturn('boss');
		$audit = [];
		$this->eventMapper->method('insert')->willReturnCallback(function (RequestEvent $event) use (&$audit): RequestEvent {
			$audit[] = $event;
			return $event;
		});

		$this->notifications->expects($toHr ? self::once() : self::never())->method('notifyEscalation')->with(self::anything(), ['hr1']);
		$this->notifications->expects($toHr ? self::never() : self::once())->method('notifyNewRequest');

		$edit = $this->service->update('emp', 5, ['reason' => 'Half a day more', 'replacementUid' => 'aisha']);

		self::assertSame(5, $edit->getSupersedesId());
		self::assertSame($toHr ? LeaveRequest::STATUS_ESCALATED : LeaveRequest::STATUS_PENDING, $edit->getStatus());
		self::assertSame($toHr, $edit->getEscalated());
		self::assertSame($toHr, str_ends_with((string)$audit[0]->getDetail(), 'Manager is away, routed to HR'));
	}

	// ------------------------------------- deciding on the row as it is now ----

	/** The same request as $request, in the status somebody else just gave it. */
	private function changedTo(LeaveRequest $request, string $status): LeaveRequest {
		$changed = clone $request;
		$changed->setStatus($status);
		return $this->changedSince[(int)$request->getId()] = $changed;
	}

	private function decidable(LeaveRequest $request): void {
		$this->requestMapper->method('find')->with($request->getId())->willReturn($request);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
	}

	public function testApprovingARequestCancelledInTheMeantimeIsAConflict(): void {
		// The employee withdrew the request while the manager had it open.
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->changedTo($request, LeaveRequest::STATUS_CANCELLED);

		$this->requestMapper->expects(self::never())->method('update');
		$this->notifications->expects(self::never())->method('notifyDecision');

		$this->expectException(ConflictException::class);
		$this->service->approve('mgr', 5, null, self::SEEN);
	}

	public function testRejectingARequestApprovedInTheMeantimeIsAConflict(): void {
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->changedTo($request, LeaveRequest::STATUS_APPROVED);

		$this->requestMapper->expects(self::never())->method('update');
		$this->notifications->expects(self::never())->method('dismiss');
		$this->notifications->expects(self::never())->method('notifyDecision');

		$this->expectException(ConflictException::class);
		$this->service->reject('mgr', 5, 'Too thin that week', self::SEEN);
	}

	public function testCancellingARequestApprovedInTheMeantimeIsAConflict(): void {
		// Approved leave is withdrawn through its own step, not cancelled outright.
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(false);
		$this->changedTo($request, LeaveRequest::STATUS_APPROVED);

		$this->requestMapper->expects(self::never())->method('update');
		$this->notifications->expects(self::never())->method('dismiss');

		$this->expectException(ConflictException::class);
		$this->service->cancel('emp', 5);
	}

	/**
	 * @return iterable<string, array{?string, bool, bool, list<string>}>
	 */
	public static function withdrawalDeciderCases(): iterable {
		yield 'the manager, who can decide and is here' => ['mgr', true, false, ['mgr']];
		yield 'HR without a manager' => [null, true, false, ['hr1', 'hr2']];
		yield 'HR when the manager cannot decide it' => ['mgr', false, false, ['hr1', 'hr2']];
		yield 'HR while the manager is away' => ['mgr', true, true, ['hr1', 'hr2']];
	}

	/** @param list<string> $expected */
	#[DataProvider('withdrawalDeciderCases')]
	public function testAWithdrawalGoesToTheManagerFirst(?string $manager, bool $canDecide, bool $away, array $expected): void {
		$request = $this->pendingOwnRequest();
		$this->managerResolver->method('getManagerUid')->willReturn($manager);
		$this->permission->method('canDecide')->willReturn($canDecide);
		$this->permission->method('getHrUids')->willReturn(['hr1', 'emp', 'hr2']);
		$this->requestMapper->method('hasApprovedAbsenceCovering')->willReturn($away);

		self::assertSame($expected, $this->service->withdrawalDeciders($request));
	}

	public function testAskingToWithdrawLeaveCancelledInTheMeantimeIsAConflict(): void {
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(false);
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->changedTo($request, LeaveRequest::STATUS_CANCELLED);

		$this->requestMapper->expects(self::never())->method('update');
		$this->notifications->expects(self::never())->method('notifyWithdrawal');

		$this->expectException(ConflictException::class);
		$this->service->cancel('emp', 5);
	}

	public function testDecidingAWithdrawalAlreadyDecidedIsAConflict(): void {
		// HR declined the withdrawal; the manager's "approve withdrawal" comes second.
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_WITHDRAWAL_PENDING);
		$this->decidable($request);
		$this->changedTo($request, LeaveRequest::STATUS_APPROVED);

		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ConflictException::class);
		$this->service->approve('mgr', 5, null, self::SEEN);
	}

	public function testEditingARequestDecidedInTheMeantimeIsAConflict(): void {
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->changedTo($request, LeaveRequest::STATUS_APPROVED);

		$this->requestMapper->expects(self::never())->method('update');
		$this->notifications->expects(self::never())->method('notifyNewRequest');

		$start = date('Y-m-d', strtotime('+30 days'));
		$this->expectException(ConflictException::class);
		$this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0]);
	}

	public function testEditingApprovedLeaveCancelledInTheMeantimeIsAConflict(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->decidable($original);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->changedTo($original, LeaveRequest::STATUS_CANCELLED);

		$this->requestMapper->expects(self::never())->method('insert');

		$start = date('Y-m-d', strtotime('+30 days'));
		$this->expectException(ConflictException::class);
		$this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0]);
	}

	public function testHrCancelsWhateverTheRequestHasBecome(): void {
		// HR may cancel any open request, so a decision landing first does not stop it.
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(true);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->changedTo($request, LeaveRequest::STATUS_APPROVED);
		$this->covering[5] = [Replacement::covering('rep', '2026-02-10', '2026-02-12')];

		// Decided on the row as it is: the leave was approved by then, so its replacement is released.
		$this->notifications->expects(self::once())->method('notifyReplacementCancelled');

		self::assertSame(LeaveRequest::STATUS_CANCELLED, $this->service->cancel('hr', 5)->getStatus());
	}

	public function testACancellationIsShownToTheCurrentManagerNotTheOneAskedAtTheTime(): void {
		$request = $this->pendingOwnRequest();
		$request->setManagerUid('former-boss');
		$this->decidable($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn('boss');

		$this->activity->expects(self::once())->method('publish')
			->with(ActivityPublisher::SUBJECT_CANCELLED, self::anything(), ['emp', 'boss'], self::anything());

		$this->service->cancel('emp', 5);
	}

	public function testAnHrEditOfARequestCancelledInTheMeantimeIsAConflict(): void {
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(true);
		$this->changedTo($request, LeaveRequest::STATUS_CANCELLED);

		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ConflictException::class);
		$this->service->update('hr', 5, ['startDate' => '2026-03-10', 'endDate' => '2026-03-12']);
	}

	public function testAnHrEditLandsOnTheRequestAsItIsNow(): void {
		// Approved while HR had it open
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(true);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$approved = $this->changedTo($request, LeaveRequest::STATUS_APPROVED);

		$edited = $this->service->update('hr', 5, ['startDate' => '2026-03-10', 'endDate' => '2026-03-12']);

		self::assertSame($approved, $edited);
		self::assertSame('2026-03-10', $approved->getStartDate());
	}

	/** @return array<string,array{0:string}> */
	public static function lockedTransitions(): array {
		return ['approve' => ['approve'], 'reject' => ['reject'], 'cancel' => ['cancel']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('lockedTransitions')]
	public function testEveryTransitionHoldsTheEmployeeLock(string $transition): void {
		$request = $this->pendingOwnRequest();
		$request->setEmployeeUid(str_repeat('u', 64));
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(false);
		$this->requestMapper->method('update')->willReturnArgument(0);

		// The lock table's key column holds 64 characters, and so can a uid.
		$this->lockingProvider->expects(self::once())->method('acquireLock')
			->with(self::callback(static fn (string $key): bool => strlen($key) <= 64));
		$this->lockingProvider->expects(self::once())->method('releaseLock');

		match ($transition) {
			'approve' => $this->service->approve('mgr', 5, null, self::SEEN),
			'reject' => $this->service->reject('mgr', 5, 'Too thin that week', self::SEEN),
			'cancel' => $this->service->cancel(str_repeat('u', 64), 5),
		};
	}

	public function testTwoEmployeesNeverShareALock(): void {
		$keys = [];
		$this->lockingProvider->method('acquireLock')->willReturnCallback(function (string $key) use (&$keys): void {
			$keys[] = $key;
		});
		foreach (['emp', 'emp2'] as $id => $uid) {
			$request = $this->pendingOwnRequest();
			$request->setId($id + 1);
			$request->setEmployeeUid($uid);
			$this->changedSince[$id + 1] = $request;
		}
		$this->requestMapper->method('find')->willReturnCallback(fn (int $id): LeaveRequest => $this->changedSince[$id]);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canDecide')->willReturn(true);

		$this->service->reject('mgr', 1, 'No', self::SEEN);
		$this->service->reject('mgr', 2, 'No', self::SEEN);

		self::assertCount(2, array_unique($keys));
	}

	// ------------------------------------------- the version a decision saw ----

	public function testApprovingARequestEditedSinceItWasShownIsAConflict(): void {
		// The manager looks at one week; the employee makes it three; the click
		// must not approve three.
		$request = $this->pendingOwnRequest();
		$request->setUpdatedAt(new \DateTime('2026-02-01T10:05:00+00:00'));
		$this->decidable($request);

		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ConflictException::class);
		$this->service->approve('mgr', 5, null, '2026-02-01T09:00:00+00:00');
	}

	public function testRejectingARequestEditedSinceItWasShownIsAConflict(): void {
		$request = $this->pendingOwnRequest();
		$request->setUpdatedAt(new \DateTime('2026-02-01T10:05:00+00:00'));
		$this->decidable($request);

		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ConflictException::class);
		$this->service->reject('mgr', 5, 'Too thin that week', '2026-02-01T09:00:00+00:00');
	}

	public function testApprovingTheVersionThatWasShownGoesThrough(): void {
		$request = $this->pendingOwnRequest();
		$request->setUpdatedAt(new \DateTime('2026-02-01T10:05:00+00:00'));
		$this->decidable($request);
		$this->requestMapper->method('update')->willReturnArgument(0);

		// The same instant, serialised by a server in another timezone.
		$result = $this->service->approve('mgr', 5, null, '2026-02-01T11:05:00+01:00');

		self::assertSame(LeaveRequest::STATUS_APPROVED, $result->getStatus());
	}

	public function testAnUnreadableUpdatedAtIsRefusedRatherThanIgnored(): void {
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ValidationException::class);
		$this->service->approve('mgr', 5, null, 'yesterday');
	}

	public function testAnEditReplacesTheDecisionNotificationOfTheOldVersion(): void {
		$request = $this->pendingOwnRequest();
		$request->setManagerUid('mgr');
		$this->managerResolver->method('getManagerUid')->willReturn('mgr');
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$order = [];
		$this->notifications->method('dismiss')->willReturnCallback(function () use (&$order): void {
			$order[] = 'dismiss';
		});
		$this->notifications->method('notifyNewRequest')->willReturnCallback(function () use (&$order): void {
			$order[] = 'notify';
		});

		$start = date('Y-m-d', strtotime('+30 days'));
		$this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0]);

		self::assertSame(['dismiss', 'notify'], $order);
	}

	// -------------------------------------------------------------- guards ----

	/** @return array<string, array{string, array<string, mixed>, bool, class-string<\Throwable>, string}> */
	public static function refusedRequests(): array {
		return [
			'leave for somebody else, not from HR' => ['emp', ['employeeUid' => 'other'], true, ForbiddenException::class, 'Only HR can record leave for another employee.'],
			'a type HR records' => ['emp', [], false, ForbiddenException::class, 'This leave type is recorded by HR, not self-requested.'],
			'leave entirely in the past' => ['emp', ['startDate' => '2020-01-06', 'endDate' => '2020-01-06'], true, ValidationException::class, 'You cannot request leave entirely in the past.'],
			'an overlong reason' => ['emp', ['reason' => str_repeat('x', 2001)], true, ValidationException::class, 'The reason is too long.'],
			'no working days' => ['emp', ['workingDays' => 0], true, ValidationException::class, 'The number of working days must be greater than zero.'],
			'more working days than a request holds' => ['hr', ['employeeUid' => 'emp', 'startDate' => '2090-01-02', 'endDate' => '2091-02-05', 'workingDays' => 367], true, ValidationException::class, 'That is too many working days for a single request.'],
			'a year past the last supported' => ['hr', ['employeeUid' => 'emp', 'startDate' => '2101-01-03', 'endDate' => '2101-01-03'], true, ValidationException::class, 'Invalid date: 2101-01-03'],
			'a year before the first supported' => ['hr', ['employeeUid' => 'emp', 'startDate' => '1999-12-31', 'endDate' => '1999-12-31'], true, ValidationException::class, 'Invalid date: 1999-12-31'],
		];
	}

	/**
	 * @param array<string, mixed> $data
	 * @param class-string<\Throwable> $refusal
	 */
	#[DataProvider('refusedRequests')]
	public function testARequestIsRefusedBeforeAnythingIsWritten(string $actor, array $data, bool $requestable, string $refusal, string $message): void {
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, $requestable));
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->expects(self::never())->method('insert');

		$this->expectException($refusal);
		$this->expectExceptionMessage($message);
		$start = date('Y-m-d', strtotime('+30 days'));
		$this->service->create($actor, $data + ['typeId' => 1, 'startDate' => $start, 'endDate' => $start, 'workingDays' => 1]);
	}

	public function testLeaveOverlappingLeaveInForceIsRefused(): void {
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->permission->method('isHr')->willReturn(false);
		$this->requestMapper->method('findOverlapping')->willReturn([$this->pendingOwnRequest()]);
		$this->requestMapper->expects(self::never())->method('insert');

		$this->expectException(ConflictException::class);
		$this->expectExceptionMessage('You already have a leave request overlapping these dates.');
		$start = date('Y-m-d', strtotime('+30 days'));
		$this->service->create('emp', ['typeId' => 1, 'startDate' => $start, 'endDate' => $start, 'workingDays' => 1]);
	}

	/** @return array<string, array{\Closure(RequestService): mixed, string}> */
	public static function refusedDecisions(): array {
		return [
			'a rejection without a comment' => [static fn (RequestService $s) => $s->reject('mgr', 5, '  ', self::SEEN), 'A comment is required when declining.'],
			'an overlong rejection comment' => [static fn (RequestService $s) => $s->reject('mgr', 5, str_repeat('x', 4001), self::SEEN), 'Comment is too long.'],
			'an overlong approval comment' => [static fn (RequestService $s) => $s->approve('mgr', 5, str_repeat('x', 4001), self::SEEN), 'Comment is too long.'],
			'an approval without the version' => [static fn (RequestService $s) => $s->approve('mgr', 5, null, null), 'updatedAt is missing: reload the request and decide again.'],
			'a rejection without the version' => [static fn (RequestService $s) => $s->reject('mgr', 5, 'No', null), 'updatedAt is missing: reload the request and decide again.'],
		];
	}

	/** @param \Closure(RequestService): mixed $decide */
	#[DataProvider('refusedDecisions')]
	public function testADecisionIsRefusedBeforeAnythingIsWritten(\Closure $decide, string $message): void {
		$this->decidable($this->pendingOwnRequest());
		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ValidationException::class);
		$this->expectExceptionMessage($message);
		$decide($this->service);
	}

	/** @return array<string, array{string, string, bool, string}> */
	public static function cancellations(): array {
		return [
			'the employee asks to withdraw approved leave' => ['emp', 'emp', true, LeaveRequest::STATUS_WITHDRAWAL_PENDING],
			'HR asks to withdraw their own approved leave' => ['hr', 'hr', true, LeaveRequest::STATUS_WITHDRAWAL_PENDING],
			'HR cancels somebody else\'s approved leave' => ['hr', 'emp', true, LeaveRequest::STATUS_CANCELLED],
			'HR cancels their own recorded absence' => ['hr', 'hr', false, LeaveRequest::STATUS_CANCELLED],
		];
	}

	#[DataProvider('cancellations')]
	public function testCancellingApprovedLeaveAsksForAWithdrawalUnlessHrOverrides(string $actor, string $employee, bool $requestable, string $status): void {
		$request = $this->pendingOwnRequest();
		$request->setEmployeeUid($employee);
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->decidable($request);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, $requestable));
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->requestMapper->method('update')->willReturnArgument(0);

		self::assertSame($status, $this->service->cancel($actor, 5)->getStatus());
	}

	public function testHrCannotEditAClosedRequest(): void {
		$request = $this->pendingOwnRequest();
		$request->setStatus(LeaveRequest::STATUS_CANCELLED);
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(true);
		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ConflictException::class);
		$this->expectExceptionMessage('This request can no longer be edited.');
		$this->service->update('hr', 5, ['reason' => 'Changed afterwards']);
	}

	// ------------------------------------------------------ dates and span ----

	/** @return array<string,array{0:string,1:string}> */
	public static function implausibleDates(): array {
		return [
			'a day that does not exist' => ['2026-02-31', '2026-03-04'],
			'an end that does not exist' => ['2026-04-01', '2026-04-31'],
			'not zero-padded' => ['2026-4-1', '2026-04-02'],
			'a year far ahead' => ['2026-04-01', '9999-12-31'],
			'a year long gone' => ['1999-12-31', '2026-04-01'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('implausibleDates')]
	public function testImplausibleDatesAreRejected(string $start, string $end): void {
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		// HR, so "entirely in the past" is not what refuses these.
		$this->permission->method('isHr')->willReturn(true);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->expects(self::never())->method('insert');

		$this->expectException(ValidationException::class);
		$this->service->create('hr', ['typeId' => 1, 'startDate' => $start, 'endDate' => $end, 'workingDays' => 1.0, 'employeeUid' => 'emp']);
	}

	/** @return array<string,array{0:string,1:int,2:bool}> */
	public static function spans(): array {
		return [
			'own leave of 366 days' => ['emp', 366, true],
			'own leave of 367 days' => ['emp', 367, false],
			'HR recording two years' => ['hr', 730, true],
			'HR recording 3660 days' => ['hr', 3660, true],
			'HR recording 3661 days' => ['hr', 3661, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('spans')]
	public function testTheLengthOfALeaveIsCapped(string $actor, int $days, bool $accepted): void {
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->expects($accepted ? self::once() : self::never())->method('insert')->willReturnArgument(0);

		if (!$accepted) {
			$this->expectException(ValidationException::class);
		}
		$start = new \DateTimeImmutable('+30 days');
		$this->service->create($actor, [
			'typeId' => 1,
			'startDate' => $start->format('Y-m-d'),
			'endDate' => $start->modify('+' . $days . ' days')->format('Y-m-d'),
			'workingDays' => 200.0,
			'employeeUid' => 'emp',
		]);
	}

	public function testHrCannotStretchRecordedLeaveBeyondTheCap(): void {
		$request = $this->pendingOwnRequest();
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(true);
		$this->requestMapper->expects(self::never())->method('update');

		$this->expectException(ValidationException::class);
		$this->service->update('hr', 5, ['endDate' => '2036-03-01']);
	}

	// ----------------------------------------- editing approved leave ----

	public function testEditingApprovedLeaveKeepsTheReasonThatWasNotResent(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$original->setReason('Family wedding abroad.');
		$this->decidable($original);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$edit = $this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0]);

		self::assertSame('Family wedding abroad.', $edit->getReason());
	}

	public function testEditingApprovedLeaveCanStillClearTheReason(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$original->setReason('Family wedding abroad.');
		$this->decidable($original);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$edit = $this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0, 'reason' => '']);

		self::assertSame('', $edit->getReason());
	}

	public function testChangingOnlyWhoCoversApprovedLeaveKeepsItApproved(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$original->setReason('Family wedding abroad.');
		$this->covering[5] = [Replacement::covering('kim', '2026-02-10', '2026-02-12')];
		$this->decidable($original);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->expects(self::never())->method('insert');
		$this->requestMapper->expects(self::once())->method('update')->willReturnArgument(0);
		$this->notifications->expects(self::once())->method('notifyReplacementCancelled')
			->with(self::anything(), self::callback(static fn (array $released): bool => array_map(static fn (Replacement $r): string => $r->getReplacementUid(), $released) === ['kim']));
		$this->notifications->expects(self::once())->method('notifyReplacementAssigned')
			->with(self::anything(), self::callback(static fn (array $assigned): bool => array_map(static fn (Replacement $r): string => $r->getReplacementUid(), $assigned) === ['lou']));

		// What the edit dialog sends: everything as approved, another replacement
		$edited = $this->service->update('emp', 5, [
			'startDate' => '2026-02-10',
			'endDate' => '2026-02-12',
			'workingDays' => 3.0,
			'reason' => 'Family wedding abroad.',
			'replacements' => [['uid' => 'lou']],
		]);

		self::assertSame(LeaveRequest::STATUS_APPROVED, $edited->getStatus());
		self::assertSame([['lou', '2026-02-10', '2026-02-12']], $this->savedCovering[5]);
	}

	public function testChangingTheDatesAndWhoCoversApprovedLeaveStillNeedsApproval(): void {
		$original = $this->pendingOwnRequest();
		$original->setStatus(LeaveRequest::STATUS_APPROVED);
		$this->covering[5] = [Replacement::covering('kim', '2026-02-10', '2026-02-12')];
		$this->decidable($original);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->expects(self::once())->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$edit = $this->service->update('emp', 5, ['startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0, 'replacements' => [['uid' => 'lou']]]);

		self::assertSame(5, $edit->getSupersedesId());
	}

	/** `emp` reports their own sick leave from $daysAgo days ago to today, with self-reporting on or off. */
	private function reportSick(int $daysAgo, ?string $managerUid = 'boss', bool $allowed = true, bool $open = false, int $endDaysAgo = 0): LeaveRequest {
		$sick = $this->type(3, false);
		$sick->setKey(LeaveType::SICK_KEY);
		$sick->setRequiresApproval(false);
		$this->leaveTypeMapper->method('find')->willReturn($sick);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->permission->method('getHrUids')->willReturn(['hr', 'emp']);
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn($managerUid);
		$this->config->method('canEmployeesReportSick')->willReturn($allowed);
		$this->config->method('getSickReportDaysBack')->willReturn(2);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->rebuildService();

		return $this->service->create('emp', [
			'typeId' => 3,
			'startDate' => date('Y-m-d', strtotime("-{$daysAgo} days")),
			'endDate' => date('Y-m-d', strtotime("-{$endDaysAgo} days")),
			'workingDays' => 1.0,
			'reason' => 'Tomás covers the queue',
			'openEnded' => $open,
		]);
	}

	public function testAnEmployeeReportsTheirOwnSickLeaveWithoutApproval(): void {
		$this->notifications->expects(self::once())->method('notifySickReported')
			->with(self::isInstanceOf(LeaveRequest::class), ['boss', 'hr']);

		$request = $this->reportSick(0);

		self::assertSame(LeaveRequest::STATUS_APPROVED, $request->getStatus());
		self::assertSame('emp', $request->getDecidedBy());
	}

	public function testTheHistorySaysTheEmployeeReportedIt(): void {
		$this->eventMapper->expects(self::once())->method('insert')->with(self::callback(
			static fn (RequestEvent $event): bool => str_ends_with((string)$event->getDetail(), 'Reported by the employee'),
		))->willReturnArgument(0);

		$this->reportSick(0);
	}

	public function testHrReportingTheirOwnSickLeaveTellsTheirManagerAndTheRestOfHr(): void {
		$sick = $this->type(3, false);
		$sick->setKey(LeaveType::SICK_KEY);
		$sick->setRequiresApproval(false);
		$this->leaveTypeMapper->method('find')->willReturn($sick);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => in_array($uid, ['hr', 'hr2'], true));
		$this->permission->method('getHrUids')->willReturn(['hr', 'hr2']);
		$this->managerResolver->method('getManagerUid')->with('hr')->willReturn('boss');
		$this->config->method('canEmployeesReportSick')->willReturn(true);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->notifications->expects(self::once())->method('notifySickReported')
			->with(self::isInstanceOf(LeaveRequest::class), ['boss', 'hr2']);
		$this->rebuildService();

		$today = date('Y-m-d');
		$this->service->create('hr', ['typeId' => 3, 'startDate' => $today, 'endDate' => $today, 'workingDays' => 1.0]);
	}

	public function testOpenEndedSickLeaveWaitsForThePersonToSayTheyAreBack(): void {
		$this->notifications->expects(self::once())->method('notifySickLeaveOpen');

		$request = $this->reportSick(0, open: true);

		self::assertTrue($request->getOpenEnded());
		self::assertNotNull($request->getConfirmedAt());
	}

	public function testSickLeaveThatIsOverCannotBeOpenEnded(): void {
		$this->requestMapper->expects(self::never())->method('insert');
		$this->expectException(ValidationException::class);

		$this->reportSick(2, open: true, endDaysAgo: 1);
	}

	/** `boss` records sick leave for $employee, from three days ago, without a working-day count. */
	private function managerRecordsSick(string $employee, string $typeKey = LeaveType::SICK_KEY): LeaveRequest {
		$sick = $this->type(3, false);
		$sick->setKey($typeKey);
		$sick->setRequiresApproval(false);
		$this->leaveTypeMapper->method('find')->willReturn($sick);
		$this->permission->method('getHrUids')->willReturn(['hr']);
		$this->managerResolver->method('getManagerUid')->willReturnCallback(static fn (string $uid): ?string => $uid === 'emp' ? 'boss' : 'someone-else');
		$this->config->method('canEmployeesReportSick')->willReturn(true);
		$this->config->method('getSickReportDaysBack')->willReturn(2);
		$this->workingDayCounter->method('count')->willReturn(4);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->rebuildService();

		return $this->service->create('boss', [
			'typeId' => 3,
			'employeeUid' => $employee,
			'startDate' => date('Y-m-d', strtotime('-3 days')),
			'endDate' => date('Y-m-d'),
		]);
	}

	public function testAManagerRecordsTheSickLeaveOfTheirReportAndHrHearsOfIt(): void {
		$this->notifications->expects(self::once())->method('notifySickReported')
			->with(self::isInstanceOf(LeaveRequest::class), ['hr']);
		$this->notifications->expects(self::never())->method('notifyAbsenceRecorded');

		$request = $this->managerRecordsSick('emp');

		self::assertSame('emp', $request->getEmployeeUid());
		self::assertSame(LeaveRequest::STATUS_APPROVED, $request->getStatus());
		// Counted on the server, and further back than the person could report themselves
		self::assertSame(4.0, $request->getWorkingDays());
	}

	public function testAManagerCannotRecordForSomeoneElsesReport(): void {
		$this->requestMapper->expects(self::never())->method('insert');
		$this->expectException(ForbiddenException::class);

		$this->managerRecordsSick('stranger');
	}

	public function testAManagerRecordsSickLeaveOnly(): void {
		$this->requestMapper->expects(self::never())->method('insert');
		$this->expectException(ForbiddenException::class);

		$this->managerRecordsSick('emp', 'unpaid');
	}

	/**
	 * HR records sick leave for `emp` from $start to $end over $other, the
	 * leave already booked; the overlap check sees it first, then what is left.
	 *
	 * @param list<LeaveRequest> $after what the overlap check finds once room was made
	 */
	private function sickOver(LeaveRequest $other, bool $countsAgainstBalance, string $start, string $end, array $after = []): LeaveRequest {
		$sick = $this->type(3, false);
		$sick->setKey(LeaveType::SICK_KEY);
		$sick->setRequiresApproval(false);
		$vacation = $this->type(1, true);
		$vacation->setKey('annual');
		$vacation->setCountsAgainstBalance($countsAgainstBalance);
		$this->leaveTypeMapper->method('find')->willReturnCallback(static fn (int $id): LeaveType => $id === 3 ? $sick : $vacation);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->requestMapper->method('findOverlapping')->willReturnOnConsecutiveCalls([$other], $after);
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->requestMapper->method('update')->willReturnArgument(0);
		// One working day per weekday in these ranges
		$this->workingDayCounter->method('count')->willReturnCallback(
			static fn (string $uid, string $from, string $to): int => (int)((strtotime($to) - strtotime($from)) / 86400) + 1,
		);
		$this->rebuildService();

		return $this->service->create('hr', ['typeId' => 3, 'employeeUid' => 'emp', 'startDate' => $start, 'endDate' => $end, 'workingDays' => 1.0]);
	}

	private function vacation(string $start, string $end, string $status = LeaveRequest::STATUS_APPROVED): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId(40);
		$request->setEmployeeUid('emp');
		$request->setTypeId(1);
		$request->setStartDate($start);
		$request->setEndDate($end);
		$request->setWorkingDays(5.0);
		$request->setStatus($status);
		return $request;
	}

	public function testSickLeaveOverAWholeVacationCancelsIt(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-09');

		$this->sickOver($vacation, true, '2027-03-08', '2027-03-10');

		self::assertSame(LeaveRequest::STATUS_CANCELLED, $vacation->getStatus());
	}

	public function testSickLeaveInTheMiddleOfAVacationSplitsItAndGivesTheDaysBack(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-12');
		$rest = null;
		$this->requestMapper->expects(self::exactly(3))->method('insert')->willReturnCallback(static function (LeaveRequest $r) use (&$rest): LeaveRequest {
			// The vacation's rest, the days the sick leave takes, then the sick leave
			$rest ??= $r;
			return $r;
		});

		$this->sickOver($vacation, true, '2027-03-10', '2027-03-10');

		self::assertSame(['2027-03-08', '2027-03-09', 2.0], [$vacation->getStartDate(), $vacation->getEndDate(), $vacation->getWorkingDays()]);
		self::assertNotNull($rest);
		self::assertSame(['2027-03-11', '2027-03-12', 2.0, LeaveRequest::STATUS_APPROVED], [$rest->getStartDate(), $rest->getEndDate(), $rest->getWorkingDays(), $rest->getStatus()]);
	}

	public function testTheVacationDaysSickLeaveTakesAreKeptForIt(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-12');
		$inserted = [];
		$this->requestMapper->method('insert')->willReturnCallback(static function (LeaveRequest $r) use (&$inserted): LeaveRequest {
			// The vacation's rest, the days the sick leave takes, then the sick leave
			$r->setId(41 + count($inserted));
			return $inserted[] = $r;
		});

		$sick = $this->sickOver($vacation, true, '2027-03-10', '2027-03-10');

		$taken = $inserted[1];
		self::assertSame(
			[1, '2027-03-10', '2027-03-10', 1.0, LeaveRequest::STATUS_CANCELLED, $sick->getId()],
			[$taken->getTypeId(), $taken->getStartDate(), $taken->getEndDate(), $taken->getWorkingDays(), $taken->getStatus(), $taken->getTakenById()],
		);
	}

	public function testAVacationSickLeaveCoversWhollyIsKeptForIt(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-09');
		$this->requestMapper->method('insert')->willReturnCallback(static function (LeaveRequest $r): LeaveRequest {
			$r->setId(50);
			return $r;
		});

		$this->sickOver($vacation, true, '2027-03-08', '2027-03-10');

		self::assertSame([LeaveRequest::STATUS_CANCELLED, 50], [$vacation->getStatus(), $vacation->getTakenById()]);
	}

	public function testCancelledSickLeaveGivesTheDaysItTookBackToTheVacation(): void {
		$taken = $this->takenBySickLeave();

		$this->cancelSickLeave(stillFree: true);

		self::assertSame([LeaveRequest::STATUS_APPROVED, null], [$taken->getStatus(), $taken->getTakenById()]);
	}

	public function testVacationDaysOtherLeaveCoversSinceStayCancelled(): void {
		$taken = $this->takenBySickLeave();

		$this->cancelSickLeave(stillFree: false);

		self::assertSame(LeaveRequest::STATUS_CANCELLED, $taken->getStatus());
	}

	public function testSickLeaveOverAPendingVacationKeepsWhatItWas(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-09', LeaveRequest::STATUS_PENDING);

		$this->sickOver($vacation, true, '2027-03-08', '2027-03-10');

		self::assertSame([LeaveRequest::STATUS_CANCELLED, LeaveRequest::STATUS_PENDING], [$vacation->getStatus(), $vacation->getTakenStatus()]);
	}

	public function testTheDaysSickLeaveCutsFromAVacationKeepTheirStatusAndWhereTheyCameFrom(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-12', LeaveRequest::STATUS_ESCALATED);
		$inserted = [];
		$this->requestMapper->method('insert')->willReturnCallback(static function (LeaveRequest $r) use (&$inserted): LeaveRequest {
			// The vacation's rest, the days the sick leave takes, then the sick leave
			$r->setId(41 + count($inserted));
			return $inserted[] = $r;
		});

		$this->sickOver($vacation, true, '2027-03-10', '2027-03-10');

		$taken = $inserted[1];
		self::assertSame(
			[LeaveRequest::STATUS_CANCELLED, LeaveRequest::STATUS_ESCALATED, 40],
			[$taken->getStatus(), $taken->getTakenStatus(), $taken->getTakenFromId()],
		);
	}

	public function testCancelledSickLeaveGivesUndecidedDaysBackUndecided(): void {
		$taken = $this->takenBySickLeave(LeaveRequest::STATUS_PENDING);
		$taken->setManagerUid('mgr');
		$taken->setCreatedAt(new \DateTime('2026-01-05 09:00:00'));
		// The line manager changed since the leave was asked for
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn('boss');
		$this->notifications->expects(self::once())->method('notifyNewRequest')->with($taken, 'boss');
		$before = new \DateTime();

		$this->cancelSickLeave(stillFree: true);

		self::assertSame([LeaveRequest::STATUS_PENDING, null, null, 'boss'], [$taken->getStatus(), $taken->getTakenById(), $taken->getDecidedBy(), $taken->getManagerUid()]);
		// A new escalation window starts, or the hourly job would send it to HR right away
		self::assertGreaterThanOrEqual($before->getTimestamp(), $taken->getCreatedAt()->getTimestamp());
	}

	public function testUndecidedDaysGoBackToHrWhenTheManagerIsAwayUntilAfterTheyStart(): void {
		$taken = $this->takenBySickLeave(LeaveRequest::STATUS_PENDING);
		$taken->setManagerUid('boss');
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn('boss');
		$away = $this->vacation('2026-01-01', '2026-01-01');
		$away->setOpenEnded(true);
		$this->requestMapper->method('findApprovedCovering')->willReturnCallback(static fn (string $uid): ?LeaveRequest => $uid === 'boss' ? $away : null);
		$this->notifications->expects(self::once())->method('notifyEscalation');
		$this->notifications->expects(self::never())->method('notifyNewRequest');

		$this->cancelSickLeave(stillFree: true);

		self::assertSame([LeaveRequest::STATUS_ESCALATED, true], [$taken->getStatus(), $taken->getEscalated()]);
	}

	public function testCancelledSickLeaveGivesEscalatedDaysBackToHr(): void {
		$taken = $this->takenBySickLeave(LeaveRequest::STATUS_ESCALATED);
		$taken->setManagerUid('mgr');
		$this->managerResolver->method('getManagerUid')->willReturn('mgr');
		$this->permission->method('getHrUids')->willReturn(['hr', 'hr2']);
		$this->notifications->expects(self::once())->method('notifyEscalation')->with($taken, ['hr', 'hr2']);
		$this->notifications->expects(self::never())->method('notifyNewRequest');

		$this->cancelSickLeave(stillFree: true);

		self::assertSame([LeaveRequest::STATUS_ESCALATED, true], [$taken->getStatus(), $taken->getEscalated()]);
	}

	public function testUndecidedDaysWithNobodyToAskGoBackToHr(): void {
		$taken = $this->takenBySickLeave(LeaveRequest::STATUS_PENDING);
		$this->notifications->expects(self::once())->method('notifyEscalation');
		$this->notifications->expects(self::never())->method('notifyNewRequest');

		$this->cancelSickLeave(stillFree: true);

		self::assertSame(LeaveRequest::STATUS_ESCALATED, $taken->getStatus());
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function closedSince(): array {
		return [
			'pending, rejected since' => [LeaveRequest::STATUS_PENDING, LeaveRequest::STATUS_REJECTED],
			'pending, cancelled since' => [LeaveRequest::STATUS_PENDING, LeaveRequest::STATUS_CANCELLED],
			'approved, withdrawn since' => [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CANCELLED],
		];
	}

	#[DataProvider('closedSince')]
	public function testDaysCutFromLeaveClosedSinceStayCancelled(string $was, string $now): void {
		$taken = $this->takenBySickLeave($was);
		$taken->setTakenFromId(40);
		$this->notifications->expects(self::never())->method('notifyNewRequest');

		$this->cancelSickLeave(stillFree: true, others: [$this->vacation('2027-03-08', '2027-03-09', $now)]);

		self::assertSame(LeaveRequest::STATUS_CANCELLED, $taken->getStatus());
	}

	public function testDaysCutFromLeaveAnEditReplacedAreVacationAgain(): void {
		$taken = $this->takenBySickLeave(LeaveRequest::STATUS_APPROVED);
		$taken->setTakenFromId(40);
		$edit = $this->vacation('2027-03-08', '2027-03-09');
		$edit->setId(45);
		$edit->setSupersedesId(40);
		$this->requestMapper->method('findBySupersedesId')->willReturnCallback(static fn (int $id): array => $id === 40 ? [$edit] : []);

		$this->cancelSickLeave(stillFree: true, others: [$this->vacation('2027-03-08', '2027-03-09', LeaveRequest::STATUS_CANCELLED), $edit]);

		self::assertSame(LeaveRequest::STATUS_APPROVED, $taken->getStatus());
	}

	private function takenBySickLeave(?string $takenStatus = null): LeaveRequest {
		$taken = $this->vacation('2027-03-10', '2027-03-10', LeaveRequest::STATUS_CANCELLED);
		$taken->setId(42);
		$taken->setTakenById(50);
		$taken->setTakenStatus($takenStatus);
		$this->requestMapper->method('findTakenBy')->with(50)->willReturn([$taken]);
		return $taken;
	}

	/**
	 * @param list<LeaveRequest> $others other requests of the person, by id
	 */
	private function cancelSickLeave(bool $stillFree, array $others = []): void {
		$sick = $this->vacation('2027-03-10', '2027-03-10');
		$sick->setId(50);
		$sick->setTypeId(3);
		$sick->setUpdatedAt(new \DateTime(self::SEEN));
		$byId = [50 => $sick];
		foreach ($others as $other) {
			$byId[$other->getId()] = $other;
		}
		$this->requestMapper->method('find')->willReturnCallback(static fn (int $id): LeaveRequest => $byId[$id] ?? throw new DoesNotExistException(''));
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->requestMapper->method('update')->willReturnArgument(0);
		$other = $this->vacation('2027-03-10', '2027-03-10');
		$other->setId(60);
		$this->requestMapper->method('findOverlapping')->willReturn($stillFree ? [] : [$other]);

		self::assertSame(LeaveRequest::STATUS_CANCELLED, $this->service->cancel('hr', 50)->getStatus());
	}

	public function testTheReplacementsOfASplitVacationCoverTheDaysLeftOnEachSide(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-12');
		$this->covering[40] = [Replacement::covering('kim', '2027-03-08', '2027-03-09'), Replacement::covering('lou', '2027-03-10', '2027-03-12')];
		$ids = [41, 43, 50];
		$this->requestMapper->method('insert')->willReturnCallback(static function (LeaveRequest $r) use (&$ids): LeaveRequest {
			// The vacation's rest, the days the sick leave takes, then the sick leave
			$r->setId(array_shift($ids));
			return $r;
		});

		$this->sickOver($vacation, true, '2027-03-10', '2027-03-10');

		self::assertSame([['kim', '2027-03-08', '2027-03-09']], $this->savedCovering[40]);
		self::assertSame([['lou', '2027-03-11', '2027-03-12']], $this->savedCovering[41]);
		// Who covered the days sick leave took covers them again if it is cancelled
		self::assertSame([['lou', '2027-03-10', '2027-03-10']], $this->savedCovering[43]);
	}

	public function testSickLeaveStillMeetsLeaveThatCountsAgainstNothing(): void {
		$unpaid = $this->vacation('2027-03-08', '2027-03-12');
		$this->expectException(ConflictException::class);

		$this->sickOver($unpaid, false, '2027-03-10', '2027-03-10', [$unpaid]);
	}

	public function testAVacationWithAChangeWaitingIsLeftAlone(): void {
		$vacation = $this->vacation('2027-03-08', '2027-03-12', LeaveRequest::STATUS_WITHDRAWAL_PENDING);
		$this->expectException(ConflictException::class);
		$this->expectExceptionMessage('Your leave on these days has a change waiting for approval.');

		$this->sickOver($vacation, true, '2027-03-10', '2027-03-10');
	}

	public function testOpenEndedSickLeaveGrowingIntoAVacationTakesItsFirstDay(): void {
		$vacation = $this->vacation('2027-03-11', '2027-03-19');
		$inserted = [];
		$this->requestMapper->method('insert')->willReturnCallback(static function (LeaveRequest $r) use (&$inserted): LeaveRequest {
			$r->setId(41 + count($inserted));
			return $inserted[] = $r;
		});
		$history = $this->writtenHistory();

		$sick = $this->sickLeaveGrowsOver($vacation, '2027-03-11');

		self::assertSame('2027-03-11', $sick->getEndDate());
		self::assertSame(['2027-03-12', '2027-03-19', 8.0, LeaveRequest::STATUS_APPROVED], [$vacation->getStartDate(), $vacation->getEndDate(), $vacation->getWorkingDays(), $vacation->getStatus()]);
		self::assertCount(1, $inserted);
		self::assertSame(
			[1, '2027-03-11', '2027-03-11', 1.0, LeaveRequest::STATUS_CANCELLED, 50],
			[$inserted[0]->getTypeId(), $inserted[0]->getStartDate(), $inserted[0]->getEndDate(), $inserted[0]->getWorkingDays(), $inserted[0]->getStatus(), $inserted[0]->getTakenById()],
		);
		$shortened = array_values(array_filter($history->getArrayCopy(), static fn (RequestEvent $e): bool => $e->getRequestId() === 40));
		self::assertCount(1, $shortened);
		self::assertSame(['request_sick_rescheduled', RequestEvent::ACTOR_SYSTEM], [$shortened[0]->getEventType(), $shortened[0]->getActorUid()]);
		self::assertStringContainsString('Shortened by sick leave', (string)$shortened[0]->getDetail());
	}

	public function testOpenEndedSickLeavePastAVacationTakesAllOfIt(): void {
		$vacation = $this->vacation('2027-03-11', '2027-03-19');
		$this->requestMapper->expects(self::never())->method('insert');

		$sick = $this->sickLeaveGrowsOver($vacation, '2027-03-22');

		self::assertSame('2027-03-22', $sick->getEndDate());
		self::assertSame([LeaveRequest::STATUS_CANCELLED, 50], [$vacation->getStatus(), $vacation->getTakenById()]);
	}

	public function testLongerSickLeaveMakesRoomOverTheAddedDaysOnly(): void {
		$vacation = $this->vacation('2027-03-11', '2027-03-19');
		$asked = [];
		$this->requestMapper->method('findOverlapping')->willReturnCallback(static function (string $uid, string $from, string $to, array $excludeIds = []) use (&$asked, $vacation): array {
			$asked[] = [$from, $to];
			return count($asked) === 1 ? [$vacation] : [];
		});

		$this->sickLeaveGrowsOver($vacation, '2027-03-12');

		self::assertSame([['2027-03-11', '2027-03-12'], ['2027-03-08', '2027-03-12']], $asked);
	}

	public function testShorterSickLeaveLeavesTheVacationAlone(): void {
		$vacation = $this->vacation('2027-03-11', '2027-03-19');
		$this->requestMapper->expects(self::once())->method('findOverlapping')->willReturn([]);
		$this->requestMapper->expects(self::never())->method('insert');

		$sick = $this->sickLeaveGrowsOver($vacation, '2027-03-09', 2.0);

		self::assertSame('2027-03-09', $sick->getEndDate());
		self::assertSame(['2027-03-11', LeaveRequest::STATUS_APPROVED], [$vacation->getStartDate(), $vacation->getStatus()]);
	}

	public function testLongerSickLeaveStillMeetsAVacationWithAChangeWaiting(): void {
		$vacation = $this->vacation('2027-03-11', '2027-03-19', LeaveRequest::STATUS_WITHDRAWAL_PENDING);
		$this->requestMapper->expects(self::never())->method('update');
		$this->expectException(ConflictException::class);
		$this->expectExceptionMessage('Your leave on these days has a change waiting for approval.');

		$this->sickLeaveGrowsOver($vacation, '2027-03-11');
	}

	/**
	 * Open-ended sick leave of `emp` from 2027-03-08 to 2027-03-10 (id 50) is
	 * moved by the app to end on $end, with $vacation booked after it; the
	 * overlap check sees the vacation first, then nothing.
	 */
	private function sickLeaveGrowsOver(LeaveRequest $vacation, string $end, float $workingDays = 4.0): LeaveRequest {
		$sickType = $this->type(3, false);
		$sickType->setKey(LeaveType::SICK_KEY);
		$sickType->setRequiresApproval(false);
		$vacationType = $this->type(1, true);
		$vacationType->setKey('annual');
		$vacationType->setCountsAgainstBalance(true);
		$this->leaveTypeMapper->method('find')->willReturnCallback(static fn (int $id): LeaveType => $id === 3 ? $sickType : $vacationType);
		$sick = $this->vacation('2027-03-08', '2027-03-10');
		$sick->setId(50);
		$sick->setTypeId(3);
		$sick->setWorkingDays(3.0);
		$sick->setOpenEnded(true);
		$this->requestMapper->method('find')->with(50)->willReturn($sick);
		$this->requestMapper->method('findOverlapping')->willReturnOnConsecutiveCalls([$vacation], []);
		$this->requestMapper->method('findBySupersedesId')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->requestMapper->method('update')->willReturnArgument(0);
		// One working day per day in these ranges
		$this->workingDayCounter->method('count')->willReturnCallback(
			static fn (string $uid, string $from, string $to): int => (int)((strtotime($to) - strtotime($from)) / 86400) + 1,
		);
		$this->rebuildService();

		return $this->service->rescheduleSickLeave(null, $sick, $end, true, $workingDays);
	}

	public function testHrIsToldAloneWhenTheReporterHasNoManager(): void {
		$this->notifications->expects(self::once())->method('notifySickReported')
			->with(self::isInstanceOf(LeaveRequest::class), ['hr']);

		$this->reportSick(0, null);
	}

	public function testSickLeaveCanBeReportedAFewDaysBack(): void {
		$request = $this->reportSick(2);

		self::assertSame(date('Y-m-d', strtotime('-2 days')), $request->getStartDate());
	}

	public function testOlderSickDaysAreLeftToHr(): void {
		$this->requestMapper->expects(self::never())->method('insert');
		$this->expectException(ValidationException::class);
		$this->expectExceptionMessage('Sick leave can be reported up to 2 days back. Ask HR to record older days.');

		$this->reportSick(3);
	}

	public function testSickLeaveStaysWithHrWhileSelfReportingIsOff(): void {
		$this->requestMapper->expects(self::never())->method('insert');
		$this->expectException(ForbiddenException::class);
		$this->expectExceptionMessage('This leave type is recorded by HR, not self-requested.');

		$this->reportSick(0, allowed: false);
	}

	public function testAnEmployeeReportsACategoryOfSickLeaveTheyMaySee(): void {
		$childSick = $this->type(4, false);
		$childSick->setKey('child_sick');
		$childSick->setRequiresApproval(false);
		$this->leaveTypeMapper->method('find')->willReturn($childSick);
		$this->config->method('canEmployeesReportSick')->willReturn(true);
		$this->config->method('getSickReportDaysBack')->willReturn(2);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->rebuildService();

		$today = date('Y-m-d');
		$request = $this->service->create('emp', ['typeId' => 4, 'startDate' => $today, 'endDate' => $today, 'workingDays' => 1.0]);

		self::assertSame(LeaveRequest::STATUS_APPROVED, $request->getStatus());
	}

	public function testAnHrOnlyCategoryStaysWithHr(): void {
		$hrOnly = $this->type(4, false);
		$hrOnly->setKey('child_sick');
		$hrOnly->setHrOnly(true);
		$this->leaveTypeMapper->method('find')->willReturn($hrOnly);
		$this->config->method('canEmployeesReportSick')->willReturn(true);
		$this->requestMapper->expects(self::never())->method('insert');
		$this->rebuildService();

		$this->expectException(ForbiddenException::class);
		$today = date('Y-m-d');
		$this->service->create('emp', ['typeId' => 4, 'startDate' => $today, 'endDate' => $today, 'workingDays' => 1.0]);
	}

	public function testSelfReportingCoversSickLeaveOnly(): void {
		// Any other HR-recorded type stays HR's, whatever the setting says
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, false));
		$this->config->method('canEmployeesReportSick')->willReturn(true);
		$this->requestMapper->expects(self::never())->method('insert');
		$this->rebuildService();

		$this->expectException(ForbiddenException::class);
		$today = date('Y-m-d');
		$this->service->create('emp', ['typeId' => 1, 'startDate' => $today, 'endDate' => $today, 'workingDays' => 1.0]);
	}

	/** HR records leave of the given type for `emp`, whose line manager is $managerUid. */
	private function hrRecordsFor(?string $managerUid, LeaveType $type): LeaveRequest {
		$this->leaveTypeMapper->method('find')->willReturn($type);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->managerResolver->method('getManagerUid')->with('emp')->willReturn($managerUid);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->rebuildService();

		$start = date('Y-m-d', strtotime('+30 days'));
		return $this->service->create('hr', [
			'typeId' => $type->getId(),
			'employeeUid' => 'emp',
			'startDate' => $start,
			'endDate' => $start,
			'workingDays' => 1.0,
			'reason' => 'Flu.',
		]);
	}

	public function testHrRecordingForSomeoneTellsTheirLineManagerOnce(): void {
		// Nobody asked the manager: without this they find out from the timeline.
		$this->notifications->expects(self::once())->method('notifyAbsenceRecorded')
			->with(self::callback(static fn (LeaveRequest $r): bool => $r->getEmployeeUid() === 'emp'), 'boss');

		$this->hrRecordsFor('boss', $this->type(2, false));
	}

	public function testHrRecordingForSomeoneWithoutALineManagerTellsNobody(): void {
		$this->notifications->expects(self::never())->method('notifyAbsenceRecorded');

		$this->hrRecordsFor(null, $this->type(2, false));
	}

	public function testALineManagerWhoRecordsTheAbsenceThemselvesIsNotTold(): void {
		$this->notifications->expects(self::never())->method('notifyAbsenceRecorded');

		$this->hrRecordsFor('hr', $this->type(2, false));
	}

	public function testBookingOwnAutoApprovedLeaveSendsNoAbsenceRecordedNotification(): void {
		// That message is about what HR did for somebody else.
		$type = $this->type(1, true);
		$type->setRequiresApproval(false);
		$this->leaveTypeMapper->method('find')->willReturn($type);
		$this->managerResolver->method('getManagerUid')->willReturn('boss');
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);
		$this->notifications->expects(self::never())->method('notifyAbsenceRecorded');
		$this->rebuildService();

		$start = date('Y-m-d', strtotime('+30 days'));
		$created = $this->service->create('emp', ['typeId' => 1, 'startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0]);

		self::assertSame(LeaveRequest::STATUS_APPROVED, $created->getStatus());
	}

	// ---------------------------------------------- free text in the history ----

	/**
	 * @return \ArrayObject<int, RequestEvent> filled as history entries are written
	 */
	private function writtenHistory(): \ArrayObject {
		$events = new \ArrayObject();
		$this->eventMapper->method('insert')->willReturnCallback(static function (RequestEvent $event) use ($events): RequestEvent {
			$events->append($event);
			return $event;
		});
		return $events;
	}

	/**
	 * @param \ArrayObject<int, RequestEvent> $events
	 * @return array{0: ?string, 1: ?string} detail and HR detail of the one entry of that type
	 */
	private static function details(\ArrayObject $events, string $eventType): array {
		$matching = array_values(array_filter($events->getArrayCopy(), static fn (RequestEvent $e): bool => $e->getEventType() === $eventType));
		self::assertCount(1, $matching, $eventType);
		return [$matching[0]->getDetail(), $matching[0]->getHrDetail()];
	}

	public function testTheReasonOfANewRequestIsInItsHistoryForHrOnly(): void {
		$events = $this->writtenHistory();

		$request = $this->hrRecordsFor('boss', $this->type(2, false));

		$what = 'Type 2, ' . $request->getStartDate() . ' (1 day)';
		self::assertSame(
			[$what . ' · Recorded by HR', $what . ' · Reason: “Flu.” · Recorded by HR'],
			self::details($events, 'request_created'),
		);
	}

	public function testANewRequestWithoutAReasonHasNoHrDetail(): void {
		$events = $this->writtenHistory();
		$type = $this->type(1, true);
		$this->leaveTypeMapper->method('find')->willReturn($type);
		$this->managerResolver->method('getManagerUid')->willReturn('boss');
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('insert')->willReturnArgument(0);

		$start = date('Y-m-d', strtotime('+30 days'));
		$this->service->create('emp', ['typeId' => 1, 'startDate' => $start, 'endDate' => $start, 'workingDays' => 1.0]);

		self::assertSame(['Type 1, ' . $start . ' (1 day)', null], self::details($events, 'request_created'));
	}

	public static function reasonChanges(): array {
		return [
			'added' => ['', 'Moving house', 'Reason added', 'Reason: “Moving house”'],
			'changed' => ['Moving', 'Moving house', 'Reason changed', 'Reason “Moving” → “Moving house”'],
			'cleared' => ['Moving', '', 'Reason cleared', null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('reasonChanges')]
	public function testAnHrEditSaysTheReasonChangedAndKeepsTheTextForHr(string $was, string $now, string $detail, ?string $hrDetail): void {
		$events = $this->writtenHistory();
		$request = $this->pendingOwnRequest();
		$request->setReason($was);
		$this->requestMapper->method('find')->with(5)->willReturn($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('canModify')->willReturn(true);
		$this->permission->method('isHr')->with('hr')->willReturn(true);

		$this->service->update('hr', 5, ['reason' => $now]);

		self::assertSame([$detail, $hrDetail], self::details($events, 'request_hr_edited'));
	}

	public function testAnEmployeeEditSaysTheReasonChangedAndKeepsTheTextForHr(): void {
		$events = $this->writtenHistory();
		$start = date('Y-m-d', strtotime('+30 days'));
		$request = $this->pendingOwnRequest();
		$request->setStartDate($start);
		$request->setEndDate($start);
		$request->setWorkingDays(1.0);
		$request->setReason('Moving');
		$this->decidable($request);
		$this->permission->method('isHr')->willReturn(false);
		$this->leaveTypeMapper->method('find')->willReturn($this->type(1, true));
		$this->requestMapper->method('findOverlapping')->willReturn([]);
		$this->requestMapper->method('update')->willReturnArgument(0);

		$this->service->update('emp', 5, ['reason' => 'Moving house', 'workingDays' => 1.0]);

		self::assertSame(['Reason changed', 'Reason “Moving” → “Moving house”'], self::details($events, 'request_updated'));
	}

	/** @return array<string, array{string, \Closure(RequestService): mixed, string, string}> */
	public static function commentsInTheHistory(): array {
		return [
			'a rejection' => [LeaveRequest::STATUS_PENDING, static fn (RequestService $s) => $s->reject('mgr', 5, 'Too thin that week', self::SEEN), 'request_rejected', 'Too thin that week'],
			'an approval' => [LeaveRequest::STATUS_PENDING, static fn (RequestService $s) => $s->approve('mgr', 5, 'Enjoy', self::SEEN), 'request_approved', 'Enjoy'],
			'a declined withdrawal' => [LeaveRequest::STATUS_WITHDRAWAL_PENDING, static fn (RequestService $s) => $s->reject('mgr', 5, 'Nobody to cover', self::SEEN), 'withdrawal_rejected', 'Nobody to cover'],
			'a comment' => [LeaveRequest::STATUS_PENDING, static fn (RequestService $s) => $s->addComment('emp', 5, 'MRI on Monday'), 'comment_added', 'MRI on Monday'],
		];
	}

	/** @param \Closure(RequestService): mixed $action */
	#[DataProvider('commentsInTheHistory')]
	public function testWhatIsWrittenIsInTheHistoryForHrOnly(string $status, \Closure $action, string $eventType, string $text): void {
		$events = $this->writtenHistory();
		$request = $this->pendingOwnRequest();
		$request->setStatus($status);
		$this->decidable($request);
		$this->requestMapper->method('update')->willReturnArgument(0);
		$this->commentMapper->method('insert')->willReturnArgument(0);

		$action($this->service);

		self::assertSame([null, $text], self::details($events, $eventType));
	}

	public function testOnlyHrReadsTheFreeTextOfTheHistory(): void {
		$this->requestMapper->method('find')->with(5)->willReturn($this->pendingOwnRequest());
		$this->permission->method('canView')->willReturn(true);
		$this->permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$this->commentMapper->method('findForRequest')->willReturn([]);
		$created = new RequestEvent();
		$created->setEventType('request_created');
		$created->setDetail('Type 1, 2026-02-10 – 2026-02-12 (3 days)');
		$created->setHrDetail('Type 1, 2026-02-10 – 2026-02-12 (3 days) · Reason: “Migraine”');
		$comment = new RequestEvent();
		$comment->setEventType('comment_added');
		$comment->setHrDetail('MRI on Monday');
		$cancelled = new RequestEvent();
		$cancelled->setEventType('request_cancelled');
		$this->eventMapper->method('findForRequest')->willReturn([$created, $comment, $cancelled]);

		foreach (['emp', 'mgr'] as $uid) {
			$history = $this->service->getDetail($uid, 5)['history'];
			self::assertSame(['Type 1, 2026-02-10 – 2026-02-12 (3 days)', null, null], array_column($history, 'detail'), $uid);
			self::assertStringNotContainsString('hrDetail', json_encode($history, JSON_THROW_ON_ERROR), $uid);
		}
		self::assertSame(
			['Type 1, 2026-02-10 – 2026-02-12 (3 days) · Reason: “Migraine”', 'MRI on Monday', null],
			array_column($this->service->getDetail('hr', 5)['history'], 'detail'),
		);
	}
}
