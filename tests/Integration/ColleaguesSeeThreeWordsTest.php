<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\Api\AbsenceProvider;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Service\CalendarService;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\LeaveVisibility;
use OCA\Absence\Service\ManagerResolver;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\ProfileService;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Reader;

/**
 * What each viewer sees of Robin's leave of every kind (§8): HR, Robin, Kim
 * (Robin's manager) and Sam (a colleague), on the timeline, the team calendar
 * and for other apps, with Robin's choice and the admin's switch.
 */
class ColleaguesSeeThreeWordsTest extends TestCase {
	private const ROBIN = 'itest-three-robin';
	private const KIM = 'itest-three-kim';
	private const SAM = 'itest-three-sam';
	private const HR = 'itest-three-hr';
	private const USERS = [self::ROBIN, self::KIM, self::SAM, self::HR];
	private const HR_GROUP = 'itest-three-hr';
	private const STAFF_GROUP = 'itest-three-staff';
	private const CUSTOM_KEY = 'itest_three_custom';
	/** The seeded types, and one HR added */
	private const KINDS = ['annual', 'sick', 'doctors_note', 'unpaid', 'family', 'maternity', self::CUSTOM_KEY];

	/** @var array<string, mixed> */
	private array $snapshot = [];
	/** @var array<string, int> type key => request id */
	private array $requests = [];
	/** @var array<string, int> type key => type id */
	private array $typeIds = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$users = Server::get(IUserManager::class);
		$groups = Server::get(IGroupManager::class);
		$hr = $groups->createGroup(self::HR_GROUP);
		$staff = $groups->createGroup(self::STAFF_GROUP);
		foreach (self::USERS as $uid) {
			$user = $users->createUser($uid, 'Itest-Password-three-' . $uid);
			$user->setDisplayName(ucfirst(substr($uid, strlen('itest-three-'))));
			$staff->addUser($user);
		}
		$hr->addUser($users->get(self::HR));
		$users->get(self::ROBIN)->setManagerUids([self::KIM]);
		$users->get(self::SAM)->setManagerUids([self::KIM]);
	}

	public static function tearDownAfterClass(): void {
		foreach (self::USERS as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		foreach ([self::HR_GROUP, self::STAFF_GROUP] as $gid) {
			Server::get(IGroupManager::class)->get($gid)?->delete();
		}
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		$this->snapshot = Server::get(ConfigService::class)->getAdminConfig();
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, self::HR_GROUP);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, self::STAFF_GROUP);
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_CALDAV_SHARED, true);
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, true);

		$custom = new LeaveType();
		$custom->setKey(self::CUSTOM_KEY);
		$custom->setLabel('Itest training');
		$custom->setCountsAgainstBalance(false);
		Server::get(LeaveTypeMapper::class)->insert($custom);
		foreach (Server::get(LeaveTypeMapper::class)->findAll() as $type) {
			$this->typeIds[$type->getKey()] = (int)$type->getId();
		}

		$year = Server::get(ClockService::class)->serverYear();
		foreach (self::KINDS as $week => $key) {
			$start = (new \DateTimeImmutable($year . '-03-02'))->modify('+' . $week . ' weeks');
			$request = new LeaveRequest();
			$request->setEmployeeUid(self::ROBIN);
			$request->setManagerUid(self::KIM);
			$request->setTypeId($this->typeIds[$key]);
			$request->setStartDate($start->format('Y-m-d'));
			$request->setEndDate($start->modify('+2 days')->format('Y-m-d'));
			$request->setWorkingDays(3.0);
			$request->setStatus(LeaveRequest::STATUS_APPROVED);
			$request->setCreatedAt(new \DateTime());
			$request->setUpdatedAt(new \DateTime());
			$this->requests[$key] = (int)Server::get(LeaveRequestMapper::class)->insert($request)->getId();
		}
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->delete('absence_requests')->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter(self::ROBIN)))->executeStatement();
		$qb = $db->getQueryBuilder();
		$qb->delete('absence_leave_types')->where($qb->expr()->eq('key', $qb->createNamedParameter(self::CUSTOM_KEY)))->executeStatement();
		Server::get(IUserConfig::class)->deleteUserConfig(self::ROBIN, ConfigService::APP_ID, ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE);
		$appConfig = Server::get(IAppConfig::class);
		foreach ($this->snapshot as $key => $value) {
			$appConfig->deleteKey(ConfigService::APP_ID, $key);
			match (true) {
				is_bool($value) => $appConfig->setValueBool(ConfigService::APP_ID, $key, $value),
				is_int($value) => $appConfig->setValueInt(ConfigService::APP_ID, $key, $value),
				is_float($value) => $appConfig->setValueFloat(ConfigService::APP_ID, $key, $value),
				default => $appConfig->setValueString(ConfigService::APP_ID, $key, (string)$value),
			};
		}
		parent::tearDown();
	}

	public function testAColleagueSeesVacationSickOrAbsentAndNoType(): void {
		self::assertSame([
			'annual' => [null, 'vacation'],
			'sick' => [null, 'sick'],
			'doctors_note' => [null, 'absent'],
			'unpaid' => [null, 'absent'],
			'family' => [null, 'absent'],
			'maternity' => [null, 'absent'],
			self::CUSTOM_KEY => [null, 'absent'],
		], $this->timelineOf(self::SAM));
	}

	public function testThePersonAndTheirManagerSeeTheTypeButNotAnHrOnlyOne(): void {
		$expected = [
			'annual' => [$this->typeIds['annual'], 'vacation'],
			'sick' => [$this->typeIds['sick'], 'sick'],
			// A confidential category of sick leave, seen by the person and their manager (§5.7)
			'doctors_note' => [$this->typeIds['doctors_note'], 'absent'],
			'unpaid' => [$this->typeIds['unpaid'], 'absent'],
			'family' => [$this->typeIds['family'], 'absent'],
			'maternity' => [null, 'absent'],
			self::CUSTOM_KEY => [$this->typeIds[self::CUSTOM_KEY], 'absent'],
		];
		self::assertSame($expected, $this->timelineOf(self::ROBIN), 'Robin');
		self::assertSame($expected, $this->timelineOf(self::KIM), 'their manager');
	}

	public function testHrSeesEveryType(): void {
		foreach ($this->timelineOf(self::HR) as $key => [$typeId]) {
			self::assertSame($this->typeIds[$key], $typeId, $key);
		}
	}

	public function testSickLeaveThePersonHidesIsAbsentForColleaguesOnly(): void {
		Server::get(ConfigService::class)->setSickShownAsOutOfOffice(self::ROBIN, true);

		self::assertSame([null, 'absent'], $this->timelineOf(self::SAM)['sick']);
		self::assertSame([$this->typeIds['sick'], 'absent'], $this->timelineOf(self::KIM)['sick'], 'the manager still sees the type');
		self::assertSame([null, 'vacation'], $this->timelineOf(self::SAM)['annual']);
	}

	public function testWithTheAdminSwitchOffSickLeaveIsAbsentAndTheProfileSwitchIsGone(): void {
		self::assertFalse(Server::get(ProfileService::class)->get(self::ROBIN, self::ROBIN)['sickAsOutOfOffice']);

		Server::get(IAppConfig::class)->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, false);

		self::assertSame([null, 'absent'], $this->timelineOf(self::SAM)['sick']);
		self::assertSame([null, 'vacation'], $this->timelineOf(self::SAM)['annual']);
		self::assertNull(Server::get(ProfileService::class)->get(self::ROBIN, self::ROBIN)['sickAsOutOfOffice']);
	}

	public function testTheTeamCalendarSaysVacationSickOrAbsent(): void {
		self::assertSame([
			'annual' => 'Robin · Vacation',
			'sick' => 'Robin · Sick',
			'doctors_note' => 'Robin · Absent',
			'unpaid' => 'Robin · Absent',
			'family' => 'Robin · Absent',
			'maternity' => 'Robin · Absent',
			self::CUSTOM_KEY => 'Robin · Absent',
		], $this->calendarTitles(self::SAM));
		self::assertSame($this->calendarTitles(self::SAM), $this->calendarTitles(self::HR), 'the same for HR: the calendar is shared as a whole');

		Server::get(ConfigService::class)->setSickShownAsOutOfOffice(self::ROBIN, true);
		self::assertSame('Robin · Absent', $this->calendarTitles(self::SAM)['sick']);
	}

	public function testOtherAppsGetAnnualOrSickOrNothing(): void {
		$provider = Server::get(AbsenceProvider::class);
		$keys = [];
		foreach ($this->requests as $key => $id) {
			$keys[$key] = $provider->toAbsence(Server::get(LeaveRequestMapper::class)->find($id))->typeKey;
		}

		self::assertSame([
			'annual' => 'annual',
			'sick' => 'sick',
			'doctors_note' => null,
			'unpaid' => null,
			'family' => null,
			'maternity' => null,
			self::CUSTOM_KEY => null,
		], $keys);
	}

	/**
	 * @return array<string, array{?int, string}> type key of Robin's leave => typeId and shownAs the viewer gets
	 */
	private function timelineOf(string $viewer): array {
		$year = Server::get(ClockService::class)->serverYear();
		$events = $this->coverage()->getCoverage([self::ROBIN], $year . '-03-01', $year . '-05-31', null, $viewer)['events'];
		$byKey = [];
		foreach ($events as $event) {
			$byKey[(string)array_search($event['requestId'], $this->requests, true)] = [$event['typeId'], $event['shownAs']];
		}
		return $byKey;
	}

	/**
	 * @return array<string, string> type key of Robin's leave => title on the viewer's team calendar
	 */
	private function calendarTitles(string $viewer): array {
		[$directory, $resolver, $permission] = $this->fresh();
		$calendar = new CalendarService(Server::get(ConfigService::class), Server::get(LeaveVisibility::class), Server::get(LeaveRequestMapper::class),
			Server::get(LeaveTypeMapper::class), Server::get(IUserManager::class), Server::get(IFactory::class), $permission, $directory,
			Server::get(ClockService::class), Server::get(EmployeeService::class), Server::get(ReplacementMapper::class));
		$titles = [];
		foreach ($this->requests as $key => $id) {
			$ics = $calendar->teamEvents($viewer)['absence-team-' . $id . '.ics']['ics'] ?? null;
			self::assertNotNull($ics, $key);
			$titles[$key] = (string)Reader::read($ics)->VEVENT->SUMMARY;
		}
		return $titles;
	}

	/**
	 * The resolver and the directory remember what they read for the length of
	 * a web request, so each read builds its own.
	 */
	private function coverage(): CoverageService {
		[$directory, $resolver, $permission] = $this->fresh();
		return new CoverageService(Server::get(LeaveRequestMapper::class), Server::get(LeaveTypeMapper::class), $resolver, $permission,
			Server::get(ConfigService::class), Server::get(LeaveVisibility::class), $directory, Server::get(IUserManager::class),
			Server::get(IFactory::class)->get(ConfigService::APP_ID, 'en'), Server::get(ReplacementMapper::class));
	}

	/**
	 * @return array{EmployeeDirectory, ManagerResolver, PermissionService}
	 */
	private function fresh(): array {
		$directory = new EmployeeDirectory(Server::get(IUserManager::class), Server::get(IGroupManager::class), Server::get(ConfigService::class), Server::get(LoggerInterface::class));
		$resolver = new ManagerResolver(Server::get(IUserManager::class), Server::get(IUserConfig::class), $directory, Server::get(LoggerInterface::class));
		$permission = new PermissionService(Server::get(IGroupManager::class), $resolver, Server::get(ConfigService::class),
			Server::get(LeaveTypeMapper::class), Server::get(IFactory::class)->get(ConfigService::APP_ID, 'en'), Server::get(LoggerInterface::class), $directory, Server::get(ClockService::class));
		return [$directory, $resolver, $permission];
	}
}
