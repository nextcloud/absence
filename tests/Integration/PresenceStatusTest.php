<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Controller\ConfigController;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\PresenceMapper;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\PersonalDefaultsService;
use OCA\Absence\Service\PresenceService;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Service\SessionService;
use OCA\UserStatus\Service\StatusService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use OCP\UserStatus\IManager;
use OCP\UserStatus\IUserStatus;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The user status of people on leave (§10.1) against the real user_status app:
 * set with a backup of the person's own, which comes back afterwards, and only
 * ever the app's own status changed.
 */
class PresenceStatusTest extends TestCase {
	private const ROBIN = 'itest-presence-robin';
	private const HR = 'itest-presence-hr';

	private string $employeesGroup = '';
	private string $hrGroup = '';
	private bool $enabled = true;
	/** @var list<int> */
	private array $requestIds = [];

	protected function setUp(): void {
		parent::setUp();
		$apps = Server::get(IAppManager::class);
		if (!$apps->isEnabledForAnyone('user_status')) {
			self::markTestSkipped('user_status is not enabled');
		}
		// Registers its provider with IManager, as in a request or a cron run
		$apps->loadApp('user_status');
		$users = Server::get(IUserManager::class);
		foreach ([self::ROBIN, self::HR] as $uid) {
			$users->get($uid) ?? $users->createUser($uid, 'Itest-Password-presence-1');
		}
		$groups = Server::get(IGroupManager::class);
		($groups->get(self::HR) ?? $groups->createGroup(self::HR))?->addUser($users->get(self::HR));
		$appConfig = Server::get(IAppConfig::class);
		$this->employeesGroup = $appConfig->getValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP);
		$this->hrGroup = $appConfig->getValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, self::HR);
		$this->enabled = $appConfig->getValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, true);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, '');
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, true);
		// Their own status before the leave
		$statuses = Server::get(StatusService::class);
		$statuses->setStatus(self::ROBIN, IUserStatus::ONLINE, null, true);
		$statuses->setCustomMessage(self::ROBIN, '🏡', 'Working from home', null);
	}

	protected function tearDown(): void {
		$appConfig = Server::get(IAppConfig::class);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_EMPLOYEES_GROUP, $this->employeesGroup);
		$appConfig->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, $this->hrGroup);
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, $this->enabled);
		$mapper = Server::get(LeaveRequestMapper::class);
		foreach ($this->requestIds as $id) {
			$mapper->delete($mapper->find($id));
		}
		$presence = Server::get(PresenceMapper::class)->findOrNew(self::ROBIN);
		if ($presence->getId() !== null) {
			Server::get(PresenceMapper::class)->delete($presence);
		}
		foreach ([self::ROBIN, self::HR] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		Server::get(IGroupManager::class)->get(self::HR)?->delete();
		parent::tearDown();
	}

	public function testVacationShowsAndTheirOwnStatusComesBackWhenItIsCancelled(): void {
		$request = $this->leave('annual', LeaveRequest::STATUS_APPROVED);

		$this->presence()->reconcile(self::ROBIN);
		self::assertSame(['dnd', '🌴'], $this->shown());

		$this->setStatus($request, LeaveRequest::STATUS_CANCELLED);
		$this->presence()->reconcile(self::ROBIN);
		self::assertSame(['online', '🏡', 'Working from home'], $this->shown(true));
	}

	public function testHrCancellingTheLeaveGivesTheStatusBackAtOnce(): void {
		$request = $this->leave('sick', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);
		self::assertSame(['dnd', '🤒'], $this->shown());

		Server::get(RequestService::class)->cancel(self::HR, (int)$request->getId());

		self::assertSame(['online', '🏡', 'Working from home'], $this->shown(true));
	}

	public function testAWithdrawalWaitingForADecisionKeepsTheStatus(): void {
		$request = $this->leave('annual', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);

		$this->setStatus($request, LeaveRequest::STATUS_WITHDRAWAL_PENDING);
		$this->presence()->reconcile(self::ROBIN);

		self::assertSame(['dnd', '🌴'], $this->shown());
	}

	public function testPendingLeaveSetsNothing(): void {
		$this->leave('annual', LeaveRequest::STATUS_PENDING);

		$this->presence()->reconcile(self::ROBIN);

		self::assertSame(['online', '🏡', 'Working from home'], $this->shown(true));
	}

	public function testACategoryOfSickLeaveShowsAsOutOfOffice(): void {
		$this->leave('doctors_note', LeaveRequest::STATUS_APPROVED);

		$this->presence()->reconcile(self::ROBIN);

		self::assertSame(['dnd', '🛑'], $this->shown());
	}

	public function testSickLeaveShowsAsOutOfOfficeWhileTheAdminKeepsItFromColleagues(): void {
		$this->leave('sick', LeaveRequest::STATUS_APPROVED);
		$appConfig = Server::get(IAppConfig::class);
		$before = $appConfig->getValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK);
		$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, false);
		try {
			$this->presence()->reconcile(self::ROBIN);
			self::assertSame(['dnd', '🛑'], $this->shown());
		} finally {
			$appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, $before);
		}

		$this->presence()->reconcile(self::ROBIN);
		self::assertSame(['dnd', '🤒'], $this->shown());
	}

	public function testThePrivacyChoiceOnTheProfileAppliesAtOnce(): void {
		$this->leave('sick', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);
		$controller = $this->configController();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $controller->updatePersonal([ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE => 'yes'])->getStatus());
		self::assertSame(['dnd', '🤒'], $this->shown());

		$response = $controller->updatePersonal([ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE => true]);
		self::assertTrue($response->getData()['sickAsOutOfOffice']);
		self::assertSame(['dnd', '🛑'], $this->shown());

		$controller->updatePersonal([ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE => false]);
		self::assertSame(['dnd', '🤒'], $this->shown());
	}

	public function testOtherLeaveShowsAsOutOfOffice(): void {
		$this->leave('parental', LeaveRequest::STATUS_APPROVED);

		$this->presence()->reconcile(self::ROBIN);

		self::assertSame(['dnd', '🛑'], $this->shown());
	}

	public function testAStatusThePersonPicksDuringTheLeaveStaysTheirs(): void {
		$request = $this->leave('annual', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);
		// As the status menu does it
		$statuses = Server::get(StatusService::class);
		$statuses->removeBackupUserStatus(self::ROBIN);
		$statuses->setCustomMessage(self::ROBIN, '🎉', 'Back early', null);

		$this->presence()->reconcile(self::ROBIN);
		self::assertSame('🎉', $this->shown()[1], 'not replaced while the leave lasts');

		$this->setStatus($request, LeaveRequest::STATUS_CANCELLED);
		$this->presence()->reconcile(self::ROBIN);
		self::assertSame('🎉', $this->shown()[1], 'not reverted after it');
	}

	public function testSwitchingBetweenOnlineAndAwayDuringTheLeaveLeavesNoLeaveStatusBehind(): void {
		$request = $this->leave('annual', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);
		// As the status menu does it: the backup goes, the message of the leave stays
		$statuses = Server::get(StatusService::class);
		$statuses->removeBackupUserStatus(self::ROBIN);
		$statuses->setStatus(self::ROBIN, IUserStatus::AWAY, null, true);
		self::assertSame(['away', '🌴'], $this->shown());

		$this->setStatus($request, LeaveRequest::STATUS_CANCELLED);
		$this->presence()->reconcile(self::ROBIN);

		// Without a backup, older servers keep the status the user picked, minus
		// the leave; since server#63151 the status goes altogether.
		$status = Server::get(IManager::class)->getUserStatuses([self::ROBIN])[self::ROBIN] ?? null;
		if ($status !== null) {
			self::assertSame(['away', null, null], [$status->getStatus(), $status->getIcon(), $status->getMessage()]);
		}
	}

	public function testALeaveStatusAnotherAutomationRevertedIsSetAgain(): void {
		// Somebody who never picked a status: user_status only tracks them as online
		$statuses = Server::get(StatusService::class);
		$statuses->removeUserStatus(self::ROBIN);
		$statuses->setStatus(self::ROBIN, IUserStatus::ONLINE, null, false);
		$this->leave('unpaid', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);
		self::assertSame(['dnd', '🛑'], $this->shown());

		// As the office hours automation does while no out-of-office is in effect
		$statuses->revertUserStatus(self::ROBIN, IUserStatus::MESSAGE_OUT_OF_OFFICE);
		self::assertSame(['online', null], $this->shown());
		$this->presence()->reconcile(self::ROBIN);

		self::assertSame(['dnd', '🛑'], $this->shown());
	}

	public function testAStatusOfTheirOwnThatCameBackIsNotReplacedAgain(): void {
		$this->leave('unpaid', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);
		self::assertSame(['dnd', '🛑'], $this->shown());

		// Reverted to the status they had: nothing tells it from one they just picked
		Server::get(StatusService::class)->revertUserStatus(self::ROBIN, IUserStatus::MESSAGE_OUT_OF_OFFICE);
		$this->presence()->reconcile(self::ROBIN);

		self::assertSame(['online', '🏡', 'Working from home'], $this->shown(true));
	}

	public function testSwitchingTheSettingOffRemovesWhatTheAppSet(): void {
		$this->leave('annual', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);

		Server::get(IAppConfig::class)->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_PRESENCE_SYNC, false);
		$this->presence()->reconcileAll();

		self::assertSame(['online', '🏡', 'Working from home'], $this->shown(true));
		self::assertNull(Server::get(PresenceMapper::class)->findOrNew(self::ROBIN)->getId());
	}

	public function testSomebodyWithoutAStatusOfTheirOwnIsLeftWithNone(): void {
		Server::get(StatusService::class)->removeUserStatus(self::ROBIN);
		$request = $this->leave('annual', LeaveRequest::STATUS_APPROVED);
		$this->presence()->reconcile(self::ROBIN);
		self::assertSame(['dnd', '🌴'], $this->shown());

		$this->setStatus($request, LeaveRequest::STATUS_CANCELLED);
		$this->presence()->reconcile(self::ROBIN);

		self::assertSame([], Server::get(IManager::class)->getUserStatuses([self::ROBIN]));
	}

	private function configController(): ConfigController {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get(self::ROBIN));
		return new ConfigController('absence', Server::get(IRequest::class), self::ROBIN, Server::get(ConfigService::class),
			Server::get(PersonalDefaultsService::class), Server::get(EmployeeService::class),
			Server::get(SessionService::class), Server::get(IFactory::class)->get('absence'), Server::get(LoggerInterface::class), Server::get(PresenceService::class), Server::get(PermissionService::class));
	}

	private function presence(): PresenceService {
		return Server::get(PresenceService::class);
	}

	private function leave(string $typeKey, string $status): LeaveRequest {
		$typeId = null;
		foreach (Server::get(LeaveTypeMapper::class)->findAll() as $type) {
			if ($type->getKey() === $typeKey) {
				$typeId = (int)$type->getId();
			}
		}
		self::assertNotNull($typeId, 'seeded type ' . $typeKey);
		$today = Server::get(ClockService::class)->todayFor(self::ROBIN);
		$request = new LeaveRequest();
		$request->setEmployeeUid(self::ROBIN);
		$request->setTypeId($typeId);
		$request->setStartDate((new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d'));
		$request->setEndDate((new \DateTimeImmutable($today))->modify('+2 days')->format('Y-m-d'));
		$request->setWorkingDays(4.0);
		$request->setStatus($status);
		$request->setCreatedAt(new \DateTime());
		$request->setUpdatedAt(new \DateTime());
		$request = Server::get(LeaveRequestMapper::class)->insert($request);
		$this->requestIds[] = (int)$request->getId();
		return $request;
	}

	private function setStatus(LeaveRequest $request, string $status): void {
		$request->setStatus($status);
		Server::get(LeaveRequestMapper::class)->update($request);
	}

	/** @return list<?string> status and icon, and the message when asked */
	private function shown(bool $withMessage = false): array {
		$status = Server::get(IManager::class)->getUserStatuses([self::ROBIN])[self::ROBIN] ?? null;
		self::assertNotNull($status);
		$result = [$status->getStatus(), $status->getIcon()];
		if ($withMessage) {
			$result[] = $status->getMessage();
		}
		return $result;
	}
}
