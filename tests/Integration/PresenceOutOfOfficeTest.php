<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\PresenceMapper;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\PresenceService;
use OCA\Absence\Service\ReplacementService;
use OCA\DAV\BackgroundJob\OutOfOfficeEventDispatcherJob;
use OCA\DAV\CalDAV\Schedule\Plugin;
use OCA\DAV\Db\AbsenceMapper;
use OCA\DAV\Db\Property;
use OCA\DAV\Db\PropertyMapper;
use OCA\DAV\Service\AbsenceService;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\IAvailabilityCoordinator;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/**
 * The out-of-office and the working hours of Settings > Availability (§10.1)
 * against the real dav app: set from approved leave and the contract, and only
 * ever the app's own out-of-office changed.
 */
class PresenceOutOfOfficeTest extends TestCase {
	private const ROBIN = 'itest-ooo-robin';
	private const KIM = 'itest-ooo-kim';
	private const LOU = 'itest-ooo-lou';
	private const SAM = 'itest-ooo-sam';
	private const AVAILABILITY = '{' . Plugin::NS_CALDAV . '}calendar-availability';

	private string $employeesGroup = '';
	private bool $enabled = true;
	/** @var list<int> */
	private array $requestIds = [];
	private string $today = '';

	protected function setUp(): void {
		parent::setUp();
		Server::get(IAppManager::class)->loadApp('dav');
		$users = Server::get(IUserManager::class);
		foreach ([self::ROBIN, self::KIM] as $uid) {
			($users->get($uid) ?? $users->createUser($uid, 'Itest-Password-ooo-1'))->setDisplayName($uid === self::KIM ? 'Itest Kim' : 'Itest Robin');
		}
		$appConfig = Server::get(IAppConfig::class);
		$this->employeesGroup = $appConfig->getValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP);
		$this->enabled = $appConfig->getValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, true);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, '');
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, true);
		$this->today = Server::get(ClockService::class)->todayFor(self::ROBIN);
	}

	protected function tearDown(): void {
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, $this->employeesGroup);
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, $this->enabled);
		$mapper = Server::get(LeaveRequestMapper::class);
		foreach ($mapper->findByIds($this->requestIds) as $request) {
			$mapper->delete($request);
		}
		$presence = Server::get(PresenceMapper::class)->findOrNew(self::ROBIN);
		if ($presence->getId() !== null) {
			Server::get(PresenceMapper::class)->delete($presence);
		}
		$robin = Server::get(IUserManager::class)->get(self::ROBIN);
		if ($robin !== null) {
			Server::get(AbsenceService::class)->clearAbsence($robin);
		}
		$properties = Server::get(PropertyMapper::class);
		foreach ($properties->findPropertyByPathAndName(self::ROBIN, 'calendars/' . self::ROBIN . '/inbox', self::AVAILABILITY) as $property) {
			$properties->delete($property);
		}
		Server::get(EmployeeService::class)->purge(self::ROBIN);
		foreach ([self::ROBIN, self::KIM, self::LOU, self::SAM] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		Server::get(ReplacementMapper::class)->deleteForRequests($this->requestIds);
		parent::tearDown();
	}

	public function testTheNextLeaveSetsTheOutOfOfficeWithTheReplacement(): void {
		$request = $this->leave('annual', 1, 5, self::KIM);

		$this->presence()->reconcile(self::ROBIN);

		$absence = Server::get(AbsenceService::class)->getAbsence(self::ROBIN);
		self::assertNotNull($absence);
		self::assertSame([$request->getStartDate(), $request->getEndDate(), 'Vacation', self::KIM, 'Itest Kim'],
			[$absence->getFirstDay(), $absence->getLastDay(), $absence->getStatus(), $absence->getReplacementUserId(), $absence->getReplacementUserDisplayName()]);
		$lastDay = (new \DateTimeImmutable($request->getEndDate()))->format('F j, Y');
		self::assertSame('I\'m out of office until ' . $lastDay . '. Please contact Itest Kim instead.', $absence->getMessage());
	}

	public function testTheNextReplacementTakesOverOnTheirFirstDay(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::LOU => 'Itest Lou', self::SAM => 'Itest Sam'] as $uid => $name) {
			($users->get($uid) ?? $users->createUser($uid, 'Itest-Password-ooo-' . $uid))->setDisplayName($name);
		}
		$request = $this->leave('annual', -1, 3, self::KIM, [[self::LOU, 0], [self::SAM, 2]]);

		$this->presence()->reconcile(self::ROBIN);

		$absence = Server::get(AbsenceService::class)->getAbsence(self::ROBIN);
		self::assertNotNull($absence);
		self::assertSame([self::LOU, 'Itest Lou'], [$absence->getReplacementUserId(), $absence->getReplacementUserDisplayName()], 'Lou takes over today');
		$date = static fn (int $offset): string => (new \DateTimeImmutable($request->getStartDate()))->modify(sprintf('+%d days', $offset))->format('F j, Y');
		self::assertSame('I\'m out of office until ' . $date(4) . '. Please contact Itest Lou until ' . $date(2) . ', then Itest Sam.', $absence->getMessage());
	}

	public function testCancellingTheLeaveRemovesTheOutOfOffice(): void {
		$request = $this->leave('annual', 0, 2);
		$this->presence()->reconcile(self::ROBIN);
		self::assertNotNull(Server::get(AbsenceService::class)->getAbsence(self::ROBIN));

		$this->setStatus($request, LeaveRequest::STATUS_CANCELLED);
		$this->presence()->reconcile(self::ROBIN);

		self::assertNull(Server::get(AbsenceService::class)->getAbsence(self::ROBIN));
	}

	public function testRemovingTheOutOfOfficeLeavesTheJobsOfOtherPeopleAlone(): void {
		$service = Server::get(AbsenceService::class);
		$jobs = Server::get(IJobList::class);
		$kim = Server::get(IUserManager::class)->get(self::KIM);
		self::assertNotNull($kim);
		$kims = $service->createOrUpdateAbsence($kim, $this->day(10), $this->day(12), 'Conference', 'At a conference');
		$request = $this->leave('annual', 1, 2);
		$this->presence()->reconcile(self::ROBIN);
		$robins = Server::get(AbsenceMapper::class)->findByUserId(self::ROBIN);
		$job = static fn (int $id, string $event): array => ['id' => $id, 'event' => $event];
		self::assertTrue($jobs->has(OutOfOfficeEventDispatcherJob::class, $job($robins->getId(), 'start')));

		$this->setStatus($request, LeaveRequest::STATUS_CANCELLED);
		$this->presence()->reconcile(self::ROBIN);

		try {
			self::assertFalse($jobs->has(OutOfOfficeEventDispatcherJob::class, $job($robins->getId(), 'start')));
			self::assertFalse($jobs->has(OutOfOfficeEventDispatcherJob::class, $job($robins->getId(), 'end')));
			self::assertTrue($jobs->has(OutOfOfficeEventDispatcherJob::class, $job($kims->getId(), 'start')), 'the start of somebody else\'s out-of-office');
			self::assertTrue($jobs->has(OutOfOfficeEventDispatcherJob::class, $job($kims->getId(), 'end')), 'the end of somebody else\'s out-of-office');
		} finally {
			Server::get(AbsenceMapper::class)->delete($kims);
			$jobs->remove(OutOfOfficeEventDispatcherJob::class, $job($kims->getId(), 'start'));
			$jobs->remove(OutOfOfficeEventDispatcherJob::class, $job($kims->getId(), 'end'));
		}
	}

	public function testMovedDatesMoveTheOutOfOffice(): void {
		$request = $this->leave('annual', 1, 3);
		$this->presence()->reconcile(self::ROBIN);

		$request->setEndDate($this->day(6));
		Server::get(LeaveRequestMapper::class)->update($request);
		$this->presence()->reconcile(self::ROBIN);

		self::assertSame($this->day(6), Server::get(AbsenceService::class)->getAbsence(self::ROBIN)?->getLastDay());
	}

	public function testACategoryOfSickLeaveSaysAbsent(): void {
		$this->leave('child_sick', 0, 1);
		$this->presence()->reconcile(self::ROBIN);
		$absence = Server::get(AbsenceService::class)->getAbsence(self::ROBIN);
		self::assertSame('Absent', $absence?->getStatus());
		self::assertStringNotContainsStringIgnoringCase('child', $absence->getMessage());
		self::assertStringNotContainsStringIgnoringCase('sick', $absence->getMessage());
	}

	public function testSickLeaveSaysSickUnlessHidden(): void {
		$this->leave('sick', 0, 1);
		$this->presence()->reconcile(self::ROBIN);
		$absence = Server::get(AbsenceService::class)->getAbsence(self::ROBIN);
		self::assertSame('Sick', $absence?->getStatus());
		self::assertStringNotContainsStringIgnoringCase('sick', $absence->getMessage());

		Server::get(ConfigService::class)->setSickShownAsOutOfOffice(self::ROBIN, true);
		try {
			$this->presence()->reconcile(self::ROBIN);
			self::assertSame('Absent', Server::get(AbsenceService::class)->getAbsence(self::ROBIN)?->getStatus(), 'the person hides it');
		} finally {
			Server::get(ConfigService::class)->setSickShownAsOutOfOffice(self::ROBIN, false);
		}

		$appConfig = Server::get(IAppConfig::class);
		$before = $appConfig->getValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK);
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, false);
		try {
			$this->presence()->reconcile(self::ROBIN);
			self::assertSame('Absent', Server::get(AbsenceService::class)->getAbsence(self::ROBIN)?->getStatus(), 'the admin keeps it from colleagues');
		} finally {
			$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, $before);
		}
	}

	public function testALeaveFurtherAheadLeavesTheOutOfOfficeFree(): void {
		$request = $this->leave('annual', 2, 5);

		$this->presence()->reconcile(self::ROBIN);
		self::assertNull(Server::get(AbsenceService::class)->getAbsence(self::ROBIN), 'not before the day before it starts');

		// Moved to start tomorrow, then away again
		$request->setStartDate($this->day(1));
		Server::get(LeaveRequestMapper::class)->update($request);
		$this->presence()->reconcile(self::ROBIN);
		self::assertSame('Vacation', Server::get(AbsenceService::class)->getAbsence(self::ROBIN)?->getStatus());

		$request->setStartDate($this->day(3));
		Server::get(LeaveRequestMapper::class)->update($request);
		$this->presence()->reconcile(self::ROBIN);
		self::assertNull(Server::get(AbsenceService::class)->getAbsence(self::ROBIN));
	}

	public function testOnceTheirOwnHasEndedTheLeaveTakesTheOutOfOfficeBack(): void {
		$this->leave('annual', 0, 5);
		$this->presence()->reconcile(self::ROBIN);
		$service = Server::get(AbsenceService::class);
		// They used it for something else, which is over
		$service->createOrUpdateAbsence($this->robin(), $this->day(-3), $this->day(-1), 'Conference', 'At a conference');

		$this->presence()->reconcile(self::ROBIN);

		self::assertSame('Vacation', $service->getAbsence(self::ROBIN)?->getStatus());
	}

	public function testAnOutOfOfficeTheyRemovedDuringTheLeaveStaysOff(): void {
		$this->leave('annual', 0, 5);
		$this->presence()->reconcile(self::ROBIN);
		Server::get(AbsenceMapper::class)->deleteByUserId(self::ROBIN);
		Server::get(IAvailabilityCoordinator::class)->clearCache(self::ROBIN);

		$this->presence()->reconcile(self::ROBIN);
		$this->presence()->reconcile(self::ROBIN);

		self::assertNull(Server::get(AbsenceService::class)->getAbsence(self::ROBIN));
	}

	public function testAnOutOfOfficeOfTheirOwnIsNeverReplaced(): void {
		$service = Server::get(AbsenceService::class);
		$service->createOrUpdateAbsence($this->robin(), $this->day(4), $this->day(8), 'Conference', 'At a conference');
		$this->leave('annual', 1, 5);

		$this->presence()->reconcile(self::ROBIN);

		self::assertSame('Conference', $service->getAbsence(self::ROBIN)?->getStatus());
	}

	public function testAnOutOfOfficeThatEndedIsReplaced(): void {
		$service = Server::get(AbsenceService::class);
		$service->createOrUpdateAbsence($this->robin(), $this->day(-9), $this->day(-2), 'Conference', 'At a conference');
		$this->leave('annual', 1, 5);

		$this->presence()->reconcile(self::ROBIN);

		self::assertSame('Vacation', $service->getAbsence(self::ROBIN)?->getStatus());
	}

	public function testTheirChangesToTheAppsOutOfOfficeMakeItTheirs(): void {
		$request = $this->leave('annual', 1, 5);
		$this->presence()->reconcile(self::ROBIN);
		$service = Server::get(AbsenceService::class);
		$service->createOrUpdateAbsence($this->robin(), $this->day(1), $this->day(5), 'Vacation', 'Back on Monday, no laptop');

		$this->presence()->reconcile(self::ROBIN);
		self::assertSame('Back on Monday, no laptop', $service->getAbsence(self::ROBIN)?->getMessage(), 'not overwritten');

		$this->setStatus($request, LeaveRequest::STATUS_CANCELLED);
		$this->presence()->reconcile(self::ROBIN);
		self::assertNotNull($service->getAbsence(self::ROBIN), 'not removed');
	}

	public function testDeletingTheAccountRemovesTheOutOfOffice(): void {
		$this->leave('annual', 1, 5);
		$this->presence()->reconcile(self::ROBIN);

		$this->robin()->delete();

		self::assertNull(Server::get(AbsenceService::class)->getAbsence(self::ROBIN));
	}

	public function testSwitchingTheSettingOffRemovesTheOutOfOfficeAndKeepsTheWorkingHours(): void {
		$this->contract([1, 2, 3, 4]);
		$this->leave('annual', 1, 5);
		$this->presence()->reconcile(self::ROBIN);

		Server::get(IAppConfig::class)->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, false);
		$this->presence()->reconcileAll();

		self::assertNull(Server::get(AbsenceService::class)->getAbsence(self::ROBIN));
		self::assertSame([['090000', '170000', ['MO', 'TU', 'WE', 'TH']]], $this->workingHours());
	}

	public function testWithoutWorkingHoursTheContractDaysGetNineToFive(): void {
		$this->contract([1, 2, 3, 4]);

		$this->presence()->reconcileAll();

		self::assertSame([['090000', '170000', ['MO', 'TU', 'WE', 'TH']]], $this->workingHours());
	}

	public function testTheirOwnWorkingHoursOnlyLoseTheDaysOutsideTheContract(): void {
		$value = "BEGIN:VCALENDAR\r\nPRODID:Nextcloud DAV app\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nEND:VTIMEZONE\r\nBEGIN:VAVAILABILITY\r\n"
			. "BEGIN:AVAILABLE\r\nDTSTART;TZID=Europe/Berlin:20261204T080000\r\nDTEND;TZID=Europe/Berlin:20261204T160000\r\nUID:own\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TU,WE\r\nEND:AVAILABLE\r\n"
			. "END:VAVAILABILITY\r\nEND:VCALENDAR\r\n";
		$property = new Property();
		$property->setUserid(self::ROBIN);
		$property->setPropertypath('calendars/' . self::ROBIN . '/inbox');
		$property->setPropertyname(self::AVAILABILITY);
		$property->setPropertyvalue($value);
		$property->setValuetype(1);
		Server::get(PropertyMapper::class)->insert($property);
		$this->contract([1, 2, 4, 5]);

		// As HR saving the contract does
		$this->presence()->reconcile(self::ROBIN);

		// Wednesday goes; Thursday and Friday, which they had left off, are not switched on
		self::assertSame([['080000', '160000', ['MO', 'TU']]], $this->workingHours());
	}

	private function presence(): PresenceService {
		return Server::get(PresenceService::class);
	}

	private function robin(): IUser {
		$user = Server::get(IUserManager::class)->get(self::ROBIN);
		self::assertNotNull($user);
		return $user;
	}

	private function day(int $offset): string {
		return (new \DateTimeImmutable($this->today))->modify(sprintf('%+d days', $offset))->format('Y-m-d');
	}

	/** @param list<int> $weekdays */
	private function contract(array $weekdays): void {
		Server::get(EmployeeService::class)->saveContract(self::ROBIN, null, null, [['from' => '2000-01-01', 'weekdays' => $weekdays, 'percent' => null]], null);
	}

	/**
	 * @param ?string $replacement who covers from the first day
	 * @param list<array{string, int}> $takeOvers who takes over next, and the day they do
	 */
	private function leave(string $typeKey, int $from, int $to, ?string $replacement = null, array $takeOvers = []): LeaveRequest {
		$typeId = null;
		foreach (Server::get(LeaveTypeMapper::class)->findAll() as $type) {
			if ($type->getKey() === $typeKey) {
				$typeId = (int)$type->getId();
			}
		}
		self::assertNotNull($typeId, 'seeded type ' . $typeKey);
		$request = new LeaveRequest();
		$request->setEmployeeUid(self::ROBIN);
		$request->setTypeId($typeId);
		$request->setStartDate($this->day($from));
		$request->setEndDate($this->day($to));
		$request->setWorkingDays((float)($to - $from + 1));
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setCreatedAt(new \DateTime());
		$request->setUpdatedAt(new \DateTime());
		$request = Server::get(LeaveRequestMapper::class)->insert($request);
		$this->requestIds[] = (int)$request->getId();
		if ($replacement !== null) {
			$starts = [[$replacement, $from], ...$takeOvers];
			$replacements = [];
			foreach ($starts as $index => [$uid, $first]) {
				$last = isset($starts[$index + 1]) ? $starts[$index + 1][1] - 1 : $to;
				$replacements[] = Replacement::covering($uid, $this->day($first), $this->day($last));
			}
			Server::get(ReplacementService::class)->save((int)$request->getId(), $replacements);
		}
		return $request;
	}

	private function setStatus(LeaveRequest $request, string $status): void {
		$request->setStatus($status);
		Server::get(LeaveRequestMapper::class)->update($request);
	}

	/**
	 * @return list<array{string, string, list<string>}> start, end and days of each range
	 */
	private function workingHours(): array {
		$property = Server::get(PropertyMapper::class)->findPropertyByPathAndName(self::ROBIN, 'calendars/' . self::ROBIN . '/inbox', self::AVAILABILITY)[0] ?? null;
		self::assertNotNull($property);
		$ranges = [];
		foreach (Reader::read($property->getPropertyvalue())->VAVAILABILITY->select('AVAILABLE') as $available) {
			$ranges[] = [substr((string)$available->DTSTART, -6), substr((string)$available->DTEND, -6), array_values((array)$available->RRULE->getParts()['BYDAY'])];
		}
		return $ranges;
	}
}
