<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OC\AppFramework\DependencyInjection\DIContainer;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\CarryOverRuleMapper;
use OCA\Absence\Db\Entitlement;
use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Db\EntitlementEventMapper;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\ActivityPublisher;
use OCA\Absence\Service\AuditLog;
use OCA\Absence\Service\BalanceService;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\EntitlementService;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\VacationHistory;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The year rollover and the carry-over expiry (§6.2) on a real database:
 * 2031 rolls over into 2032, and carry-over expires on 2032-03-31.
 */
class CarryOverTest extends TestCase {
	private const GROUP = 'itest-carry-employees';
	private const WITH_ROW = 'itest-carry-row';
	private const ON_DEFAULT = 'itest-carry-default';
	private const HR = 'itest-carry-hr';

	/** @var array<string,mixed> */
	private array $snapshot = [];
	private int $lastRollover = 0;
	private int $annual = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->snapshot = Server::get(ConfigService::class)->getAdminConfig();
		$this->lastRollover = Server::get(ConfigService::class)->getLastRolloverYear();
		$group = Server::get(IGroupManager::class)->createGroup(self::GROUP);
		foreach ([self::WITH_ROW, self::ON_DEFAULT] as $uid) {
			$group->addUser(Server::get(IUserManager::class)->createUser($uid, 'itest-' . bin2hex(random_bytes(8))));
		}
		$appConfig = Server::get(IAppConfig::class);
		// Only the two test employees are rolled over, whatever else the instance holds.
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, self::GROUP);
		$appConfig->setValueFloat(ConfigService::APP_ID, ConfigLexicon::KEY_DEFAULT_ENTITLEMENT, 28.0);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_CARRYOVER_POLICY, ConfigService::CARRYOVER_CAPPED);
		$appConfig->setValueFloat(ConfigService::APP_ID, ConfigLexicon::KEY_CARRYOVER_CAP, 5.0);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_CARRYOVER_EXPIRY, '03-31');
		foreach (Server::get(LeaveTypeMapper::class)->findAll() as $type) {
			if ($type->getKey() === 'annual') {
				$this->annual = (int)$type->getId();
			}
		}
	}

	protected function tearDown(): void {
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
		$appConfig->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, $this->lastRollover);
		$db = Server::get(IDBConnection::class);
		foreach (['absence_requests', 'absence_entitlements', 'absence_ent_events', 'absence_carryover', 'absence_emp_history'] as $table) {
			foreach ([self::WITH_ROW, self::ON_DEFAULT] as $uid) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($uid)))->executeStatement();
			}
		}
		foreach ([self::WITH_ROW, self::ON_DEFAULT] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		Server::get(IGroupManager::class)->get(self::GROUP)?->delete();
		parent::tearDown();
	}

	/** The service as the background job runs it on the given day. */
	private function service(string $today = '2032-01-01'): EntitlementService {
		$clock = $this->createMock(ClockService::class);
		$clock->method('serverToday')->willReturn($today);
		$clock->method('serverYear')->willReturn((int)substr($today, 0, 4));
		$clock->method('now')->willReturnCallback(static fn (): \DateTime => new \DateTime('now', new \DateTimeZone('UTC')));
		$config = Server::get(ConfigService::class);
		$l = Server::get(IFactory::class)->get(ConfigService::APP_ID);
		return new EntitlementService(
			Server::get(EntitlementMapper::class),
			Server::get(EntitlementEventMapper::class),
			Server::get(LeaveRequestMapper::class),
			Server::get(LeaveTypeMapper::class),
			$this->fresh(BalanceService::class),
			$config,
			$clock,
			Server::get(ActivityPublisher::class),
			// a fresh one: the shared instance remembers the employees group
			new EmployeeDirectory(Server::get(IUserManager::class), Server::get(IGroupManager::class), $config, Server::get(LoggerInterface::class)),
			new EntitlementValidator($l),
			Server::get(IDBConnection::class),
			$l,
			Server::get(LoggerInterface::class),
			Server::get(AuditLog::class),
			$this->fresh(EmployeeService::class),
		);
	}

	/**
	 * A service without what an earlier test left in the shared instances' caches,
	 * such as the employees group or the contracts.
	 *
	 * @template T
	 * @param class-string<T> $class
	 * @return T
	 */
	private function fresh(string $class): object {
		// A new container registers itself as the app's: put the app's own back
		$server = \OC::$server;
		$registered = $server->getRegisteredAppContainer('absence');
		$service = (new DIContainer('absence'))->get($class);
		$server->registerAppContainer('absence', $registered);
		return $service;
	}

	private function leave(string $uid, string $status, string $start, float $days, ?string $end = null): void {
		$request = new LeaveRequest();
		$request->setEmployeeUid($uid);
		$request->setTypeId($this->annual);
		$request->setStartDate($start);
		$request->setEndDate($end ?? $start);
		$request->setWorkingDays($days);
		$request->setStatus($status);
		$request->setCreatedAt(new \DateTime('2031-01-01 09:00:00'));
		$request->setUpdatedAt(new \DateTime('2031-01-01 09:00:00'));
		Server::get(LeaveRequestMapper::class)->insert($request);
	}

	private function entitlement(string $uid, int $year, float $base, float $carry = 0.0): Entitlement {
		$ent = new Entitlement();
		$ent->setEmployeeUid($uid);
		$ent->setYear($year);
		$ent->setTypeId($this->annual);
		$ent->setBaseDays($base);
		$ent->setCarryOverDays($carry);
		$ent->setManualAdjustment(0.0);
		$ent->setCreatedAt(new \DateTime('2031-01-01 09:00:00'));
		$ent->setUpdatedAt(new \DateTime('2031-01-01 09:00:00'));
		return Server::get(EntitlementMapper::class)->insert($ent);
	}

	private function contract(string $uid, ?string $start, ?string $end): void {
		$this->fresh(EmployeeService::class)->saveContract($uid, $start, $end, [], self::HR);
	}

	/**
	 * HR gives someone a carry-over rule of their own, or takes it back with
	 * null, after the rollover job last ran for $lastRollover: by default the
	 * rule starts with the rollover into 2031, so it covers the one into 2032.
	 *
	 * @param ?array<string,mixed> $rule
	 */
	private function ownRule(string $uid, ?array $rule, int $lastRollover = 2030): void {
		Server::get(IAppConfig::class)->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, $lastRollover);
		$this->fresh(EmployeeService::class)->saveCarryOver($uid, $rule, self::HR);
	}

	private function annualEntitlement(string $uid, int $year): ?float {
		foreach ($this->fresh(BalanceService::class)->getBalance($uid, $year)['balances'] as $row) {
			if ($row['typeId'] === $this->annual) {
				return $row['entitlement'];
			}
		}
		return null;
	}

	private function stored(string $uid, int $year): Entitlement {
		return Server::get(EntitlementMapper::class)->findFor($uid, $year, $this->annual);
	}

	/**
	 * @return list<array{string,string,float,float,?string}> actor, field, old, new, note
	 */
	private function history(Entitlement $ent): array {
		return array_map(
			static fn (EntitlementEvent $e): array => [$e->getActorUid(), $e->getField(), $e->getOldValue(), $e->getNewValue(), $e->getNote()],
			Server::get(EntitlementEventMapper::class)->findForEntitlement((int)$ent->getId()),
		);
	}

	/**
	 * The annual row of someone's year, from one person's balance and from the
	 * batch every report uses, which must agree.
	 *
	 * @return array{float, float, ?float} used, pending, available
	 */
	private function annualYear(string $uid, int $year): array {
		$rows = [];
		foreach ([
			$this->fresh(BalanceService::class)->getBalance($uid, $year)['balances'],
			$this->fresh(BalanceService::class)->getBalancesForEmployees([$uid], $year)[$uid],
		] as $balances) {
			foreach ($balances as $row) {
				if ($row['typeId'] === $this->annual) {
					$rows[] = [$row['used'], $row['pending'], $row['available']];
				}
			}
		}
		self::assertCount(2, $rows);
		self::assertSame($rows[0], $rows[1], 'both paths count the same');
		return $rows[0];
	}

	public function testLeaveOverNewYearTakesTheRestFromTheNextYear(): void {
		$this->entitlement(self::WITH_ROW, 2031, 28.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2031-06-02', 20.0);
		// 10 days with 8 left in 2031
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2031-12-22', 10.0, '2032-01-09');
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_PENDING, '2032-12-20', 6.0, '2033-01-02');

		self::assertSame([28.0, 0.0, 0.0], $this->annualYear(self::WITH_ROW, 2031));
		// 2032 on the default of 28: 2 moved in, and the pending leave over the next New Year fits in what is left
		self::assertSame([2.0, 6.0, 20.0], $this->annualYear(self::WITH_ROW, 2032));
	}

	public function testLeaveOverNewYearStaysInItsYearWhileTheDaysLast(): void {
		$this->entitlement(self::WITH_ROW, 2031, 20.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2031-12-22', 10.0, '2032-01-09');

		self::assertSame([10.0, 0.0, 10.0], $this->annualYear(self::WITH_ROW, 2031));
		self::assertSame([0.0, 0.0, 28.0], $this->annualYear(self::WITH_ROW, 2032));
		$this->service()->rollover(2031);
		// what 2031 kept is carried over, up to the cap
		self::assertSame(5.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testDaysMovedIntoTheYearUseTheCarryOverBeforeItExpires(): void {
		$this->entitlement(self::WITH_ROW, 2031, 28.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2031-06-02', 26.0);
		// 2 days left in 2031, so 4 come from 2032
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2031-12-29', 6.0, '2032-01-09');
		$this->entitlement(self::WITH_ROW, 2032, 28.0, 5.0);

		self::assertSame(1, $this->service('2032-04-10')->expireCarryOver(2032));
		self::assertSame(4.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testCarryOverUsedBeforeTheExpiryDateIsKept(): void {
		$this->entitlement(self::WITH_ROW, 2032, 28.0, 5.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2032-02-09', 5.0);

		self::assertSame(0, $this->service('2032-04-10')->expireCarryOver(2032));

		$ent = $this->stored(self::WITH_ROW, 2032);
		self::assertSame(5.0, $ent->getCarryOverDays());
		self::assertSame([], $this->history($ent));
	}

	public function testOnlyTheUnusedCarryOverExpiresAndOnlyOnce(): void {
		$this->entitlement(self::WITH_ROW, 2032, 28.0, 5.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2032-03-31', 2.0);
		// neither leave that is not approved yet nor leave after the date uses carry-over
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_PENDING, '2032-03-01', 1.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2032-04-01', 3.0);

		self::assertSame(1, $this->service('2032-04-10')->expireCarryOver(2032));
		self::assertSame(0, $this->service('2032-04-11')->expireCarryOver(2032));

		$ent = $this->stored(self::WITH_ROW, 2032);
		self::assertSame(2.0, $ent->getCarryOverDays());
		self::assertSame(
			[[EntitlementEvent::ACTOR_SYSTEM, EntitlementEvent::FIELD_CARRY_OVER_DAYS, 5.0, 2.0, 'Carry-over expired']],
			$this->history($ent),
		);
	}

	public function testTheVacationHistoryShowsWhatExpiredAndTheAdjustmentNotesToHrOnly(): void {
		$this->entitlement(self::WITH_ROW, 2032, 28.0, 5.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2032-03-31', 2.0);
		$this->service('2032-04-10')->expireCarryOver(2032);
		$this->service()->setForEmployee(self::HR, self::WITH_ROW, 2032, $this->annual, ['adjustmentDelta' => 2.0, 'adjustmentNote' => 'Company week']);

		$history = fn (bool $hr): array => array_values(array_filter(
			$this->vacationHistory($hr)->forEmployee('viewer', self::WITH_ROW),
			static fn (array $year): bool => $year['year'] === 2032,
		))[0];
		$year = $history(true);
		self::assertSame([28.0, 5.0, 3.0, 2.0, 2.0, 30.0], [$year['baseDays'], $year['carriedIn'], $year['expired'], $year['adjustment'], $year['used'], $year['left']]);
		self::assertSame([[2.0, 'Company week']], array_map(static fn (array $a): array => [$a['days'], $a['note']], $year['adjustments']));

		// the person and their manager see the figures, not why
		self::assertSame([[2.0, null]], array_map(static fn (array $a): array => [$a['days'], $a['note']], $history(false)['adjustments']));
	}

	public function testTheVacationHistoryLeavesOutTheYearsWithoutVacationDays(): void {
		$this->entitlement(self::WITH_ROW, 2033, 30.0);
		// leave in a year HR set no days for: the balance falls back, the history leaves it out
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2031-06-01', 3.0);
		// days set to 0 for a year without clean figures, carry-over included
		$this->entitlement(self::WITH_ROW, 2032, 0.0, 5.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2032-06-01', 3.0);

		$years = array_column($this->vacationHistory(true)->forEmployee('viewer', self::WITH_ROW), 'year');

		self::assertContains(2033, $years);
		self::assertNotContains(2031, $years);
		self::assertNotContains(2032, $years);
	}

	public function testTheVacationHistoryShowsTheCurrentYearOnTheDefault(): void {
		$current = $this->fresh(BalanceService::class)->currentYear();

		$years = $this->vacationHistory(true)->forEmployee('viewer', self::ON_DEFAULT);

		self::assertSame([[$current, 28.0]], array_map(static fn (array $year): array => [$year['year'], $year['baseDays']], $years));
	}

	public function testTheVacationHistoryLeavesOutTheYearsOutsideTheContract(): void {
		$this->contract(self::WITH_ROW, '2032-07-14', '2033-06-30');
		$this->entitlement(self::WITH_ROW, 2031, 28.0);
		$this->entitlement(self::WITH_ROW, 2032, 30.0);
		$this->entitlement(self::WITH_ROW, 2033, 30.0);
		$this->entitlement(self::WITH_ROW, 2034, 30.0);

		$years = array_column($this->vacationHistory(true)->forEmployee('viewer', self::WITH_ROW), 'year');

		self::assertSame([2033, 2032], $years);
	}

	private function vacationHistory(bool $hr): VacationHistory {
		$permission = $this->createMock(PermissionService::class);
		$permission->method('canViewBalanceOf')->willReturn(true);
		$permission->method('isHr')->willReturn($hr);
		return new VacationHistory($this->fresh(BalanceService::class), Server::get(EntitlementEventMapper::class), $permission, Server::get(IFactory::class)->get(ConfigService::APP_ID));
	}

	public function testRolloverCoversEmployeesOnTheDefaultEntitlement(): void {
		// no row in 2031: 28 days by default, 25 taken
		$this->leave(self::ON_DEFAULT, LeaveRequest::STATUS_APPROVED, '2031-06-02', 25.0);
		// a row in 2031: 20 days, none taken, capped at 5
		$this->entitlement(self::WITH_ROW, 2031, 20.0);

		self::assertSame(['affected' => 2, 'skipped' => 0, 'failed' => 0], $this->service()->rollover(2031));

		$onDefault = $this->stored(self::ON_DEFAULT, 2032);
		self::assertSame([28.0, 3.0], [$onDefault->getBaseDays(), $onDefault->getCarryOverDays()]);
		self::assertSame(
			[[EntitlementEvent::ACTOR_SYSTEM, EntitlementEvent::FIELD_CARRY_OVER_DAYS, 0.0, 3.0, 'Year rollover']],
			$this->history($onDefault),
		);
		$withRow = $this->stored(self::WITH_ROW, 2032);
		self::assertSame([20.0, 5.0], [$withRow->getBaseDays(), $withRow->getCarryOverDays()]);
	}

	public function testRunningTheRolloverAgainRecomputesWhatItWrote(): void {
		$this->entitlement(self::WITH_ROW, 2031, 20.0);
		$this->service()->rollover(2031);
		// December leave approved after the first run
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2031-12-15', 18.0);

		$this->service()->rollover(2031);

		self::assertSame(2.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testRolloverLeavesACarryOverSetByHrAlone(): void {
		$this->entitlement(self::WITH_ROW, 2031, 20.0);
		$this->service()->setForEmployee(self::HR, self::WITH_ROW, 2032, $this->annual, ['carryOverDays' => 1.0]);

		$result = $this->service()->rollover(2031);

		self::assertSame(1, $result['skipped']);
		self::assertSame(1.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testRolloverLeavesAnImportedCarryOverAlone(): void {
		$this->entitlement(self::WITH_ROW, 2031, 20.0);
		// the occ import records its changes without an actor
		$this->service()->setForEmployee(null, self::WITH_ROW, 2032, $this->annual, ['carryOverDays' => 1.0]);

		$result = $this->service()->rollover(2031);

		self::assertSame(1, $result['skipped']);
		self::assertSame(1.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testNothingIsCarriedOverFromAYearBeforeTheStartDate(): void {
		$this->contract(self::ON_DEFAULT, '2032-05-01', null);
		// a stored row for the year before the start, as a frozen default leaves it
		$this->contract(self::WITH_ROW, '2032-03-01', null);
		$this->entitlement(self::WITH_ROW, 2031, 28.0);

		self::assertSame(['affected' => 2, 'skipped' => 0, 'failed' => 0], $this->service()->rollover(2031));

		$onDefault = $this->stored(self::ON_DEFAULT, 2032);
		self::assertSame([28.0, 0.0], [$onDefault->getBaseDays(), $onDefault->getCarryOverDays()]);
		self::assertSame(0.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
		self::assertSame(28.0, $this->stored(self::WITH_ROW, 2031)->getBaseDays());
		self::assertSame(0.0, $this->annualEntitlement(self::ON_DEFAULT, 2031));
	}

	public function testNobodyIsRolledOverIntoAYearAfterTheEndDate(): void {
		$this->contract(self::ON_DEFAULT, null, '2031-12-31');
		$this->contract(self::WITH_ROW, null, '2031-06-30');
		$this->entitlement(self::WITH_ROW, 2031, 20.0);

		self::assertSame(['affected' => 0, 'skipped' => 0, 'failed' => 0], $this->service()->rollover(2031));

		self::assertSame([], Server::get(EntitlementMapper::class)->findForEmployee(self::ON_DEFAULT, 2032));
		self::assertSame([], Server::get(EntitlementMapper::class)->findForEmployee(self::WITH_ROW, 2032));
		self::assertSame(0.0, $this->annualEntitlement(self::ON_DEFAULT, 2032));
		self::assertSame(28.0, $this->annualEntitlement(self::ON_DEFAULT, 2031));
	}

	/**
	 * 20 days left of 2031; the company carries up to 5 of them.
	 *
	 * @param ?array<string,mixed> $rule
	 */
	#[DataProvider('ownRules')]
	public function testTheRolloverFollowsARuleOfTheirOwn(?array $rule, float $carried): void {
		$this->entitlement(self::WITH_ROW, 2031, 20.0);
		$this->entitlement(self::ON_DEFAULT, 2031, 20.0);
		$this->ownRule(self::WITH_ROW, $rule);

		self::assertSame(['affected' => 2, 'skipped' => 0, 'failed' => 0], $this->service()->rollover(2031));

		self::assertSame($carried, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
		// everybody else keeps the company setting
		self::assertSame(5.0, $this->stored(self::ON_DEFAULT, 2032)->getCarryOverDays());
	}

	/**
	 * @return array<string, array{?array<string,mixed>, float}>
	 */
	public static function ownRules(): array {
		return [
			'none' => [['policy' => 'none'], 0.0],
			'up to a limit of their own' => [['policy' => 'capped', 'cap' => 8, 'expiry' => '06-30'], 8.0],
			'up to a limit above what is left' => [['policy' => 'capped', 'cap' => 25, 'expiry' => ''], 20.0],
			'unlimited' => [['policy' => 'unlimited', 'expiry' => ''], 20.0],
			'the company setting' => [null, 5.0],
		];
	}

	public function testARuleSetAfterTheRolloverDoesNotRedoIt(): void {
		$this->entitlement(self::WITH_ROW, 2031, 20.0);
		// the job already carried into 2032: the rule starts with the rollover into 2033
		$this->ownRule(self::WITH_ROW, ['policy' => 'unlimited', 'expiry' => ''], 2032);

		// as occ absence:rollover 2031 recomputes it
		$this->service()->rollover(2031);

		self::assertSame(5.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	/** 2031 had no days yet when the job carried into 2032, as before an import. */
	private function rolledOverWithoutDays(): void {
		$this->entitlement(self::WITH_ROW, 2031, 0.0);
		$this->service()->rollover(2031);
		Server::get(IAppConfig::class)->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, 2032);
	}

	public function testDaysGivenToLastYearAreCarriedIntoThisYear(): void {
		$this->rolledOverWithoutDays();
		self::assertSame(0.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());

		$this->service('2032-02-01')->setForEmployee(self::HR, self::WITH_ROW, 2031, $this->annual, ['baseDays' => 20.0]);

		$carried = $this->stored(self::WITH_ROW, 2032);
		// capped at the company's 5
		self::assertSame(5.0, $carried->getCarryOverDays());
		self::assertSame(
			[EntitlementEvent::ACTOR_SYSTEM, EntitlementEvent::FIELD_CARRY_OVER_DAYS, 0.0, 5.0, 'Carry-over recalculated'],
			$this->history($carried)[0] ?? null,
		);
	}

	public function testLastYearIsNotFollowedBeforeTheJobCarriedIntoThisYear(): void {
		$this->entitlement(self::WITH_ROW, 2031, 0.0);
		$this->entitlement(self::WITH_ROW, 2032, 28.0);
		Server::get(IAppConfig::class)->setValueInt(ConfigService::APP_ID, ConfigLexicon::KEY_LAST_ROLLOVER_YEAR, 2031);

		$this->service('2032-01-01')->setForEmployee(self::HR, self::WITH_ROW, 2031, $this->annual, ['baseDays' => 20.0]);

		self::assertSame(0.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testACarryOverSetByHandIsNotRecalculated(): void {
		$this->rolledOverWithoutDays();
		$this->service('2032-02-01')->setForEmployee(self::HR, self::WITH_ROW, 2032, $this->annual, ['carryOverDays' => 1.0]);

		$this->service('2032-02-01')->setForEmployee(self::HR, self::WITH_ROW, 2031, $this->annual, ['baseDays' => 20.0]);

		self::assertSame(1.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testWhatExpiredStaysExpiredWhenLastYearChanges(): void {
		$this->rolledOverWithoutDays();
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2032-02-02', 2.0);

		// after the company's 31 March: only the 2 days taken by then are kept
		$this->service('2032-04-10')->setForEmployee(self::HR, self::WITH_ROW, 2031, $this->annual, ['baseDays' => 20.0]);

		self::assertSame(2.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testOlderYearsAreNotFollowed(): void {
		$this->rolledOverWithoutDays();
		$this->entitlement(self::WITH_ROW, 2030, 0.0);

		$this->service('2032-02-01')->setForEmployee(self::HR, self::WITH_ROW, 2030, $this->annual, ['baseDays' => 20.0]);

		self::assertSame(0.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testTakingTheRuleBackFollowsTheCompanySettingAgain(): void {
		$this->entitlement(self::WITH_ROW, 2031, 20.0);
		$this->ownRule(self::WITH_ROW, ['policy' => 'unlimited', 'expiry' => '06-30']);
		$this->ownRule(self::WITH_ROW, null);

		$this->service()->rollover(2031);

		self::assertSame(5.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
		// never applied: nothing is left to keep
		self::assertSame([], Server::get(CarryOverRuleMapper::class)->findForEmployee(self::WITH_ROW));
	}

	public function testCarryOverExpiresOnTheDateOfTheirOwnRule(): void {
		$this->ownRule(self::WITH_ROW, ['policy' => 'capped', 'cap' => 5, 'expiry' => '06-30']);
		$this->entitlement(self::WITH_ROW, 2032, 28.0, 5.0);
		$this->entitlement(self::ON_DEFAULT, 2032, 28.0, 5.0);
		$this->leave(self::WITH_ROW, LeaveRequest::STATUS_APPROVED, '2032-05-04', 2.0);

		// the company's 31 March has passed, their 30 June has not
		self::assertSame(1, $this->service('2032-04-10')->expireCarryOver(2032));
		self::assertSame(0.0, $this->stored(self::ON_DEFAULT, 2032)->getCarryOverDays());
		self::assertSame(5.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());

		// leave by their own date uses the carry-over up
		self::assertSame(1, $this->service('2032-06-30')->expireCarryOver(2032));
		self::assertSame(2.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testCarryOverOfTheirOwnRuleWithoutADateNeverExpires(): void {
		$this->ownRule(self::WITH_ROW, ['policy' => 'unlimited', 'expiry' => '']);
		$this->entitlement(self::WITH_ROW, 2032, 28.0, 5.0);

		self::assertSame(0, $this->service('2032-12-31')->expireCarryOver(2032));
		self::assertSame(5.0, $this->stored(self::WITH_ROW, 2032)->getCarryOverDays());
	}

	public function testTheBalanceSaysWhenTheirOwnCarryOverExpires(): void {
		$this->ownRule(self::WITH_ROW, ['policy' => 'capped', 'cap' => 5, 'expiry' => '06-30']);
		$this->entitlement(self::WITH_ROW, 2032, 28.0, 5.0);
		$this->entitlement(self::ON_DEFAULT, 2032, 28.0, 5.0);

		$clock = $this->createMock(ClockService::class);
		$clock->method('serverToday')->willReturn('2032-03-10');
		$clock->method('serverYear')->willReturn(2032);
		$clock->method('userYear')->willReturn(2032);
		$balances = new BalanceService(
			Server::get(LeaveRequestMapper::class),
			Server::get(EntitlementMapper::class),
			Server::get(LeaveTypeMapper::class),
			Server::get(ConfigService::class),
			$clock,
			$this->fresh(EmployeeService::class),
			Server::get(HolidayService::class),
			Server::get(IFactory::class)->get(ConfigService::APP_ID),
		);

		$rows = $balances->getBalancesForEmployees([self::WITH_ROW, self::ON_DEFAULT], 2032);

		$expiring = [];
		foreach ($rows as $uid => $balance) {
			foreach ($balance as $row) {
				if ($row['typeId'] === $this->annual) {
					$expiring[$uid] = $row['carryOverExpiryDate'];
				}
			}
		}
		self::assertSame([self::WITH_ROW => '2032-06-30', self::ON_DEFAULT => '2032-03-31'], $expiring);
	}
}
