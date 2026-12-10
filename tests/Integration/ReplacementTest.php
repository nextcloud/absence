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
use OCA\Absence\Db\Replacement;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\ReplacementService;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Tests\Integration\Fixtures\NextYear;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * An edit that sends an empty replacement removes the stored one (§5.1),
 * against a real server, on each path an edit can take (§5.3, §5.5).
 */
class ReplacementTest extends TestCase {
	use NextYear;

	private const HR = 'itest-norep-hr';
	private const EMPLOYEE = 'itest-norep-emp';
	private const COLLEAGUE = 'itest-norep-colleague';
	private const SECOND = 'itest-norep-second';
	private const HR_GROUP = 'itest-norep-hr';
	private const TYPE_KEY = 'itest_norep';

	/** @var array<string,mixed> */
	private array $snapshot = [];
	private RequestService $service;
	private LeaveRequestMapper $mapper;
	private LeaveType $type;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$users = Server::get(IUserManager::class);
		Server::get(IGroupManager::class)->createGroup(self::HR_GROUP)->addUser($users->createUser(self::HR, 'Itest-Password-norep-1'));
		$users->createUser(self::EMPLOYEE, 'Itest-Password-norep-2');
		$users->createUser(self::COLLEAGUE, 'Itest-Password-norep-3');
		$users->createUser(self::SECOND, 'Itest-Password-norep-4');
	}

	public static function tearDownAfterClass(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::HR, self::EMPLOYEE, self::COLLEAGUE, self::SECOND] as $uid) {
			$users->get($uid)?->delete();
		}
		Server::get(IGroupManager::class)->get(self::HR_GROUP)?->delete();
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		$this->service = Server::get(RequestService::class);
		$this->mapper = Server::get(LeaveRequestMapper::class);
		$this->snapshot = Server::get(ConfigService::class)->getAdminConfig();
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, self::HR_GROUP);
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_CALDAV_SHARED, false);

		$type = new LeaveType();
		$type->setKey(self::TYPE_KEY);
		$type->setLabel('Itest leave without a replacement');
		$type->setCountsAgainstBalance(false);
		$this->type = Server::get(LeaveTypeMapper::class)->insert($type);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		$requests = $this->mapper->findFiltered(['employeeUid' => self::EMPLOYEE]);
		$requestIds = array_map(static fn (LeaveRequest $request): int => $request->getId(), $requests);
		foreach (['absence_comments', 'absence_request_events', 'absence_replacements'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in('request_id', $qb->createNamedParameter($requestIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		}
		foreach ($requests as $request) {
			$this->mapper->delete($request);
		}
		Server::get(LeaveTypeMapper::class)->delete($this->type);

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

	public function testTheEmployeeRemovesTheReplacementOfAPendingRequest(): void {
		$request = $this->seed(LeaveRequest::STATUS_PENDING);

		$this->service->update(self::EMPLOYEE, $request->getId(), ['replacementUid' => '']);

		self::assertSame([], $this->covering($request->getId()));
	}

	public function testTheEmployeeRemovesTheReplacementWhenEditingApprovedLeave(): void {
		$request = $this->seed(LeaveRequest::STATUS_APPROVED);

		$edit = $this->service->update(self::EMPLOYEE, $request->getId(), ['endDate' => self::nextYear(23, 4), 'workingDays' => 4, 'replacementUid' => '']);

		self::assertSame($request->getId(), $edit->getSupersedesId());
		self::assertSame([], $this->covering($edit->getId()));
	}

	public function testHrRemovesTheReplacement(): void {
		$request = $this->seed(LeaveRequest::STATUS_APPROVED);

		$this->service->update(self::HR, $request->getId(), ['replacementUid' => '']);

		self::assertSame([], $this->covering($request->getId()));
	}

	public function testAnEditThatDoesNotNameTheReplacementKeepsIt(): void {
		$request = $this->seed(LeaveRequest::STATUS_PENDING);

		$this->service->update(self::EMPLOYEE, $request->getId(), ['reason' => 'Moving house']);

		self::assertSame([[self::COLLEAGUE, self::nextYear(23), self::nextYear(23, 5)]], $this->covering($request->getId()));
	}

	public function testReplacementsTakeOverOnTheDaysGiven(): void {
		$request = $this->service->create(self::EMPLOYEE, $this->leave([
			'replacements' => [['uid' => self::COLLEAGUE], ['uid' => self::SECOND, 'firstDay' => self::nextYear(23, 3)]],
		]));

		self::assertSame([
			[self::COLLEAGUE, self::nextYear(23), self::nextYear(23, 2)],
			[self::SECOND, self::nextYear(23, 3), self::nextYear(23, 5)],
		], $this->covering($request->getId()));
		$detail = $this->service->getDetail(self::EMPLOYEE, $request->getId());
		self::assertSame(self::COLLEAGUE, $detail['replacementUid']);
		self::assertSame([self::COLLEAGUE, self::SECOND], array_column($detail['replacements'], 'uid'));
	}

	public function testMovingTheEndMovesTheLastDayOfTheLast(): void {
		$request = $this->service->create(self::EMPLOYEE, $this->leave([
			'replacements' => [['uid' => self::COLLEAGUE], ['uid' => self::SECOND, 'firstDay' => self::nextYear(23, 3)]],
		]));

		$this->service->update(self::EMPLOYEE, $request->getId(), ['endDate' => self::nextYear(23, 4), 'workingDays' => 4]);

		self::assertSame([
			[self::COLLEAGUE, self::nextYear(23), self::nextYear(23, 2)],
			[self::SECOND, self::nextYear(23, 3), self::nextYear(23, 4)],
		], $this->covering($request->getId()));
	}

	public function testATakeOverAfterTheLeaveIsRefused(): void {
		$this->expectException(ValidationException::class);

		$this->service->create(self::EMPLOYEE, $this->leave([
			'replacements' => [['uid' => self::COLLEAGUE], ['uid' => self::SECOND, 'firstDay' => self::nextYear(23, 6)]],
		]));
	}

	public function testRemovingTheOthersLeavesTheFirstCoveringItAll(): void {
		$request = $this->service->create(self::EMPLOYEE, $this->leave([
			'replacements' => [['uid' => self::COLLEAGUE], ['uid' => self::SECOND, 'firstDay' => self::nextYear(23, 3)]],
		]));

		$this->service->update(self::EMPLOYEE, $request->getId(), ['replacements' => [['uid' => self::COLLEAGUE]]]);

		self::assertSame([[self::COLLEAGUE, self::nextYear(23), self::nextYear(23, 5)]], $this->covering($request->getId()));
	}

	public function testTheProfileListsWhoTheyCoverForOnLeaveInForceOnly(): void {
		$this->seed(LeaveRequest::STATUS_APPROVED);
		$this->seed(LeaveRequest::STATUS_PENDING);
		$coverage = Server::get(CoverageService::class);

		$expected = [['employeeUid' => self::EMPLOYEE, 'firstDay' => self::nextYear(23), 'lastDay' => self::nextYear(23, 5)]];
		$range = [self::nextYear(22), self::nextYear(24)];
		$who = static fn (array $covering): array => array_map(static fn (array $row): array => array_diff_key($row, ['displayName' => true]), $covering);
		self::assertSame($expected, $who($coverage->coveredBy(self::COLLEAGUE, self::COLLEAGUE, ...$range)), 'the person themselves');
		self::assertSame($expected, $who($coverage->coveredBy(self::HR, self::COLLEAGUE, ...$range)), 'HR');
		$this->expectException(ForbiddenException::class);
		$coverage->coveredBy(self::EMPLOYEE, self::COLLEAGUE, ...$range);
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return array{typeId:int,startDate:string,endDate:string,workingDays:float,replacementUid?:?string,replacements?:list<array{uid: string, firstDay?: string}>}
	 */
	private function leave(array $extra): array {
		return ['typeId' => (int)$this->type->getId(), 'startDate' => self::nextYear(23), 'endDate' => self::nextYear(23, 5), 'workingDays' => 5.0] + $extra;
	}

	/** @return list<array{string, string, string}> who covers the request, from which day to which */
	private function covering(int $requestId): array {
		return array_map(
			static fn (Replacement $replacement): array => [$replacement->getReplacementUid(), $replacement->getFirstDay(), $replacement->getLastDay()],
			Server::get(ReplacementService::class)->forRequest($requestId),
		);
	}

	private function seed(string $status): LeaveRequest {
		$request = new LeaveRequest();
		$request->setEmployeeUid(self::EMPLOYEE);
		$request->setTypeId($this->type->getId());
		$request->setStatus($status);
		$request->setStartDate(self::nextYear(23));
		$request->setEndDate(self::nextYear(23, 5));
		$request->setWorkingDays(5.0);
		$request->setCreatedAt(new \DateTime(self::nextYear(1) . ' 09:00:00'));
		$request->setUpdatedAt(new \DateTime(self::nextYear(1) . ' 09:00:00'));
		$request = $this->mapper->insert($request);
		Server::get(ReplacementService::class)->save($request->getId(), [Replacement::covering(self::COLLEAGUE, $request->getStartDate(), $request->getEndDate())]);
		return $request;
	}
}
