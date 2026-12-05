<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\Api\IAbsenceProvider;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\HolidayMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Other apps ask whether someone works on a day (§14), and learn nothing about why
 * not; the apps the settings allow also get the working time percentage.
 */
class AvailabilityApiTest extends TestCase {
	private const HR = 'itest-avail-hr';
	private const ROBIN = 'itest-avail-robin';
	private const LEFT = 'itest-avail-left';
	private const REGION = 'IS';

	/** @var list<LeaveRequest> */
	private array $requests = [];

	private bool $createdHrGroup = false;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, 'hr');
		$users = Server::get(IUserManager::class);
		foreach ([self::HR, self::ROBIN, self::LEFT] as $uid) {
			$users->createUser($uid, 'Itest-Password-avail-1');
		}
		$groups = Server::get(IGroupManager::class);
		$this->createdHrGroup = !$groups->groupExists('hr');
		($groups->get('hr') ?? $groups->createGroup('hr'))->addUser($users->get(self::HR));
		$users->get(self::LEFT)->setEnabled(false);

		// Monday to Thursday from Tuesday 6 May 2031, in a region with a holiday on the Wednesday
		Server::get(EmployeeService::class)->saveContract(self::ROBIN, '2031-05-06', null, [['from' => '2031-01-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80]], self::HR);
		Server::get(ConfigService::class)->setPersonalValues(self::ROBIN, [ConfigLexicon::KEY_HOLIDAY_COUNTRY => self::REGION]);
		Server::get(HolidayService::class)->create('2031-05-07', self::REGION, 'itest Availability day');
		$this->leave('2031-05-08', LeaveRequest::STATUS_APPROVED);
		$this->leave('2031-05-06', LeaveRequest::STATUS_PENDING);
	}

	protected function tearDown(): void {
		foreach ($this->requests as $request) {
			Server::get(LeaveRequestMapper::class)->delete($request);
		}
		$holidays = Server::get(HolidayMapper::class);
		foreach ($holidays->findInRange('2031-01-01', '2031-12-31', [self::REGION]) as $holiday) {
			$holidays->delete($holiday);
		}
		foreach ([self::HR, self::ROBIN, self::LEFT] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		if ($this->createdHrGroup) {
			Server::get(IGroupManager::class)->get('hr')?->delete();
		}
		Server::get(IAppConfig::class)->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP);
		Server::get(IAppConfig::class)->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_WORKING_TIME_APPS);
		parent::tearDown();
	}

	public function testADayIsAvailableOnlyWhenTheContractHasItAndNothingElseTakesIt(): void {
		$availability = Server::get(IAbsenceProvider::class)->getAvailability([self::ROBIN, self::LEFT], '2031-05-05', '2031-05-11');

		self::assertSame([self::ROBIN => [
			'2031-05-05' => false, // before the contract starts
			'2031-05-06' => true, // leave still waiting for a decision does not count
			'2031-05-07' => false, // public holiday of the region
			'2031-05-08' => false, // approved leave
			'2031-05-09' => false, // not a working day of the contract
			'2031-05-10' => false,
			'2031-05-11' => false,
		]], $availability);
	}

	public function testTheWorkingTimeGoesOnlyToAnAppTheSettingsAllow(): void {
		$provider = Server::get(IAbsenceProvider::class);
		self::assertSame([], $provider->getWorkingTimeShares('supporttriage', [self::ROBIN, self::LEFT]));

		Server::get(ConfigService::class)->setAdminValue(ConfigLexicon::KEY_WORKING_TIME_APPS, 'deck, supporttriage');

		self::assertSame([self::ROBIN => ['2031-01-01' => 80]], $provider->getWorkingTimeShares('supporttriage', [self::ROBIN, self::LEFT]));
		self::assertSame([], $provider->getWorkingTimeShares('calendar', [self::ROBIN]));
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function wrongRanges(): iterable {
		yield 'not a date' => ['2031-05-32', '2031-06-01'];
		yield 'backwards' => ['2031-05-08', '2031-05-07'];
		yield 'over a year' => ['2031-01-01', '2032-01-02'];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('wrongRanges')]
	public function testAWrongRangeIsRefused(string $from, string $to): void {
		$this->expectException(\InvalidArgumentException::class);

		Server::get(IAbsenceProvider::class)->getAvailability([self::ROBIN], $from, $to);
	}

	private function leave(string $day, string $status): void {
		$request = new LeaveRequest();
		$request->setEmployeeUid(self::ROBIN);
		$request->setTypeId((int)Server::get(LeaveTypeMapper::class)->findAll()[0]->getId());
		$request->setStartDate($day);
		$request->setEndDate($day);
		$request->setWorkingDays(1.0);
		$request->setStatus($status);
		$request->setCreatedAt(new \DateTime('2031-04-01 09:00:00'));
		$request->setUpdatedAt(new \DateTime('2031-04-01 09:00:00'));
		$this->requests[] = Server::get(LeaveRequestMapper::class)->insert($request);
	}
}
