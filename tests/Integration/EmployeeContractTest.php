<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Controller\ConfigController;
use OCA\Absence\Controller\ProfileController;
use OCA\Absence\Db\ContractPeriodMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\PersonalDefaultsService;
use OCA\Absence\Service\PresenceService;
use OCA\Absence\Service\ProfileService;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Service\SessionService;
use OCA\DAV\CalDAV\Schedule\Plugin;
use OCA\DAV\Db\PropertyMapper;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The contract data HR keeps per employee and the profile page (§6.4), against a
 * real server.
 */
class EmployeeContractTest extends TestCase {
	private const HR = 'itest-contract-hr';
	private const EMPLOYEE = 'itest-contract-emp';
	private const MANAGER = 'itest-contract-mgr';
	private const OTHER = 'itest-contract-other';
	private const CONFIDENTIAL_KEY = 'itest_contract_conf';

	private EmployeeService $service;

	private bool $createdHrGroup = false;

	protected function setUp(): void {
		parent::setUp();
		// No group holds the HR role until one is chosen (§12)
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, 'hr');
		$users = Server::get(IUserManager::class);
		foreach ([self::HR, self::EMPLOYEE, self::MANAGER, self::OTHER] as $i => $uid) {
			$users->createUser($uid, 'Itest-Password-' . ($i + 10));
		}
		$groups = Server::get(IGroupManager::class);
		$this->createdHrGroup = !$groups->groupExists('hr');
		($groups->get('hr') ?? $groups->createGroup('hr'))->addUser($users->get(self::HR));
		$users->get(self::EMPLOYEE)->setManagerUids([self::MANAGER]);
		$this->service = Server::get(EmployeeService::class);
	}

	protected function tearDown(): void {
		foreach ([self::HR, self::EMPLOYEE, self::MANAGER, self::OTHER] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
			// The working hours a saved contract switched (§10.1) outlive the account
			$properties = Server::get(PropertyMapper::class);
			foreach ($properties->findPropertyByPathAndName($uid, 'calendars/' . $uid . '/inbox', '{' . Plugin::NS_CALDAV . '}calendar-availability') as $property) {
				$properties->delete($property);
			}
		}
		$types = Server::get(LeaveTypeMapper::class);
		foreach ($types->findAll() as $type) {
			if ($type->getKey() === self::CONFIDENTIAL_KEY) {
				$types->delete($type);
			}
		}
		if ($this->createdHrGroup) {
			Server::get(IGroupManager::class)->get('hr')?->delete();
		}
		Server::get(IAppConfig::class)->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP);
		parent::tearDown();
	}

	public function testTheWorkingPatternChangesFromItsDate(): void {
		$this->service->saveContract(self::EMPLOYEE, '2024-03-01', null, [
			['from' => '2026-07-01', 'weekdays' => [4, 1, 2, 3], 'percent' => 80],
			['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
		], self::HR);

		self::assertNull($this->service->weekdaysOn(self::EMPLOYEE, '2024-02-29'));
		self::assertSame([1, 2, 3, 4, 5], $this->service->weekdaysOn(self::EMPLOYEE, '2026-06-30'));
		self::assertSame([1, 2, 3, 4], $this->service->weekdaysOn(self::EMPLOYEE, '2026-07-01'));
		self::assertSame(['2024-03-01', '2026-07-01'], array_column($this->service->getContract(self::EMPLOYEE)['periods'], 'from'));
	}

	public function testThePrefillUsesTheContractOverMondayToFriday(): void {
		$defaults = Server::get(PersonalDefaultsService::class);
		self::assertSame(ConfigService::DEFAULT_WORK_WEEKDAYS, $defaults->resolve(self::EMPLOYEE)['workWeekdays']);

		$this->service->saveContract(self::EMPLOYEE, null, null, [['from' => '2000-01-01', 'weekdays' => [2, 3, 4, 5], 'percent' => 80]], self::HR);

		self::assertSame('2,3,4,5', $defaults->resolve(self::EMPLOYEE)['workWeekdays']);
	}

	/**
	 * @param list<array<string, mixed>> $periods
	 */
	#[DataProvider('invalidContracts')]
	public function testInvalidContractsAreRefused(?string $start, ?string $end, array $periods): void {
		$this->expectException(ValidationException::class);
		$this->service->saveContract(self::EMPLOYEE, $start, $end, $periods, self::HR);
	}

	/**
	 * @return array<string, array{?string, ?string, list<array<string, mixed>>}>
	 */
	public static function invalidContracts(): array {
		return [
			'end before start' => ['2026-05-01', '2026-04-30', []],
			'not a day' => ['2026-02-30', null, []],
			'start with a trailing newline' => ["2026-05-01\n", null, []],
			'period with a trailing newline' => [null, null, [['from' => "2026-07-01\n", 'weekdays' => [1], 'percent' => 80]]],
			'twice the same date' => [null, null, [
				['from' => '2026-07-01', 'weekdays' => [1], 'percent' => 80],
				['from' => '2026-07-01', 'weekdays' => [2], 'percent' => 80],
			]],
			'no working day' => [null, null, [['from' => '2026-07-01', 'weekdays' => [], 'percent' => 80]]],
			'day 8' => [null, null, [['from' => '2026-07-01', 'weekdays' => [8], 'percent' => 80]]],
			'0 percent' => [null, null, [['from' => '2026-07-01', 'weekdays' => [1], 'percent' => 0]]],
		];
	}

	public function testOnlyEmployeesHaveAContract(): void {
		$this->expectException(NotFoundException::class);
		$this->service->saveContract('itest-nobody', null, null, [], self::HR);
	}

	public function testOnlyHrSavesAContract(): void {
		$body = ['2024-03-01', null, [['from' => '2024-03-01', 'weekdays' => [1, 2, 3], 'percent' => 60]]];

		self::assertSame(Http::STATUS_FORBIDDEN, $this->profileController(self::MANAGER)->updateContract(self::EMPLOYEE, ...$body)->getStatus());
		self::assertSame(Http::STATUS_FORBIDDEN, $this->profileController(self::EMPLOYEE)->updateContract(self::EMPLOYEE, ...$body)->getStatus());
		self::assertSame([], $this->service->getContract(self::EMPLOYEE)['periods']);

		self::assertSame(Http::STATUS_OK, $this->profileController(self::HR)->updateContract(self::EMPLOYEE, ...$body)->getStatus());
		self::assertSame([1, 2, 3], $this->service->weekdaysOn(self::EMPLOYEE, '2026-01-01'));
	}

	public function testOnlyHrSetsACarryOverRule(): void {
		self::assertSame(Http::STATUS_FORBIDDEN, $this->profileController(self::MANAGER)->updateCarryOver(self::EMPLOYEE, 'unlimited')->getStatus());
		self::assertSame(Http::STATUS_FORBIDDEN, $this->profileController(self::EMPLOYEE)->updateCarryOver(self::EMPLOYEE, 'unlimited')->getStatus());
		self::assertNull($this->service->carryOverOverride(self::EMPLOYEE));

		$response = $this->profileController(self::HR)->updateCarryOver(self::EMPLOYEE, 'capped', 8.0, '06-30');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$rule = ['policy' => 'capped', 'cap' => 8.0, 'expiry' => '06-30', 'from' => $this->service->nextRolloverYear()];
		self::assertSame(['override' => $rule, 'company' => Server::get(ConfigService::class)->getCarryOverRule(), 'nextRollover' => $rule['from']], $response->getData());
		// on the profile for the person and their manager too
		self::assertSame($rule, Server::get(ProfileService::class)->get(self::MANAGER, self::EMPLOYEE)['carryOver']['override']);
		self::assertSame($rule, Server::get(ProfileService::class)->get(self::EMPLOYEE, self::EMPLOYEE)['carryOver']['override']);
	}

	/**
	 * @param array<string, mixed> $rule
	 */
	#[DataProvider('invalidCarryOverRules')]
	public function testInvalidCarryOverRulesAreRefused(array $rule): void {
		$this->expectException(ValidationException::class);
		$this->service->saveCarryOver(self::EMPLOYEE, $rule, self::HR);
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function invalidCarryOverRules(): array {
		return [
			'unknown policy' => [['policy' => 'sometimes']],
			'a limit without days' => [['policy' => 'capped', 'expiry' => '']],
			'negative days' => [['policy' => 'capped', 'cap' => -1, 'expiry' => '']],
			'half days' => [['policy' => 'capped', 'cap' => 2.5, 'expiry' => '']],
			'a day the year does not have' => [['policy' => 'unlimited', 'expiry' => '02-30']],
			'not MM-DD' => [['policy' => 'unlimited', 'expiry' => '3-31']],
		];
	}

	public function testCarryOverRuleChangesGoToTheHistory(): void {
		$this->service->saveCarryOver(self::EMPLOYEE, ['policy' => 'unlimited', 'expiry' => ''], self::HR);
		// The same rule again changes nothing
		$this->service->saveCarryOver(self::EMPLOYEE, ['policy' => 'unlimited', 'expiry' => ''], self::HR);
		$this->service->saveCarryOver(self::EMPLOYEE, null, self::HR);

		$history = Server::get(ProfileService::class)->get(self::HR, self::EMPLOYEE)['history'];

		// The manager set in setUp() is the oldest change
		self::assertSame(['carryover', 'carryover', 'manager'], array_column($history, 'field'));
		$unlimited = ['policy' => 'unlimited', 'cap' => null, 'expiry' => '', 'from' => $this->service->nextRolloverYear()];
		self::assertSame([$unlimited, null], [$history[0]['before'], $history[0]['after']]);
		self::assertSame([null, $unlimited], [$history[1]['before'], $history[1]['after']]);
		self::assertSame([self::HR, self::HR], [$history[0]['actor'], $history[1]['actor']]);
		self::assertNull($this->service->carryOverOverride(self::EMPLOYEE));
	}

	public function testAChangedRuleLeavesTheYearAlreadyCarriedItsRule(): void {
		$appConfig = Server::get(IAppConfig::class);
		$lastRollover = Server::get(ConfigService::class)->getLastRolloverYear();
		$year = 2040;
		try {
			// before the rollover into $year, then after it
			$appConfig->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, $year - 1);
			$this->service->saveCarryOver(self::EMPLOYEE, ['policy' => 'unlimited', 'expiry' => '06-30'], self::HR);
			$appConfig->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, $year);
			$this->service->saveCarryOver(self::EMPLOYEE, ['policy' => 'none'], self::HR);
		} finally {
			$appConfig->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, $lastRollover);
		}

		self::assertNull($this->service->ownCarryOverIn(self::EMPLOYEE, $year - 1));
		self::assertSame(['policy' => 'unlimited', 'cap' => null, 'expiry' => '06-30'], $this->service->ownCarryOverIn(self::EMPLOYEE, $year));
		self::assertSame(['policy' => 'none', 'cap' => null, 'expiry' => ''], $this->service->ownCarryOverIn(self::EMPLOYEE, $year + 1));
		self::assertSame([self::EMPLOYEE], array_values(array_intersect([self::EMPLOYEE], $this->service->withOwnCarryOverIn($year + 5))));
	}

	public function testTheProfileIsForThePersonTheirManagerAndHr(): void {
		$profiles = Server::get(ProfileService::class);
		$this->service->saveContract(self::EMPLOYEE, '2024-03-01', null, [['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80]], self::HR);

		foreach ([self::EMPLOYEE, self::MANAGER, self::HR] as $viewer) {
			self::assertSame(80, $profiles->get($viewer, self::EMPLOYEE)['contract']['periods'][0]['percent'], $viewer);
		}
		self::assertSame(self::MANAGER, $profiles->get(self::HR, self::EMPLOYEE)['manager']['uid']);

		$this->expectException(ForbiddenException::class);
		$profiles->get(self::OTHER, self::EMPLOYEE);
	}

	public function testTheProfileCountsSickDaysAndFindsTheNextLeave(): void {
		$year = Server::get(ClockService::class)->userYear();
		$requests = Server::get(RequestService::class);
		$record = fn (string $type, string $from, string $to, float $days) => $requests->create(self::HR, [
			'employeeUid' => self::EMPLOYEE, 'typeId' => $this->typeId($type), 'startDate' => $from, 'endDate' => $to,
			'workingDays' => $days, 'replacementUid' => self::OTHER,
		]);
		// Started last year, so it counts there
		$record('sick', ($year - 1) . '-12-30', $year . '-01-02', 2);
		$record('sick', $year . '-01-05', $year . '-01-06', 2);
		$record('annual', ($year + 1) . '-03-01', ($year + 1) . '-03-05', 5);
		$next = $record('annual', ($year + 1) . '-02-01', ($year + 1) . '-02-02', 2);

		$profile = Server::get(ProfileService::class)->get(self::MANAGER, self::EMPLOYEE);

		self::assertSame(['year' => $year, 'days' => 2.0, 'times' => 1], $profile['sick']);
		self::assertSame($next->getId(), $profile['nextLeave']['id']);
	}

	public function testAnUnknownAccountIsRefusedLikeSomeoneElsesProfile(): void {
		$someoneElses = $this->profileController(self::OTHER)->show(self::EMPLOYEE);
		$unknown = $this->profileController(self::OTHER)->show('itest-contract-nobody');

		self::assertSame(Http::STATUS_FORBIDDEN, $someoneElses->getStatus());
		self::assertSame([$someoneElses->getStatus(), $someoneElses->getData()], [$unknown->getStatus(), $unknown->getData()]);
		// HR may open every profile, so HR is told when there is none
		self::assertSame(Http::STATUS_NOT_FOUND, $this->profileController(self::HR)->show('itest-contract-nobody')->getStatus());
	}

	public function testConfidentialLeaveIsOnTheProfileForHrOnly(): void {
		$year = Server::get(ClockService::class)->userYear();
		$types = Server::get(LeaveTypeMapper::class);
		$confidential = new LeaveType();
		$confidential->setKey(self::CONFIDENTIAL_KEY);
		$confidential->setLabel('itest confidential');
		$confidential->setHrOnly(true);
		$confidential->setEmployeeRequestable(false);
		$confidential->setRequiresApproval(false);
		$confidential = $types->insert($confidential);
		$requests = Server::get(RequestService::class);
		$record = fn (int $typeId, string $from, string $to) => $requests->create(self::HR, [
			'employeeUid' => self::EMPLOYEE, 'typeId' => $typeId, 'startDate' => $from, 'endDate' => $to, 'workingDays' => 2,
		]);
		$record($this->typeId('sick'), $year . '-01-05', $year . '-01-06');
		$next = $record($confidential->getId(), ($year + 1) . '-02-01', ($year + 1) . '-02-02');

		$sick = $types->find($this->typeId('sick'));
		$sick->setHrOnly(true);
		$types->update($sick);
		try {
			$profiles = Server::get(ProfileService::class);
			$seen = [];
			foreach ([self::HR, self::MANAGER, self::EMPLOYEE] as $viewer) {
				$profile = $profiles->get($viewer, self::EMPLOYEE);
				$seen[$viewer] = [$profile['sick'], $profile['nextLeave']['id'] ?? null];
			}
		} finally {
			$sick->setHrOnly(false);
			$types->update($sick);
		}

		self::assertSame([
			self::HR => [['year' => $year, 'days' => 2.0, 'times' => 1], $next->getId()],
			self::MANAGER => [null, null],
			self::EMPLOYEE => [null, null],
		], $seen);
	}

	public function testTheHistoryShowsChangesToHrAndThePersonOnly(): void {
		$this->service->saveContract(self::EMPLOYEE, null, null, [['from' => '2026-07-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80]], self::HR);
		// The same contract again changes nothing
		$this->service->saveContract(self::EMPLOYEE, null, null, [['from' => '2026-07-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80]], self::HR);
		$this->configController(self::EMPLOYEE)->updatePersonal(['holiday_country' => 'zz', 'holiday_region' => 't1']);

		$profiles = Server::get(ProfileService::class);
		$history = $profiles->get(self::HR, self::EMPLOYEE)['history'];
		// The manager set in setUp() is the oldest change
		self::assertSame(['region', 'contract', 'manager'], array_column($history, 'field'));
		self::assertSame(['', 'ZZ-T1'], [$history[0]['before'], $history[0]['after']]);
		self::assertSame(self::EMPLOYEE, $history[0]['actor']);
		self::assertSame([], $history[1]['before']['periods']);
		self::assertSame(80, $history[1]['after']['periods'][0]['percent']);
		self::assertSame(self::HR, $history[1]['actor']);

		self::assertCount(3, $profiles->get(self::EMPLOYEE, self::EMPLOYEE)['history']);
		self::assertNull($profiles->get(self::MANAGER, self::EMPLOYEE)['history']);
	}

	public function testAnInvalidRegionStoresNoCountryEither(): void {
		$response = $this->configController(self::EMPLOYEE)->updatePersonal(['holiday_country' => 'zz', 'holiday_region' => 'toolong']);
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());

		try {
			$this->service->saveRegion(self::EMPLOYEE, 'ZY-TOOLONG', self::HR);
			self::fail('The region code was accepted');
		} catch (ValidationException) {
		}

		self::assertSame(['holiday_country' => '', 'holiday_region' => ''], Server::get(ConfigService::class)->getPersonalConfig(self::EMPLOYEE));
		self::assertSame(['manager'], array_column($this->service->history(self::EMPLOYEE), 'field'));
	}

	public function testPeopleNoLongerSetTheirOwnWeekdays(): void {
		$this->configController(self::EMPLOYEE)->updatePersonal(['work_weekdays' => '1']);

		self::assertSame(ConfigService::DEFAULT_WORK_WEEKDAYS, Server::get(PersonalDefaultsService::class)->resolve(self::EMPLOYEE)['workWeekdays']);
	}

	public function testDeletingTheUserRemovesTheirContract(): void {
		$this->service->saveContract(self::EMPLOYEE, '2024-03-01', null, [['from' => '2024-03-01', 'weekdays' => [1, 2, 3], 'percent' => 60]], self::HR);

		Server::get(IUserManager::class)->get(self::EMPLOYEE)->delete();

		self::assertSame([], Server::get(ContractPeriodMapper::class)->findForEmployee(self::EMPLOYEE));
		self::assertSame([], $this->service->history(self::EMPLOYEE));
		self::assertNull($this->service->getContract(self::EMPLOYEE)['start']);
	}

	private function typeId(string $key): int {
		foreach (Server::get(LeaveTypeMapper::class)->findAll() as $type) {
			if ($type->getKey() === $key) {
				return $type->getId();
			}
		}
		self::fail('No leave type ' . $key);
	}

	private function profileController(string $uid): ProfileController {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
		return new ProfileController('absence', Server::get(IRequest::class), $uid, Server::get(ProfileService::class), $this->service,
			Server::get(PermissionService::class), Server::get(LoggerInterface::class), Server::get(IFactory::class)->get('absence'), Server::get(PresenceService::class));
	}

	private function configController(string $uid): ConfigController {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
		return new ConfigController('absence', Server::get(IRequest::class), $uid, Server::get(ConfigService::class),
			Server::get(PersonalDefaultsService::class), $this->service, Server::get(SessionService::class), Server::get(IFactory::class)->get('absence'), Server::get(LoggerInterface::class), Server::get(PresenceService::class));
	}
}
