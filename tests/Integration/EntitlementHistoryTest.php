<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\Entitlement;
use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Db\EntitlementEventMapper;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\ValidationException;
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
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Entitlement edits on a real database (§6.1): what the history records for a
 * bulk change, and what happens when two writes meet.
 */
class EntitlementHistoryTest extends TestCase {
	private const GROUP = 'itest-enthist-team';
	private const ANA = 'itest-enthist-ana';
	private const BEN = 'itest-enthist-ben';
	private const HR = 'itest-enthist-hr';
	private const YEAR = 2033;

	private string $employeesGroup = '';
	private int $annual = 0;

	protected function setUp(): void {
		parent::setUp();
		$group = Server::get(IGroupManager::class)->createGroup(self::GROUP);
		foreach ([self::ANA, self::BEN] as $uid) {
			$group->addUser(Server::get(IUserManager::class)->createUser($uid, 'itest-' . bin2hex(random_bytes(8))));
		}
		$this->employeesGroup = Server::get(ConfigService::class)->getEmployeesGroup();
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, '');
		foreach (Server::get(LeaveTypeMapper::class)->findAll() as $type) {
			if ($type->getKey() === 'annual') {
				$this->annual = (int)$type->getId();
			}
		}
	}

	protected function tearDown(): void {
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, $this->employeesGroup);
		$db = Server::get(IDBConnection::class);
		foreach (['absence_entitlements', 'absence_ent_events'] as $table) {
			foreach ([self::ANA, self::BEN] as $uid) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($uid)))->executeStatement();
			}
		}
		foreach ([self::ANA, self::BEN] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		Server::get(IGroupManager::class)->get(self::GROUP)?->delete();
		parent::tearDown();
	}

	private function balances(EntitlementMapper $mapper): BalanceService {
		return new BalanceService(
			Server::get(LeaveRequestMapper::class),
			$mapper,
			Server::get(LeaveTypeMapper::class),
			Server::get(ConfigService::class),
			Server::get(ClockService::class),
			Server::get(EmployeeService::class),
			Server::get(HolidayService::class),
			Server::get(IFactory::class)->get(ConfigService::APP_ID),
		);
	}

	/** The real service, on the given mapper when a test stands in for a second writer. */
	private function service(?EntitlementMapper $mapper = null): EntitlementService {
		$mapper ??= Server::get(EntitlementMapper::class);
		$config = Server::get(ConfigService::class);
		$l = Server::get(IFactory::class)->get(ConfigService::APP_ID);
		return new EntitlementService(
			$mapper,
			Server::get(EntitlementEventMapper::class),
			Server::get(LeaveRequestMapper::class),
			Server::get(LeaveTypeMapper::class),
			$this->balances($mapper),
			$config,
			Server::get(ClockService::class),
			Server::get(ActivityPublisher::class),
			// a fresh one: the shared instance remembers the employees group
			new EmployeeDirectory(Server::get(IUserManager::class), Server::get(IGroupManager::class), $config, Server::get(LoggerInterface::class)),
			new EntitlementValidator($l),
			Server::get(IDBConnection::class),
			$l,
			Server::get(LoggerInterface::class),
			Server::get(AuditLog::class),
			Server::get(EmployeeService::class),
		);
	}

	private function entitlement(string $uid, float $base): Entitlement {
		$ent = new Entitlement();
		$ent->setEmployeeUid($uid);
		$ent->setYear(self::YEAR);
		$ent->setTypeId($this->annual);
		$ent->setBaseDays($base);
		$ent->setCarryOverDays(0.0);
		$ent->setManualAdjustment(0.0);
		$ent->setCreatedAt(new \DateTime('2033-01-01 09:00:00'));
		$ent->setUpdatedAt(new \DateTime('2033-01-01 09:00:00'));
		return Server::get(EntitlementMapper::class)->insert($ent);
	}

	private function stored(string $uid, int $year = self::YEAR): Entitlement {
		return Server::get(EntitlementMapper::class)->findFor($uid, $year, $this->annual);
	}

	/**
	 * @return list<array{string,string,float,float}> actor, field, old, new
	 */
	private function history(string $uid): array {
		return array_map(
			static fn (EntitlementEvent $e): array => [$e->getActorUid(), $e->getField(), $e->getOldValue(), $e->getNewValue()],
			Server::get(EntitlementEventMapper::class)->findForEmployee($uid),
		);
	}

	public function testABulkChangeIsRecordedInEachHistoryWithItsActor(): void {
		$this->entitlement(self::ANA, 20.0);
		// Ben has no row yet and lives on the default
		$default = Server::get(ConfigService::class)->getDefaultEntitlement();

		self::assertSame(['affected' => 2, 'ownSkipped' => false], $this->service()->bulkSet(self::HR, self::YEAR, $this->annual, $default + 2.0, self::GROUP));

		self::assertSame($default + 2.0, $this->stored(self::BEN)->getBaseDays());
		self::assertSame([[self::HR, EntitlementEvent::FIELD_BASE_DAYS, 20.0, $default + 2.0]], $this->history(self::ANA));
		self::assertSame([[self::HR, EntitlementEvent::FIELD_BASE_DAYS, $default, $default + 2.0]], $this->history(self::BEN));
	}

	public function testABulkChangeThatFailsPartWayChangesNobody(): void {
		$this->entitlement(self::ANA, 20.0);
		$this->entitlement(self::BEN, 20.0);
		$failsOnTheSecondRow = new class(Server::get(IDBConnection::class)) extends EntitlementMapper {
			private int $updates = 0;

			#[\Override]
			public function update(Entity $entity): Entity {
				if (++$this->updates === 2) {
					throw new \RuntimeException('database is away');
				}
				return parent::update($entity);
			}
		};

		try {
			$this->service($failsOnTheSecondRow)->bulkSet(self::HR, self::YEAR, $this->annual, 30.0, self::GROUP);
			self::fail('expected the failure to surface');
		} catch (\RuntimeException) {
		}

		self::assertSame([20.0, 20.0], [$this->stored(self::ANA)->getBaseDays(), $this->stored(self::BEN)->getBaseDays()]);
		self::assertSame([], [...$this->history(self::ANA), ...$this->history(self::BEN)]);
	}

	public function testTwoCorrectionsAtTheSameMomentBothCount(): void {
		$id = (int)$this->entitlement(self::ANA, 20.0)->getId();
		// A second correction is saved right after this one read the row.
		$other = fn () => $this->service()->update(self::HR, $id, ['adjustmentDelta' => 3.0, 'adjustmentNote' => 'itest overtime']);
		$interleaved = new class(Server::get(IDBConnection::class), $other) extends EntitlementMapper {
			public function __construct(
				IDBConnection $db,
				private ?\Closure $afterRead,
			) {
				parent::__construct($db);
			}

			#[\Override]
			public function find(int $id): Entitlement {
				$ent = parent::find($id);
				$afterRead = $this->afterRead;
				$this->afterRead = null;
				if ($afterRead !== null) {
					$afterRead();
				}
				return $ent;
			}
		};

		$this->service($interleaved)->update(self::HR, $id, ['adjustmentDelta' => 2.0, 'adjustmentNote' => 'itest wedding']);

		self::assertSame(5.0, $this->stored(self::ANA)->getManualAdjustment());
	}

	public function testARowCreatedByAnotherRequestInTheMeantimeIsUsed(): void {
		$existing = $this->entitlement(self::ANA, 20.0);
		// The lookup ran just before the other request inserted the row.
		$missesOnce = new class(Server::get(IDBConnection::class)) extends EntitlementMapper {
			private bool $missed = false;

			#[\Override]
			public function findFor(string $employeeUid, int $year, int $typeId): Entitlement {
				if (!$this->missed) {
					$this->missed = true;
					throw new DoesNotExistException('not there yet');
				}
				return parent::findFor($employeeUid, $year, $typeId);
			}
		};

		$ent = $this->balances($missesOnce)->ensureEntitlement(self::ANA, self::YEAR, $this->annual);

		self::assertSame([$existing->getId(), 20.0], [$ent->getId(), $ent->getBaseDays()]);
	}

	private function onlyTheTeamIsEmployed(): void {
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, self::GROUP);
	}

	/** Four days a week since 2020: the default for them is 4/5 of it, rounded up. */
	private function fourDaysAWeek(string $uid): void {
		Server::get(EmployeeService::class)->saveContract($uid, '2020-01-01', null, [
			['from' => '2020-01-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80],
		], self::HR);
	}

	/**
	 * @param array{rows: list<array{uid: string, current: float, proposed: float, adjustment: float, setByHand: bool, daysPerWeek: float, start: ?string}>} $preview
	 * @return list<array{string, float, float, float, bool, float, ?string}> uid, current, proposed, adjustment, set by hand, days a week, start
	 */
	private function previewRows(array $preview): array {
		return array_map(
			static fn (array $row): array => [$row['uid'], $row['current'], $row['proposed'], $row['adjustment'], $row['setByHand'], $row['daysPerWeek'], $row['start']],
			$preview['rows'],
		);
	}

	public function testAChangedDefaultIsPreviewedForEachContract(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$this->fourDaysAWeek(self::ANA);
		$service = $this->service();
		// 4/5 of the old 28, as the pro rata suggestion gives it, and days of Ben's own
		$service->setForEmployee(self::HR, self::ANA, $year, $this->annual, ['baseDays' => 23.0]);
		$service->setForEmployee(self::HR, self::BEN, $year, $this->annual, ['baseDays' => 25.0]);

		$preview = $service->previewDefault(self::HR, 28.0, 30.0, $year);

		self::assertSame([$year, 0, false], [$preview['year'], $preview['unchanged'], $preview['ownSkipped']]);
		self::assertSame([
			[self::ANA, 23.0, 24.0, 0.0, false, 4.0, '2020-01-01'],
			[self::BEN, 25.0, 30.0, 0.0, true, 5.0, null],
		], $this->previewRows($preview));
		// Nothing is saved by looking
		self::assertSame(23.0, $this->stored(self::ANA, $year)->getBaseDays());

		// Ben already has what the new default gives him
		$preview = $service->previewDefault(self::HR, 28.0, 25.0, $year);
		self::assertSame([1, [self::ANA, 23.0, 20.0, 0.0, false, 4.0, '2020-01-01']], [$preview['unchanged'], ...$this->previewRows($preview)]);
	}

	public function testAJoinerAndALeaverKeepAFullBaseAndGetTheirMonthsAsAnAdjustment(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$employees = Server::get(EmployeeService::class);
		// July to December, and January to March
		$employees->saveContract(self::ANA, "$year-07-01", null, [['from' => "$year-07-01", 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]], self::HR);
		$employees->saveContract(self::BEN, '2020-01-01', "$year-03-31", [['from' => '2020-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]], self::HR);
		$service = $this->service();
		// Bases as the pro rata used to set them
		$service->setForEmployee(self::HR, self::ANA, $year, $this->annual, ['baseDays' => 14.0]);
		$service->setForEmployee(self::HR, self::BEN, $year, $this->annual, ['baseDays' => 7.0]);

		$preview = $service->previewDefault(self::HR, 28.0, 30.0, $year);
		self::assertSame([
			[self::ANA, 14.0, 30.0, -15.0, false, 5.0, "$year-07-01"],
			[self::BEN, 7.0, 30.0, -22.0, false, 5.0, '2020-01-01'],
		], $this->previewRows($preview));

		$service->applyDefault(self::HR, 28.0, 30.0, $year, [self::ANA, self::BEN]);

		$ana = $this->stored(self::ANA, $year);
		self::assertSame([30.0, -15.0], [$ana->getBaseDays(), $ana->getManualAdjustment()]);
		self::assertSame([30.0, -22.0], [$this->stored(self::BEN, $year)->getBaseDays(), $this->stored(self::BEN, $year)->getManualAdjustment()]);
		self::assertSame(
			[
				[EntitlementEvent::FIELD_BASE_DAYS, 14.0, 30.0, "Default entitlement changed from 28 to 30 days, pro rata for $year: employed 6 of 12 months"],
				[EntitlementEvent::FIELD_MANUAL_ADJUSTMENT, 0.0, -15.0, "Default entitlement changed from 28 to 30 days, pro rata for $year: employed 6 of 12 months"],
			],
			array_map(static fn (EntitlementEvent $e): array => [$e->getField(), $e->getOldValue(), $e->getNewValue(), $e->getNote()], array_slice($service->historyFor((int)$ana->getId()), -2)),
		);
		// Once in, nothing is left to change
		self::assertSame([[], 2], [$service->previewDefault(self::HR, 28.0, 30.0, $year)['rows'], $service->previewDefault(self::HR, 28.0, 30.0, $year)['unchanged']]);
	}

	public function testAChangedDefaultIsNotPreviewedForTheOneWhoChangesIt(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$service = $this->service();
		$service->setForEmployee(self::HR, self::ANA, $year, $this->annual, ['baseDays' => 28.0]);
		$service->setForEmployee(self::HR, self::BEN, $year, $this->annual, ['baseDays' => 28.0]);

		$preview = $service->previewDefault(self::ANA, 28.0, 30.0, $year);

		self::assertTrue($preview['ownSkipped']);
		self::assertSame([[self::BEN, 28.0, 30.0, 0.0, false, 5.0, null]], $this->previewRows($preview));
	}

	public function testOnlyTheTickedPeopleGetTheNewDefault(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$service = $this->service();
		$service->setForEmployee(self::HR, self::ANA, $year, $this->annual, ['baseDays' => 28.0]);
		$service->setForEmployee(self::HR, self::BEN, $year, $this->annual, ['baseDays' => 28.0]);
		$ana = $this->stored(self::ANA, $year);

		// Somebody the preview does not list is ignored, whatever the client sends
		self::assertSame(['affected' => 1, 'ownSkipped' => false], $service->applyDefault(self::HR, 28.0, 30.0, $year, [self::ANA, 'itest-enthist-nobody']));

		self::assertSame([30.0, 28.0], [$this->stored(self::ANA, $year)->getBaseDays(), $this->stored(self::BEN, $year)->getBaseDays()]);
		$handedOn = array_values(array_filter(
			$service->historyFor((int)$ana->getId()),
			static fn (EntitlementEvent $event): bool => $event->getNewValue() === 30.0,
		));
		self::assertCount(1, $handedOn);
		self::assertSame(
			[self::HR, EntitlementEvent::FIELD_BASE_DAYS, 28.0, 'Default entitlement changed from 28 to 30 days'],
			[$handedOn[0]->getActorUid(), $handedOn[0]->getField(), $handedOn[0]->getOldValue(), $handedOn[0]->getNote()],
		);
	}

	public function testAChangedDefaultIsNotHandedOnToTheOneWhoChangesIt(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$service = $this->service();
		$service->setForEmployee(self::HR, self::ANA, $year, $this->annual, ['baseDays' => 28.0]);
		$service->setForEmployee(self::HR, self::BEN, $year, $this->annual, ['baseDays' => 28.0]);

		self::assertSame(['affected' => 1, 'ownSkipped' => true], $service->applyDefault(self::ANA, 28.0, 30.0, $year, [self::ANA, self::BEN]));

		self::assertSame([28.0, 30.0], [$this->stored(self::ANA, $year)->getBaseDays(), $this->stored(self::BEN, $year)->getBaseDays()]);
	}

	public function testANewDefaultFromNextYearStoresTheRowForIt(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$default = Server::get(ConfigService::class)->getDefaultEntitlement();
		$service = $this->service();
		// Ana's days of her own continue into next year, Ben has none stored and lives on the default
		$service->setForEmployee(self::HR, self::ANA, $year, $this->annual, ['baseDays' => $default - 3.0]);

		$preview = $service->previewDefault(self::HR, $default, $default + 2.0, $year + 1);
		self::assertSame([
			[self::ANA, $default - 3.0, $default + 2.0, 0.0, true, 5.0, null],
			[self::BEN, $default, $default + 2.0, 0.0, false, 5.0, null],
		], $this->previewRows($preview));

		self::assertSame(['affected' => 1, 'ownSkipped' => false], $service->applyDefault(self::HR, $default, $default + 2.0, $year + 1, [self::ANA]));

		$next = $this->stored(self::ANA, $year + 1);
		self::assertSame([$default + 2.0, 0.0, 0.0], [$next->getBaseDays(), $next->getCarryOverDays(), $next->getManualAdjustment()]);
		self::assertSame(
			[[self::HR, EntitlementEvent::FIELD_BASE_DAYS, $default - 3.0, $default + 2.0]],
			array_map(static fn (EntitlementEvent $e): array => [$e->getActorUid(), $e->getField(), $e->getOldValue(), $e->getNewValue()], $service->historyFor((int)$next->getId())),
		);
		self::assertSame($default - 3.0, $this->stored(self::ANA, $year)->getBaseDays(), 'this year stays as it is');
		self::assertSame([], Server::get(EntitlementMapper::class)->findForEmployee(self::BEN, $year + 1));
	}

	public function testANewDefaultCountsFromThisYearOrTheNext(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$service = $this->service();
		$service->setForEmployee(self::HR, self::ANA, $year - 1, $this->annual, ['baseDays' => 28.0]);
		$refused = [
			'last year' => fn () => $service->previewDefault(self::HR, 28.0, 30.0, $year - 1),
			'in two years' => fn () => $service->previewDefault(self::HR, 28.0, 30.0, $year + 2),
			'applied to last year' => fn () => $service->applyDefault(self::HR, 28.0, 30.0, $year - 1, [self::ANA]),
		];
		foreach ($refused as $name => $call) {
			try {
				$call();
				self::fail($name . ' was accepted');
			} catch (ValidationException $e) {
				self::assertSame('A new default counts from this year or the next.', $e->getMessage());
			}
		}

		self::assertSame(28.0, $this->stored(self::ANA, $year - 1)->getBaseDays());
	}

	public function testThePastKeepsTheDefaultItHad(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$default = Server::get(ConfigService::class)->getDefaultEntitlement();
		$service = $this->service();
		$service->setForEmployee(self::HR, self::ANA, $year - 2, $this->annual, ['baseDays' => 20.0]);

		$service->freezePastDefault();

		$mapper = Server::get(EntitlementMapper::class);
		self::assertSame(20.0, $mapper->findFor(self::ANA, $year - 2, $this->annual)->getBaseDays());
		self::assertSame($default, $mapper->findFor(self::ANA, $year - 1, $this->annual)->getBaseDays());
		self::assertSame($default, $mapper->findFor(self::BEN, $year - 2, $this->annual)->getBaseDays());
		// The running year is not the past: it follows the default
		$this->expectException(DoesNotExistException::class);
		$mapper->findFor(self::BEN, $year, $this->annual);
	}

	public function testTheRunningYearGetsTheDefaultStoredForWhoWorksIt(): void {
		$this->onlyTheTeamIsEmployed();
		$year = Server::get(ClockService::class)->serverYear();
		$default = Server::get(ConfigService::class)->getDefaultEntitlement();
		$service = $this->service();
		$service->setForEmployee(self::HR, self::ANA, $year, $this->annual, ['baseDays' => 20.0]);
		// Left at the end of last year: no vacation days this year
		Server::get(EmployeeService::class)->saveContract(self::BEN, '2020-01-01', ($year - 1) . '-12-31', [
			['from' => '2020-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
		], self::HR);

		self::assertSame(0, $service->storeDefaultForYear($year));
		$mapper = Server::get(EntitlementMapper::class);
		self::assertSame(20.0, $mapper->findFor(self::ANA, $year, $this->annual)->getBaseDays(), 'a stored row stays as it is');

		Server::get(EmployeeService::class)->saveContract(self::BEN, '2020-01-01', null, [
			['from' => '2020-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
		], self::HR);
		self::assertSame(1, $service->storeDefaultForYear($year));
		$ben = $mapper->findFor(self::BEN, $year, $this->annual);
		self::assertSame($default, $ben->getBaseDays());
		self::assertSame([], $service->historyFor((int)$ben->getId()), 'the balance did not move');
		self::assertSame(0, $service->storeDefaultForYear($year), 'a second run stores nothing');
	}

	public function testNobodyChangesTheirOwnEntitlement(): void {
		$id = (int)$this->entitlement(self::ANA, 20.0)->getId();
		$service = $this->service();
		$refused = [
			'update' => fn () => $service->update(self::ANA, $id, ['adjustmentDelta' => 5.0, 'adjustmentNote' => 'itest']),
			'set' => fn () => $service->setForEmployee(self::ANA, self::ANA, self::YEAR, $this->annual, ['carryOverDays' => 5.0]),
			'new row' => fn () => $service->setForEmployee(self::ANA, self::ANA, self::YEAR + 1, $this->annual, ['baseDays' => 40.0]),
		];
		foreach ($refused as $name => $change) {
			try {
				$change();
				self::fail($name . ' was saved');
			} catch (ForbiddenException $e) {
				self::assertSame('Somebody else from HR has to change your own entitlement.', $e->getMessage());
			}
		}

		$stored = $this->stored(self::ANA);
		self::assertSame([20.0, 0.0, 0.0], [$stored->getBaseDays(), $stored->getCarryOverDays(), $stored->getManualAdjustment()]);
		self::assertSame([], Server::get(EntitlementMapper::class)->findForEmployee(self::ANA, self::YEAR + 1));
		self::assertSame([], $this->history(self::ANA));
		// somebody else, and occ, still can
		$service->update(self::BEN, $id, ['adjustmentDelta' => 1.0, 'adjustmentNote' => 'itest']);
		$service->setForEmployee(null, self::ANA, self::YEAR, $this->annual, ['carryOverDays' => 2.0]);
		self::assertSame([1.0, 2.0], [$this->stored(self::ANA)->getManualAdjustment(), $this->stored(self::ANA)->getCarryOverDays()]);
	}

	public function testABulkChangeLeavesTheOwnEntitlementOut(): void {
		$this->entitlement(self::ANA, 20.0);
		$this->entitlement(self::BEN, 20.0);

		self::assertSame(['affected' => 1, 'ownSkipped' => true], $this->service()->bulkSet(self::ANA, self::YEAR, $this->annual, 30.0, self::GROUP));

		self::assertSame([20.0, 30.0], [$this->stored(self::ANA)->getBaseDays(), $this->stored(self::BEN)->getBaseDays()]);
		self::assertSame([], $this->history(self::ANA));
	}
}
