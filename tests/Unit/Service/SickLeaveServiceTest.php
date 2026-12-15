<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\Attachment;
use OCA\Absence\Db\AttachmentMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\ManagerResolver;
use OCA\Absence\Service\NotificationService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Service\SickLeaveService;
use OCA\Absence\Service\WorkingDayCounter;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\Config\IUserConfig;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SickLeaveServiceTest extends TestCase {
	use L10nMockTrait;

	private const TODAY = '2026-12-09';

	private LeaveRequestMapper&MockObject $requests;
	private LeaveTypeMapper&MockObject $types;
	private RequestService&MockObject $requestService;
	private NotificationService&MockObject $notifications;
	private ConfigService&MockObject $config;
	private ClockService&MockObject $clock;
	private IUserConfig&MockObject $userConfig;
	private AttachmentMapper&MockObject $attachments;
	private SickLeaveService $service;
	private LeaveType $sick;
	/** @var list<string> public holidays of `emp`, Y-m-d */
	private array $holidays = [];

	protected function setUp(): void {
		parent::setUp();
		$this->requests = $this->createMock(LeaveRequestMapper::class);
		$this->types = $this->createMock(LeaveTypeMapper::class);
		$this->sick = new LeaveType();
		$this->sick->setId(2);
		$this->sick->setKey(LeaveType::SICK_KEY);
		$this->types->method('find')->willReturnCallback(fn (): LeaveType => $this->sick);
		$this->types->method('findAll')->willReturnCallback(fn (): array => [$this->sick]);
		$this->requestService = $this->createMock(RequestService::class);
		// Reschedules hand back the request as changed
		$this->requestService->method('rescheduleSickLeave')->willReturnCallback(
			static function (?string $actor, LeaveRequest $r, string $end, bool $open, float $days): LeaveRequest {
				$r->setEndDate($end);
				$r->setOpenEnded($open);
				$r->setWorkingDays($days);
				return $r;
			},
		);
		$permission = $this->createMock(PermissionService::class);
		$permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => $uid === 'hr');
		$permission->method('getHrUids')->willReturn(['hr']);
		$managers = $this->createMock(ManagerResolver::class);
		$managers->method('getManagerUid')->willReturnCallback(static fn (string $uid): ?string => $uid === 'emp' ? 'boss' : null);
		$counter = $this->createMock(WorkingDayCounter::class);
		$counter->method('count')->willReturn(3);
		// Monday to Friday, without the holidays
		$counter->method('days')->willReturnCallback(function (string $uid, string $start, string $end): array {
			$days = [];
			for ($day = new \DateTimeImmutable($start); $day->format('Y-m-d') <= $end; $day = $day->modify('+1 day')) {
				if ((int)$day->format('N') <= 5 && !in_array($day->format('Y-m-d'), $this->holidays, true)) {
					$days[] = $day->format('Y-m-d');
				}
			}
			return $days;
		});
		$this->notifications = $this->createMock(NotificationService::class);
		$this->clock = $this->createMock(ClockService::class);
		$this->clock->method('todayFor')->willReturn(self::TODAY);
		$this->clock->method('serverToday')->willReturn(self::TODAY);
		$this->clock->method('now')->willReturn(new \DateTime(self::TODAY . ' 08:00'));
		$this->config = $this->createMock(ConfigService::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->attachments = $this->createMock(AttachmentMapper::class);
		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => ucfirst($uid));
		$managers->method('getDirectReports')->willReturnCallback(static fn (string $uid): array => $uid === 'boss' ? ['emp'] : []);
		$this->service = new SickLeaveService($this->requests, $this->types, $this->requestService, $permission, $managers,
			$counter, $this->notifications, $this->clock, $this->config, $this->l10nMock(), $this->createMock(LoggerInterface::class), $this->userConfig,
			$this->attachments, $users);
	}

	private function sickLeave(string $start = '2026-12-07', string $end = self::TODAY, bool $open = true, string $status = LeaveRequest::STATUS_APPROVED): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId(9);
		$request->setEmployeeUid('emp');
		$request->setTypeId(2);
		$request->setStartDate($start);
		$request->setEndDate($end);
		$request->setStatus($status);
		$request->setOpenEnded($open);
		$request->setCreatedAt(new \DateTime($start));
		$this->requestService->method('get')->willReturn($request);
		return $request;
	}

	/** @return array<string, array{string}> */
	public static function followers(): array {
		return ['the person' => ['emp'], 'their manager' => ['boss'], 'HR' => ['hr']];
	}

	#[DataProvider('followers')]
	public function testThePersonTheirManagerAndHrSaySomeoneIsBack(string $actor): void {
		$this->sickLeave();
		$this->notifications->expects(self::once())->method('notifySickBack')
			->with(self::isInstanceOf(LeaveRequest::class), array_values(array_diff(['boss', 'hr'], [$actor])));

		$back = $this->service->back($actor, 9, '2026-12-10');

		self::assertSame(self::TODAY, $back->getEndDate());
		self::assertFalse($back->getOpenEnded());
		self::assertSame(3.0, $back->getWorkingDays());
	}

	public function testBackDefaultsToTodayForThePerson(): void {
		$this->sickLeave();

		self::assertSame('2026-12-08', $this->service->back('emp', 9, null)->getEndDate());
	}

	public function testAColleagueCannotSaySomeoneIsBack(): void {
		$this->sickLeave();
		$this->requestService->expects(self::never())->method('rescheduleSickLeave');

		$this->expectException(ForbiddenException::class);
		$this->service->back('colleague', 9, '2026-12-10');
	}

	public function testAConfidentialCategoryStaysWithHr(): void {
		$this->sick->setKey('child_sick');
		$this->sick->setHrOnly(true);
		$this->sickLeave();

		$this->expectException(ForbiddenException::class);
		$this->service->back('boss', 9, '2026-12-10');
	}

	public function testBackOnTheFirstSickDayIsACancellation(): void {
		$this->sickLeave();

		$this->expectException(ValidationException::class);
		$this->service->back('emp', 9, '2026-12-07');
	}

	public function testNobodyIsBackFromSickLeaveThatHasAnEndDate(): void {
		// It ends on its own; ending it earlier over vacation would leave the vacation days nowhere
		$this->sickLeave(end: '2026-12-12', open: false);

		$this->requestService->expects(self::never())->method('rescheduleSickLeave');
		$this->expectException(ConflictException::class);
		$this->service->back('emp', 9, '2026-12-10');
	}

	public function testOnlySickLeaveIsFollowedUp(): void {
		$this->sick->setKey('annual');
		$this->sickLeave();

		$this->expectException(ConflictException::class);
		$this->service->extend('emp', 9, '2026-12-11');
	}

	public function testExtendingWithoutADateLetsItRunOn(): void {
		$this->sickLeave(end: '2026-12-08', open: false);
		$this->notifications->expects(self::once())->method('notifySickLeaveOpen');

		$extended = $this->service->extend('boss', 9, null);

		self::assertTrue($extended->getOpenEnded());
		self::assertSame(self::TODAY, $extended->getEndDate());
	}

	public function testThePersonCannotConfirmTheirOwnSickLeave(): void {
		$this->sickLeave();

		$this->expectException(ForbiddenException::class);
		$this->service->confirm('emp', 9);
	}

	public function testTheManagerConfirmsItGoesOn(): void {
		$this->sickLeave();
		$this->requests->expects(self::once())->method('update')->willReturnArgument(0);

		$confirmed = $this->service->confirm('boss', 9);

		self::assertEquals(new \DateTime(self::TODAY . ' 08:00'), $confirmed->getConfirmedAt());
	}

	public function testOpenEndedSickLeaveFromBeforeTodayMovesToToday(): void {
		$stale = $this->sickLeave(end: '2026-12-08');
		$current = clone $stale;
		$current->setEndDate(self::TODAY);
		$this->requests->method('findOpenEnded')->willReturn([$stale, $current]);
		$this->requestService->expects(self::once())->method('rescheduleSickLeave')
			->with(null, $stale, self::TODAY, true, 3.0)
			->willReturnArgument(1);

		self::assertSame(1, $this->service->rollForward());
	}

	private function leave(string $start, string $end, int $typeId = 1): LeaveRequest {
		$leave = new LeaveRequest();
		$leave->setEmployeeUid('emp');
		$leave->setTypeId($typeId);
		$leave->setStartDate($start);
		$leave->setEndDate($end);
		$leave->setStatus(LeaveRequest::STATUS_APPROVED);
		return $leave;
	}

	/**
	 * Other leave of `emp` from the given days on, as findOverlapping finds it.
	 *
	 * @param list<LeaveRequest> $leave
	 */
	private function otherLeave(array $leave): void {
		$this->requests->method('findOverlapping')->willReturnCallback(
			static fn (string $uid, string $start, string $end): array => array_values(array_filter(
				$leave,
				static fn (LeaveRequest $r): bool => $r->getStartDate() <= $end && $r->getEndDate() >= $start,
			)),
		);
	}

	/**
	 * Today is Wednesday 9 December 2026.
	 *
	 * @return array<string, array{string, list<array{string, string}>, list<string>, bool}>
	 */
	public static function expectedBack(): array {
		return [
			'ended yesterday' => ['2026-12-08', [], [], true],
			'over the weekend, back on Monday' => ['2026-12-04', [], [], false],
			'more sick leave from today' => ['2026-12-08', [['2026-12-09', '2026-12-11']], [], false],
			'vacation from today' => ['2026-12-08', [['2026-12-09', '2026-12-09']], [], false],
			'a public holiday today' => ['2026-12-08', [], ['2026-12-09'], false],
			'a weekend and vacation in between' => ['2026-12-04', [['2026-12-07', '2026-12-08']], [], true],
			'a public holiday in between' => ['2026-12-07', [], ['2026-12-08'], true],
			'vacation in between, at work before it' => ['2026-12-03', [['2026-12-07', '2026-12-08']], [], false],
		];
	}

	/**
	 * @param list<array{string, string}> $leave
	 * @param list<string> $holidays
	 */
	#[DataProvider('expectedBack')]
	public function testTheManagerHearsOnTheFirstDayThePersonIsBack(string $end, array $leave, array $holidays, bool $told): void {
		$ended = $this->sickLeave(start: '2026-11-30', end: $end, open: false);
		$this->holidays = $holidays;
		$this->requests->method('findApprovedEndingBetween')->with('2026-10-10', '2026-12-08', [2])->willReturn([$ended]);
		$this->otherLeave(array_map(fn (array $l): LeaveRequest => $this->leave(...$l), $leave));
		$this->requests->method('findOpenEnded')->willReturn([]);
		$this->notifications->expects($told ? self::once() : self::never())->method('notifySickExpectedBack')->with($ended, 'boss');

		$this->service->followUps();
	}

	public function testBackToBackSickLeaveTellsOnceForTheLastOne(): void {
		$first = $this->sickLeave(start: '2026-11-30', end: '2026-12-04', open: false);
		$second = $this->leave('2026-12-07', '2026-12-08', 2);
		$second->setId(10);
		$this->requests->method('findApprovedEndingBetween')->willReturn([$second, $first]);
		$this->otherLeave([$second]);
		$this->requests->method('findOpenEnded')->willReturn([]);
		$this->notifications->expects(self::once())->method('notifySickExpectedBack')->with($second, 'boss');

		$this->service->followUps();
	}

	/** @return array<string, array{string, string, string, bool}> */
	public static function longSickLeave(): array {
		return [
			'six weeks in two spells' => ['2026-06-01', '2026-06-21', '', true],
			'one day short of six weeks' => ['2026-06-01', '2026-06-20', '', false],
			'told already this year' => ['2026-06-01', '2026-06-21', '2026-07-01', false],
			'told over a year ago' => ['2026-06-01', '2026-06-21', '2025-12-01', true],
		];
	}

	#[DataProvider('longSickLeave')]
	public function testHrAndTheManagerHearOfLongSickLeaveOnceAYear(string $start, string $end, string $alertedOn, bool $told): void {
		// 21 days now, and 21 (or 20) days in June
		$spring = $this->sickLeave(start: '2026-11-19', end: self::TODAY, open: false);
		$june = clone $spring;
		$june->setStartDate($start);
		$june->setEndDate($end);
		$this->config->method('getSickAlertWeeks')->willReturn(6);
		$this->requests->method('findInForceBetween')->with('2025-12-10', self::TODAY)->willReturn([$june, $spring]);
		$this->requests->method('findApprovedEndingBetween')->willReturn([]);
		$this->requests->method('findOpenEnded')->willReturn([]);
		$this->userConfig->method('getValueString')->willReturn($alertedOn);
		$this->notifications->expects($told ? self::once() : self::never())->method('notifyLongSickLeave')->with($spring, ['boss', 'hr']);
		$this->userConfig->expects($told ? self::once() : self::never())->method('setValueString');

		$this->service->followUps();
	}

	/** @return array<string, array{string, bool}> */
	public static function stillSick(): array {
		return [
			// 21 days in June, then 21 days ending on these days
			'ended in the summer' => ['2026-07-21', false],
			'ended yesterday' => ['2026-12-08', false],
			'ends today' => ['2026-12-09', true],
			'ends next week' => ['2026-12-16', true],
		];
	}

	#[DataProvider('stillSick')]
	public function testOnlySickLeaveStillGoingOnTells(string $secondSpellEnd, bool $told): void {
		$june = $this->sickLeave(start: '2026-06-01', end: '2026-06-21', open: false);
		$second = clone $june;
		$second->setStartDate((new \DateTimeImmutable(min($secondSpellEnd, self::TODAY)))->modify('-20 days')->format('Y-m-d'));
		$second->setEndDate($secondSpellEnd);
		$this->config->method('getSickAlertWeeks')->willReturn(6);
		$this->requests->method('findInForceBetween')->willReturn([$june, $second]);
		$this->requests->method('findApprovedEndingBetween')->willReturn([]);
		$this->requests->method('findOpenEnded')->willReturn([]);
		$this->userConfig->method('getValueString')->willReturn('');
		$this->notifications->expects($told ? self::once() : self::never())->method('notifyLongSickLeave')->with($second, ['boss', 'hr']);

		$this->service->followUps();
	}

	public function testOnlyPlainSickLeaveCounts(): void {
		$childSick = $this->sickLeave(start: '2026-06-01', end: '2026-08-01', open: false);
		$childSick->setTypeId(7);
		$this->config->method('getSickAlertWeeks')->willReturn(6);
		$this->requests->method('findInForceBetween')->willReturn([$childSick]);
		$this->requests->method('findApprovedEndingBetween')->willReturn([]);
		$this->requests->method('findOpenEnded')->willReturn([]);
		$this->notifications->expects(self::never())->method('notifyLongSickLeave');

		$this->service->followUps();
	}

	/** The sick leave of `emp` and of `other`, in force today; `emp`'s has a doctor's note */
	private function sickToday(): void {
		$mine = $this->sickLeave();
		$other = clone $mine;
		$other->setId(10);
		$other->setEmployeeUid('other');
		$vacation = clone $mine;
		$vacation->setId(11);
		$vacation->setTypeId(1);
		$this->requests->method('findInForceBetween')->with(self::TODAY, self::TODAY)->willReturn([$mine, $other, $vacation]);
		$note = new Attachment();
		$note->setRequestId(9);
		$this->attachments->method('findForRequests')->willReturn([$note]);
	}

	public function testHrSeesEverybodyOffSickTodayAndWhoseNoteIsIn(): void {
		$this->sickToday();

		$today = $this->service->offSickToday('hr');

		self::assertSame(['emp' => true, 'other' => false], array_column($today, 'hasNote', 'employeeUid'));
		self::assertSame('Emp', $today[0]['employeeName']);
	}

	public function testAManagerSeesTheirReportsOnly(): void {
		$this->sickToday();

		$today = $this->service->offSickToday('boss');

		self::assertSame(['emp'], array_column($today, 'employeeUid'));
		// Whether it was provided to HR, never the document itself
		self::assertTrue($today[0]['hasNote']);
	}

	public function testAnyoneElseSeesNobody(): void {
		$this->requests->expects(self::never())->method('findInForceBetween');

		self::assertSame([], $this->service->offSickToday('colleague'));
	}

	public function testAManagerDoesNotSeeAConfidentialCategory(): void {
		$this->sick->setKey('child_sick');
		$this->sick->setHrOnly(true);
		$this->sickToday();

		self::assertSame([], $this->service->offSickToday('boss'));
		self::assertCount(2, $this->service->offSickToday('hr'));
	}

	/** @return array<string, array{string, bool}> */
	public static function confirmations(): array {
		return [
			'confirmed a week ago' => ['2026-12-02 08:00', true],
			'confirmed two weeks ago' => ['2026-11-25 08:00', true],
			'confirmed six days ago' => ['2026-12-03 08:00', false],
			'confirmed eight days ago' => ['2026-12-01 08:00', false],
		];
	}

	#[DataProvider('confirmations')]
	public function testTheManagerAndHrAreAskedEveryWeek(string $confirmedAt, bool $asked): void {
		$open = $this->sickLeave(start: '2026-11-01');
		$open->setConfirmedAt(new \DateTime($confirmedAt));
		$this->config->method('getSickConfirmDays')->willReturn(7);
		$this->requests->method('findApprovedEndingBetween')->willReturn([]);
		$this->requests->method('findOpenEnded')->willReturn([$open]);
		$this->notifications->expects($asked ? self::once() : self::never())->method('notifySickStillOpen')->with($open, ['boss', 'hr']);

		$this->service->followUps();
	}

	/** @return array<string, array{string, int, bool}> */
	public static function missedRuns(): array {
		return [
			'due yesterday, the job did not run' => ['2026-12-01 08:00', 2, true],
			'due three days ago, last run four days ago' => ['2026-11-29 08:00', 4, true],
			'due three days ago, asked then' => ['2026-11-29 08:00', 1, false],
			'not due since the last run' => ['2026-12-04 08:00', 3, false],
		];
	}

	#[DataProvider('missedRuns')]
	public function testARunAfterAMissedDayStillAsksOnce(string $confirmedAt, int $daysSinceLastRun, bool $asked): void {
		$open = $this->sickLeave(start: '2026-11-01');
		$open->setConfirmedAt(new \DateTime($confirmedAt));
		$this->config->method('getSickConfirmDays')->willReturn(7);
		$this->requests->method('findApprovedEndingBetween')->willReturn([]);
		$this->requests->method('findOpenEnded')->willReturn([$open]);
		$this->notifications->expects($asked ? self::once() : self::never())->method('notifySickStillOpen');

		$this->service->followUps($daysSinceLastRun);
	}

	public function testThePersonIsRemindedOfTheDoctorsNoteTheyHaveNotAdded(): void {
		$reported = $this->sickLeave();
		$reported->setDecidedBy('emp');
		$recorded = clone $reported;
		$recorded->setId(10);
		$recorded->setDecidedBy('boss');
		$after = new \DateTimeImmutable('2026-12-08 08:00');
		$before = new \DateTimeImmutable('2026-12-09 08:00');
		$this->requests->expects(self::once())->method('findApprovedCreatedBetween')->with($after, $before, [2])->willReturn([$reported, $recorded]);
		$this->attachments->method('findForRequests')->willReturn([]);

		$reminded = [];
		$this->notifications->method('notifySickNoteMissing')->willReturnCallback(static function (LeaveRequest $r) use (&$reminded): void {
			$reminded[] = $r->getId();
		});

		$this->service->remindNotes($after, $before);

		self::assertSame([9, 10], $reminded);
	}

	public function testNoReminderOnceTheNoteIsInOrWhenHrRecordedTheSickLeave(): void {
		$withNote = $this->sickLeave();
		$withNote->setDecidedBy('emp');
		$byHr = clone $withNote;
		$byHr->setId(10);
		$byHr->setDecidedBy('hr');
		$this->requests->method('findApprovedCreatedBetween')->willReturn([$withNote, $byHr]);
		$note = new Attachment();
		$note->setRequestId(9);
		$this->attachments->method('findForRequests')->willReturn([$note]);

		$this->notifications->expects(self::never())->method('notifySickNoteMissing');

		$this->service->remindNotes(new \DateTimeImmutable('2026-12-08'), new \DateTimeImmutable('2026-12-09'));
	}

	public function testConfidentialSickLeaveIsNotReminded(): void {
		$this->sick->setHrOnly(true);
		$this->requests->expects(self::never())->method('findApprovedCreatedBetween');

		$this->service->remindNotes(new \DateTimeImmutable('2026-12-08'), new \DateTimeImmutable('2026-12-09'));
	}

	public function testTheManagerAndHrHearTheSickLeaveGoesOnLonger(): void {
		$this->sickLeave(open: false);
		$this->notifications->expects(self::once())->method('notifySickChanged')
			->with(self::anything(), NotificationService::SUBJECT_SICK_DATES_CHANGED, ['hr']);

		$this->service->extend('boss', 9, '2026-12-14');
	}
}
