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
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Migration\SeedConfidentialLeaveTypes;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\ProfileService;
use OCA\Absence\Service\ReportService;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Family leave and the confidential types under it (§3.2, §5.7), against a
 * real server: seeded on update without touching HR's edits, and never
 * counted as sick leave.
 */
class FamilyLeaveTest extends TestCase {
	private const HR = 'itest-family-hr';
	private const EMPLOYEE = 'itest-family-emp';
	private const GROUP = 'itest-family';
	/** Where a seeded type is parked while the test plays an install from before family leave. */
	private const PARKED = 'itest_parked_';

	private LeaveTypeMapper $types;
	private string $employeesGroup;

	private bool $createdHrGroup = false;

	protected function setUp(): void {
		parent::setUp();
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, 'hr');
		$this->employeesGroup = $appConfig->getValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, self::GROUP);
		$users = Server::get(IUserManager::class);
		$users->createUser(self::HR, 'Itest-Password-31');
		$users->createUser(self::EMPLOYEE, 'Itest-Password-32');
		$groups = Server::get(IGroupManager::class);
		$this->createdHrGroup = !$groups->groupExists('hr');
		($groups->get('hr') ?? $groups->createGroup('hr'))->addUser($users->get(self::HR));
		($groups->get(self::GROUP) ?? $groups->createGroup(self::GROUP))->addUser($users->get(self::EMPLOYEE));
		$this->types = Server::get(LeaveTypeMapper::class);
	}

	protected function tearDown(): void {
		foreach ([self::HR, self::EMPLOYEE] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		Server::get(IGroupManager::class)->get(self::GROUP)?->delete();
		// Put the parked types back in place of what the test seeded
		foreach ($this->types->findAll() as $type) {
			if (str_starts_with($type->getKey(), self::PARKED)) {
				$key = substr($type->getKey(), strlen(self::PARKED));
				$seeded = $this->find($key);
				if ($seeded !== null) {
					$this->types->delete($seeded);
				}
				$type->setKey($key);
				$this->types->update($type);
			}
		}
		$appConfig = Server::get(IAppConfig::class);
		if ($this->createdHrGroup) {
			Server::get(IGroupManager::class)->get('hr')?->delete();
		}
		$appConfig->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP);
		if ($this->employeesGroup === '') {
			$appConfig->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP);
		} else {
			$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, $this->employeesGroup);
		}
		parent::tearDown();
	}

	public function testAnUpdateSeedsFamilyLeaveOnceAndKeepsHrEdits(): void {
		// An install from before family leave: neither family nor caregiver exist yet
		foreach (['family', 'caregiver'] as $key) {
			$type = $this->type($key);
			$type->setKey(self::PARKED . $key);
			$this->types->update($type);
		}
		$maternity = $this->type('maternity');
		$edited = [$maternity->getLabel(), $maternity->getColor(), $maternity->getEnabled()];
		$maternity->setLabel('itest maternity');
		$maternity->setColor('#123456');
		$maternity->setEnabled(false);
		$this->types->update($maternity);
		try {
			$step = Server::get(SeedConfidentialLeaveTypes::class);
			$step->run($this->createMock(IOutput::class));
			$step->run($this->createMock(IOutput::class));

			$keys = array_map(static fn (LeaveType $t): string => $t->getKey(), $this->types->findAll());
			$sick = $this->type('sick');
			$family = $this->type('family');
			$maternity = $this->type('maternity');
			$kept = [$maternity->getLabel(), $maternity->getColor(), $maternity->getEnabled()];
		} finally {
			$maternity->setLabel($edited[0]);
			$maternity->setColor($edited[1]);
			$maternity->setEnabled($edited[2]);
			$this->types->update($maternity);
		}

		self::assertSame([1, 1], [count(array_keys($keys, 'family', true)), count(array_keys($keys, 'caregiver', true))]);
		self::assertSame(['itest maternity', '#123456', false], $kept);
		// Recorded and shown like sick leave
		$flags = static fn (LeaveType $t): array => [$t->getCountsAgainstBalance(), $t->getRequiresApproval(), $t->getRequiresNote(),
			$t->getRequiresReplacement(), $t->getEmployeeRequestable(), $t->getHrOnly()];
		self::assertSame($flags($sick), $flags($family));
		self::assertTrue($this->type('caregiver')->getHrOnly());
		self::assertSame('family', $this->type('caregiver')->getParentKey());
	}

	public function testFamilyLeaveIsNotSickLeave(): void {
		$year = Server::get(ClockService::class)->userYear();
		foreach ([$year - 1, $year] as $y) {
			$this->leave('sick', $y . '-02-02', $y . '-02-03', 2.0);
			$this->leave('family', $y . '-03-02', $y . '-03-03', 2.0);
			$this->leave('maternity', $y . '-04-01', $y . '-05-29', 43.0);
			$this->leave('parental', $y . '-06-01', $y . '-06-12', 10.0);
			$this->leave('caregiver', $y . '-07-06', $y . '-07-08', 3.0);
		}
		$reports = Server::get(ReportService::class);

		foreach ([$year - 1, $year] as $y) {
			$report = $reports->sickLeaveReport($y, self::GROUP);
			self::assertSame(['sick'], array_column($report['types'], 'key'));
			self::assertSame([2.0, 1], [$report['rows'][0]['days'], $report['rows'][0]['episodes']], (string)$y);
			self::assertSame([self::EMPLOYEE => 2.0], $reports->sickDays([self::EMPLOYEE], $y));
		}
		$profile = Server::get(ProfileService::class)->get(self::HR, self::EMPLOYEE);
		self::assertSame(['year' => $year, 'days' => 2.0, 'times' => 1], $profile['sick']);
	}

	private function leave(string $typeKey, string $start, string $end, float $days): void {
		$request = new LeaveRequest();
		$request->setEmployeeUid(self::EMPLOYEE);
		$request->setTypeId($this->type($typeKey)->getId());
		$request->setStartDate($start);
		$request->setEndDate($end);
		$request->setWorkingDays($days);
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setCreatedAt(new \DateTime('2026-01-01 09:00:00'));
		$request->setUpdatedAt(new \DateTime('2026-01-01 09:00:00'));
		Server::get(LeaveRequestMapper::class)->insert($request);
	}

	private function type(string $key): LeaveType {
		return $this->find($key) ?? self::fail('No leave type ' . $key);
	}

	private function find(string $key): ?LeaveType {
		foreach ($this->types->findAll() as $type) {
			if ($type->getKey() === $key) {
				return $type;
			}
		}
		return null;
	}
}
