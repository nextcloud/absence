<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Controller\EmployeeController;
use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\BalanceService;
use OCA\Absence\Service\BatchChangeService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeJsonService;
use OCA\Absence\Service\EmployeeListService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\EntitlementService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\RegionReminderService;
use OCP\AppFramework\Http;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The same changes for many employees at once (§6.5a), against a real server.
 */
class BatchChangeTest extends TestCase {
	private const HR = 'itest-batch-hr';
	private const ROBIN = 'itest-batch-robin';
	private const JOINER = 'itest-batch-joiner';
	private const SAM = 'itest-batch-sam';

	private BatchChangeService $service;
	private bool $createdHrGroup = false;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, 'hr');
		$users = Server::get(IUserManager::class);
		foreach ([self::HR, self::ROBIN, self::JOINER, self::SAM] as $uid) {
			$users->createUser($uid, 'Itest-Password-' . strlen($uid) . 'batch');
		}
		$users->get(self::ROBIN)->setDisplayName('Robin Quillfeather');
		$users->get(self::ROBIN)->setSystemEMailAddress('robin.batch@example.com');
		$users->get(self::JOINER)->setDisplayName('Robin Quillmore');
		$users->get(self::SAM)->setDisplayName('Sâm Exämple');
		$groups = Server::get(IGroupManager::class);
		$this->createdHrGroup = !$groups->groupExists('hr');
		($groups->get('hr') ?? $groups->createGroup('hr'))->addUser($users->get(self::HR));
		$year = $this->year();
		Server::get(EmployeeService::class)->saveContract(self::ROBIN, '2024-03-01', null, [
			['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
		], self::HR);
		Server::get(EmployeeService::class)->saveContract(self::JOINER, $year . '-07-01', null, [
			['from' => $year . '-07-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
		], self::HR);
		$this->service = Server::get(BatchChangeService::class);
	}

	protected function tearDown(): void {
		foreach ([self::HR, self::ROBIN, self::JOINER, self::SAM] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		if ($this->createdHrGroup) {
			Server::get(IGroupManager::class)->get('hr')?->delete();
		}
		Server::get(IAppConfig::class)->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP);
		parent::tearDown();
	}

	public function testPastedLinesFindTheirEmployees(): void {
		$matches = $this->service->match(['Robin Quillfeather', 'robin.batch@example.com', 'quillfeather, robin', '', 'S. Example', 'Robin Quilfeather', 'Robin Quill', 'Nobody Batchtest']);

		self::assertSame([
			['Robin Quillfeather', 'exact', [self::ROBIN]],
			['robin.batch@example.com', 'exact', [self::ROBIN]],
			['quillfeather, robin', 'exact', [self::ROBIN]],
			// An initial, and no accents
			['S. Example', 'close', [self::SAM]],
			// A letter missing
			['Robin Quilfeather', 'close', [self::ROBIN]],
			['Robin Quill', 'ambiguous', [self::ROBIN, self::JOINER]],
			['Nobody Batchtest', 'missing', []],
		], array_map(static fn (array $match): array => [$match['line'], $match['status'], array_column($match['candidates'], 'uid')], $matches));
		// the account itself fits fully, a short form less
		self::assertSame(1.0, $matches[0]['candidates'][0]['score']);
		$close = array_values(array_filter($matches, static fn (array $match): bool => $match['status'] === 'close'))[0];
		self::assertLessThan(1.0, $close['candidates'][0]['score']);
	}

	public function testDisabledAccountsAreNotMatched(): void {
		Server::get(IUserManager::class)->get(self::JOINER)->setEnabled(false);
		Server::get(EmployeeDirectory::class)->forgetDisabled();

		$matches = $this->service->match([self::JOINER, 'Robin Quill']);

		self::assertSame([
			[self::JOINER, []],
			['Robin Quill', [self::ROBIN]],
		], array_map(static fn (array $match): array => [$match['line'], array_column($match['candidates'], 'uid')], $matches));
	}

	public function testAnAdjustmentAddsToWhatEachPersonHas(): void {
		$year = $this->year();
		Server::get(EntitlementService::class)->setForEmployee(self::HR, self::ROBIN, $year, $this->annualTypeId(), ['adjustmentDelta' => 3.0, 'adjustmentNote' => 'Weekend release']);
		$changes = ['adjustment' => ['year' => $year, 'days' => 2, 'note' => 'Community Conference', 'proRata' => false]];

		$plan = $this->service->plan([self::ROBIN, self::SAM], $changes, self::HR);
		self::assertSame([
			[self::ROBIN, [['field' => 'adjustment', 'year' => $year, 'before' => 3.0, 'after' => 5.0, 'note' => 'Community Conference']]],
			[self::SAM, [['field' => 'adjustment', 'year' => $year, 'before' => 0.0, 'after' => 2.0, 'note' => 'Community Conference']]],
		], array_map(static fn (array $change): array => [$change['user'], $change['fields']], $plan['changes']));

		$this->service->apply([self::ROBIN, self::SAM], $changes, self::HR, (string)$plan['fingerprint']);
		self::assertSame(5.0, $this->annual(self::ROBIN, $year)['manualAdjustment']);
		self::assertSame(2.0, $this->annual(self::SAM, $year)['manualAdjustment']);
		$history = Server::get(EntitlementService::class)->historyFor((int)$this->annual(self::ROBIN, $year)['entitlementId']);
		self::assertSame(['Weekend release', 'Community Conference'], array_map(static fn (EntitlementEvent $event): ?string => $event->getNote(), $history));
	}

	public function testProRataGivesTheShareOfTheMonthsEmployed(): void {
		$year = $this->year();
		$changes = ['adjustment' => ['year' => $year, 'days' => 2, 'note' => 'Community Conference', 'proRata' => true]];

		$plan = $this->service->plan([self::ROBIN, self::JOINER], $changes, self::HR);

		// Robin works the whole year, the joiner from July: half of 2 days
		self::assertSame([[self::ROBIN, 2.0], [self::JOINER, 1.0]], array_map(static fn (array $change): array => [$change['user'], $change['fields'][0]['after']], $plan['changes']));
		// Sam works 3 days a week all year: 3/5 of 10 days
		Server::get(EmployeeService::class)->saveContract(self::SAM, '2024-01-01', null, [
			['from' => '2024-01-01', 'weekdays' => [1, 2, 3], 'percent' => 60],
		], self::HR);
		$partTime = $this->service->plan([self::SAM], ['adjustment' => ['year' => $year, 'days' => 10, 'note' => 'Trade fair weekends', 'proRata' => true]], self::HR);
		self::assertSame(6.0, $partTime['changes'][0]['fields'][0]['after']);
		// Nobody is given days of a year they do not work in
		$before = $this->service->plan([self::JOINER], ['adjustment' => ['year' => $year - 1, 'days' => 2, 'note' => 'Community Conference', 'proRata' => true]], self::HR);
		self::assertSame([], $before['changes']);
	}

	public function testTheYearlyAllowanceRegionAndCarryOverRule(): void {
		$year = $this->year();
		$changes = [
			'allowance' => ['year' => $year, 'days' => 32],
			'region' => 'FR',
			'carryOver' => ['policy' => 'none', 'cap' => null, 'expiry' => ''],
		];

		$plan = $this->service->plan([self::ROBIN], $changes, self::HR);
		self::assertSame(['region', 'carryOver', 'vacation'], array_column($plan['changes'][0]['fields'], 'field'));
		$this->service->apply([self::ROBIN], $changes, self::HR, (string)$plan['fingerprint']);

		self::assertSame(32.0, $this->annual(self::ROBIN, $year)['baseDays']);
		self::assertSame('FR', Server::get(ConfigService::class)->getPersonalConfig(self::ROBIN)['holiday_country']);
		self::assertSame('none', Server::get(EmployeeService::class)->carryOverOverride(self::ROBIN)['policy'] ?? null);

		// And back to the company setting
		$back = ['carryOver' => ['policy' => 'company']];
		$this->service->apply([self::ROBIN], $back, self::HR, (string)$this->service->plan([self::ROBIN], $back, self::HR)['fingerprint']);
		self::assertNull(Server::get(EmployeeService::class)->carryOverOverride(self::ROBIN));
	}

	public function testAChangeSinceTheReviewSavesNothing(): void {
		$changes = ['region' => 'FR'];
		$review = $this->controller()->batch([self::ROBIN, self::SAM], $changes, true)->getData();

		// Meanwhile Sam sets their own region code
		Server::get(EmployeeService::class)->saveRegion(self::SAM, 'CZ', self::SAM);

		$response = $this->controller()->batch([self::ROBIN, self::SAM], $changes, false, $review['fingerprint']);
		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		self::assertSame('', Server::get(ConfigService::class)->getPersonalConfig(self::ROBIN)['holiday_country']);
	}

	public function testHrDoNotChangeTheirOwnDays(): void {
		$plan = $this->service->plan([self::HR, self::SAM], ['adjustment' => ['year' => $this->year(), 'days' => 2, 'note' => 'Community Conference', 'proRata' => false]], self::HR);

		self::assertCount(1, $plan['errors']);
		self::assertNull($plan['fingerprint']);
	}

	public function testWrongChangesAreRefused(): void {
		foreach ([
			[[], ['region' => 'FR'], 'Pick at least one person'],
			[[self::SAM], [], 'Pick at least one change'],
			[[self::SAM], ['adjustment' => ['year' => $this->year(), 'days' => 2, 'note' => ' ', 'proRata' => false]], 'The adjustment needs a note saying why'],
		] as [$uids, $changes, $message]) {
			$response = $this->controller()->batch($uids, $changes, true);
			self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
			self::assertSame($message, $response->getData()['message']);
		}
	}

	private function year(): int {
		return Server::get(BalanceService::class)->currentYear();
	}

	private function annualTypeId(): int {
		foreach (Server::get(LeaveTypeMapper::class)->findAll() as $type) {
			if ($type->getKey() === 'annual') {
				return (int)$type->getId();
			}
		}
		self::fail('No annual type');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function annual(string $uid, int $year): array {
		foreach (Server::get(BalanceService::class)->getBalance($uid, $year)['balances'] as $balance) {
			if ($balance['typeKey'] === 'annual') {
				return $balance;
			}
		}
		self::fail('No annual balance');
	}

	private function controller(): EmployeeController {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get(self::HR));
		return new EmployeeController('absence', Server::get(IRequest::class), self::HR, Server::get(IUserManager::class),
			Server::get(IGroupManager::class), Server::get(ISearch::class), Server::get(EmployeeDirectory::class),
			Server::get(EmployeeListService::class), Server::get(EmployeeJsonService::class), Server::get(RegionReminderService::class), Server::get(PermissionService::class),
			Server::get(LoggerInterface::class), Server::get(IFactory::class)->get('absence'), Server::get(CoverageService::class), $this->service);
	}
}
