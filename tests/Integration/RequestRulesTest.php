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
use OCA\Absence\Db\RequestEvent;
use OCA\Absence\Db\RequestEventMapper;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Tests\Integration\Fixtures\NextYear;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rules of a request against a real server: the note a leave type requires
 * (§5.1) and which requests HR can still edit (§5.5).
 */
class RequestRulesTest extends TestCase {
	use NextYear;

	private const HR = 'itest-rules-hr';
	private const EMPLOYEE = 'itest-rules-emp';
	private const HR_GROUP = 'itest-rules-hr';
	private const TYPE_KEY = 'itest_rules';

	/** @var array<string,mixed> */
	private array $snapshot = [];
	private RequestService $service;
	private LeaveRequestMapper $mapper;
	private LeaveType $noteType;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$users = Server::get(IUserManager::class);
		Server::get(IGroupManager::class)->createGroup(self::HR_GROUP)->addUser($users->createUser(self::HR, 'Itest-Password-rules-1'));
		$users->createUser(self::EMPLOYEE, 'Itest-Password-rules-2');
	}

	public static function tearDownAfterClass(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::HR, self::EMPLOYEE] as $uid) {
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

		$type = new LeaveType();
		$type->setKey(self::TYPE_KEY);
		$type->setLabel('Itest leave with a note');
		$type->setCountsAgainstBalance(false);
		$type->setRequiresNote(true);
		$this->noteType = Server::get(LeaveTypeMapper::class)->insert($type);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		$requests = $this->mapper->findFiltered(['employeeUid' => self::EMPLOYEE]);
		$requestIds = array_map(static fn (LeaveRequest $request): int => $request->getId(), $requests);
		foreach (['absence_comments', 'absence_request_events'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in('request_id', $qb->createNamedParameter($requestIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		}
		foreach ($requests as $request) {
			$this->mapper->delete($request);
		}
		Server::get(LeaveTypeMapper::class)->delete($this->noteType);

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

	public function testTheRequiredReasonCannotBeLeftOutOrCleared(): void {
		try {
			$this->service->create(self::EMPLOYEE, $this->week(['reason' => '']));
			self::fail('Created without a reason');
		} catch (ValidationException) {
		}
		self::assertSame([], $this->mapper->findFiltered(['employeeUid' => self::EMPLOYEE]));

		$request = $this->service->create(self::EMPLOYEE, $this->week(['reason' => 'Moving house']));
		try {
			$this->service->update(self::EMPLOYEE, $request->getId(), ['reason' => ' ']);
			self::fail('Reason cleared by its owner');
		} catch (ValidationException) {
		}
		self::assertSame('Moving house', $this->mapper->find($request->getId())->getReason());
	}

	public function testHrNeedsTheRequiredReasonToo(): void {
		try {
			$this->service->create(self::HR, $this->week(['employeeUid' => self::EMPLOYEE, 'reason' => '']));
			self::fail('Recorded without a reason');
		} catch (ValidationException) {
		}

		$request = $this->service->create(self::HR, $this->week(['employeeUid' => self::EMPLOYEE, 'reason' => 'Moving house']));
		try {
			$this->service->update(self::HR, $request->getId(), ['reason' => '']);
			self::fail('Reason cleared by HR');
		} catch (ValidationException) {
		}
		self::assertSame('Moving house', $this->mapper->find($request->getId())->getReason());

		$this->service->update(self::HR, $request->getId(), ['reason' => 'Moving to Berlin']);
		self::assertSame('Moving to Berlin', $this->mapper->find($request->getId())->getReason());
	}

	public function testAnEmployeeKeepsALeaveTypeDisabledSinceTheyAsked(): void {
		$request = $this->service->create(self::EMPLOYEE, $this->week(['reason' => 'Moving house']));
		$this->noteType->setEnabled(false);
		Server::get(LeaveTypeMapper::class)->update($this->noteType);

		// Without the type, as the dialog sends an edit, and with it unchanged
		$this->service->update(self::EMPLOYEE, $request->getId(), ['startDate' => self::nextYear(23, 2), 'workingDays' => 4]);
		$this->service->update(self::EMPLOYEE, $request->getId(), ['typeId' => $this->noteType->getId(), 'endDate' => self::nextYear(23, 4), 'workingDays' => 3]);
		$stored = $this->mapper->find($request->getId());
		self::assertSame(
			[$this->noteType->getId(), self::nextYear(23, 2), self::nextYear(23, 4), 3.0],
			[$stored->getTypeId(), $stored->getStartDate(), $stored->getEndDate(), $stored->getWorkingDays()],
		);

		// Approved leave too: the edit waits for a decision in the same type
		$approved = $this->service->approve(self::HR, $request->getId(), null, $stored->getUpdatedAt()->format(\DateTimeInterface::ATOM));
		$edit = $this->service->update(self::EMPLOYEE, $approved->getId(), ['endDate' => self::nextYear(23, 3), 'workingDays' => 2]);
		self::assertSame([$this->noteType->getId(), $approved->getId()], [$edit->getTypeId(), $edit->getSupersedesId()]);
	}

	public function testAnEmployeeCannotSwitchToADisabledLeaveType(): void {
		$request = $this->service->create(self::EMPLOYEE, $this->week(['reason' => 'Moving house']));
		$type = new LeaveType();
		$type->setKey(self::TYPE_KEY . '_off');
		$type->setLabel('Itest disabled leave');
		$type->setCountsAgainstBalance(false);
		$type->setEnabled(false);
		$disabled = Server::get(LeaveTypeMapper::class)->insert($type);
		try {
			$this->service->update(self::EMPLOYEE, $request->getId(), ['typeId' => $disabled->getId()]);
			self::fail('Switched to a disabled type');
		} catch (ValidationException $e) {
			self::assertSame('This leave type is disabled.', $e->getMessage());
		} finally {
			Server::get(LeaveTypeMapper::class)->delete($disabled);
		}
		self::assertSame($this->noteType->getId(), $this->mapper->find($request->getId())->getTypeId());
	}

	#[DataProvider('closedStatuses')]
	public function testHrCannotEditAClosedRequest(string $status): void {
		$request = $this->seed($status);

		try {
			$this->service->update(self::HR, $request->getId(), [
				'typeId' => 1,
				'startDate' => self::nextYear(24),
				'endDate' => self::nextYear(25, 5),
				'workingDays' => 10,
				'reason' => 'Changed afterwards',
			]);
			self::fail('Edited a request that is ' . $status);
		} catch (ConflictException) {
		}

		$stored = $this->mapper->find($request->getId());
		self::assertSame(
			[$status, $this->noteType->getId(), self::nextYear(23), self::nextYear(23, 5), 5.0, 'Moving house'],
			[$stored->getStatus(), $stored->getTypeId(), $stored->getStartDate(), $stored->getEndDate(), $stored->getWorkingDays(), $stored->getReason()],
		);
		self::assertEquals($request->getUpdatedAt(), $stored->getUpdatedAt());
		self::assertSame([], Server::get(RequestEventMapper::class)->findForRequest($request->getId()));
	}

	/** @return array<string, array{string}> */
	public static function closedStatuses(): array {
		return [
			'cancelled' => [LeaveRequest::STATUS_CANCELLED],
			'rejected' => [LeaveRequest::STATUS_REJECTED],
		];
	}

	public function testHrEditingApprovedLeaveMovesIt(): void {
		$request = $this->service->create(self::HR, $this->week(['employeeUid' => self::EMPLOYEE, 'reason' => 'Moving house']));

		$edited = $this->service->update(self::HR, $request->getId(), [
			'startDate' => self::nextYear(24),
			'endDate' => self::nextYear(24, 3),
			'workingDays' => 3,
		]);

		self::assertSame(LeaveRequest::STATUS_APPROVED, $edited->getStatus());
		$stored = $this->mapper->find($request->getId());
		self::assertSame(
			[LeaveRequest::STATUS_APPROVED, self::nextYear(24), self::nextYear(24, 3), 3.0, 'Moving house'],
			[$stored->getStatus(), $stored->getStartDate(), $stored->getEndDate(), $stored->getWorkingDays(), $stored->getReason()],
		);
		$history = array_map(
			static fn (RequestEvent $entry): array => [$entry->getEventType(), $entry->getActorUid(), $entry->getDetail()],
			Server::get(RequestEventMapper::class)->findForRequest($request->getId()),
		);
		self::assertSame(
			['request_hr_edited', self::HR, sprintf('Dates %s – %s → %s – %s; Working days 5 days → 3 days (−2 days)', self::nextYear(23), self::nextYear(23, 5), self::nextYear(24), self::nextYear(24, 3))],
			end($history),
		);
	}

	public function testADecisionNamesTheVersionItIsAbout(): void {
		$request = $this->seed(LeaveRequest::STATUS_PENDING);
		$decisions = [
			'approve' => fn () => $this->service->approve(self::HR, $request->getId(), null, null),
			'reject' => fn () => $this->service->reject(self::HR, $request->getId(), 'No', null),
		];
		foreach ($decisions as $name => $decide) {
			try {
				$decide();
				self::fail($name . ' without updatedAt');
			} catch (ValidationException $e) {
				self::assertSame('updatedAt is missing: reload the request and decide again.', $e->getMessage());
			}
		}
		self::assertSame(LeaveRequest::STATUS_PENDING, $this->mapper->find($request->getId())->getStatus());

		$approved = $this->service->approve(self::HR, $request->getId(), null, $request->getUpdatedAt()->format(\DateTimeInterface::ATOM));
		self::assertSame(LeaveRequest::STATUS_APPROVED, $approved->getStatus());
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function week(array $data): array {
		return $data + [
			'typeId' => $this->noteType->getId(),
			'startDate' => self::nextYear(23),
			'endDate' => self::nextYear(23, 5),
			'workingDays' => 5,
		];
	}

	private function seed(string $status): LeaveRequest {
		$request = new LeaveRequest();
		$request->setEmployeeUid(self::EMPLOYEE);
		$request->setTypeId($this->noteType->getId());
		$request->setStatus($status);
		$request->setStartDate(self::nextYear(23));
		$request->setEndDate(self::nextYear(23, 5));
		$request->setWorkingDays(5.0);
		$request->setReason('Moving house');
		$request->setCreatedAt(new \DateTime(self::nextYear(1) . ' 09:00:00'));
		$request->setUpdatedAt(new \DateTime(self::nextYear(1) . ' 09:00:00'));
		return $this->mapper->insert($request);
	}
}
