<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EntitlementService;
use OCA\Absence\Service\ProfileService;
use OCA\Absence\Service\TimelineService;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Someone's timeline against a real server (§6.4a): a change of their vacation
 * days shows in it and in their profile history, the note only to HR, and the
 * profile history only to the person and HR.
 */
class TimelineTest extends TestCase {
	private const EMPLOYEE = 'itest-timeline-emp';
	private const MANAGER = 'itest-timeline-mgr';
	private const COLLEAGUE = 'itest-timeline-colleague';
	private const HR = 'itest-timeline-hr';
	private const HR_GROUP = 'itest-timeline-hr';

	private int $year;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, self::HR_GROUP);
		$users = Server::get(IUserManager::class);
		foreach ([self::EMPLOYEE, self::MANAGER, self::COLLEAGUE, self::HR] as $i => $uid) {
			$users->createUser($uid, 'Itest-Password-timeline-' . $i);
		}
		$groups = Server::get(IGroupManager::class);
		($groups->get(self::HR_GROUP) ?? $groups->createGroup(self::HR_GROUP))->addUser($users->get(self::HR));
		Server::get(IUserSession::class)->setUser(null);
		$users->get(self::EMPLOYEE)->setManagerUids([self::MANAGER]);
		$this->year = (int)date('Y');

		$annual = array_values(array_filter(
			Server::get(LeaveTypeMapper::class)->findAll(),
			static fn (LeaveType $type): bool => $type->getKey() === LeaveType::ANNUAL_KEY,
		))[0];
		Server::get(EntitlementService::class)->setForEmployee(self::HR, self::EMPLOYEE, $this->year, (int)$annual->getId(), [
			'baseDays' => 30.0,
			'adjustmentDelta' => 2.0,
			'adjustmentNote' => 'Community conference',
		]);
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		foreach ([self::EMPLOYEE, self::MANAGER, self::COLLEAGUE, self::HR] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		Server::get(IGroupManager::class)->get(self::HR_GROUP)?->delete();
		Server::get(IAppConfig::class)->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP);
		parent::tearDown();
	}

	public function testAnAdjustmentIsInTheProfileHistoryWithItsLeaveType(): void {
		$history = Server::get(ProfileService::class)->get(self::HR, self::EMPLOYEE)['history'] ?? [];
		$adjustments = array_values(array_filter($history, static fn (array $change): bool => $change['field'] === 'entitlement' && $change['after']['figure'] === 'manual_adjustment'));

		self::assertCount(1, $adjustments);
		self::assertSame(0.0, $adjustments[0]['before']['days']);
		self::assertSame(2.0, $adjustments[0]['after']['days']);
		self::assertSame($this->year, $adjustments[0]['after']['year']);
		self::assertNotSame('', $adjustments[0]['after']['typeLabel']);
		self::assertSame(self::HR, $adjustments[0]['actor']);
	}

	public function testHrSeesTheNoteAndTheProfileChanges(): void {
		$timeline = Server::get(TimelineService::class)->forEmployee(self::HR, self::EMPLOYEE, $this->year);

		$vacation = $this->adjustments($timeline);
		self::assertCount(1, $vacation);
		self::assertSame('Community conference', $vacation[0]['note']);
		$profile = array_values(array_filter($timeline, static fn (array $entry): bool => $entry['kind'] === 'profile'));
		self::assertNotSame([], $profile, 'the manager change is a profile change');
		foreach ($profile as $entry) {
			self::assertNotSame('entitlement', $entry['change']['field'], 'vacation days show once, as vacation entries');
		}
	}

	public function testTheManagerSeesTheVacationDaysWithoutNoteOrProfile(): void {
		$timeline = Server::get(TimelineService::class)->forEmployee(self::MANAGER, self::EMPLOYEE, $this->year);

		$vacation = $this->adjustments($timeline);
		self::assertCount(1, $vacation);
		self::assertNull($vacation[0]['note']);
		self::assertSame([], array_filter($timeline, static fn (array $entry): bool => $entry['kind'] === 'profile'));
	}

	public function testAColleagueMayNotSeeIt(): void {
		$this->expectException(ForbiddenException::class);
		Server::get(TimelineService::class)->forEmployee(self::COLLEAGUE, self::EMPLOYEE, $this->year);
	}

	public function testAnotherYearIsEmpty(): void {
		self::assertSame([], $this->adjustments(Server::get(TimelineService::class)->forEmployee(self::HR, self::EMPLOYEE, $this->year - 1)));
	}

	/**
	 * @param list<array<string, mixed>> $timeline
	 * @return list<array<string, mixed>>
	 */
	private function adjustments(array $timeline): array {
		return array_values(array_filter($timeline, static fn (array $entry): bool => $entry['kind'] === 'vacation' && $entry['figure'] === 'manual_adjustment'));
	}
}
