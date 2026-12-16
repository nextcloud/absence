<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\Command\ImportEmployees;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Controller\EmployeeController;
use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Db\EntitlementEventMapper;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Exception\ValidationException;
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
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Test\Util\User\Dummy;

/**
 * Employees as one JSON list (§6.5), against a real server.
 */
class EmployeeJsonTest extends TestCase {
	private const HR = 'itest-json-hr';
	private const MANAGER = 'itest-json-mgr';
	private const ROBIN = 'itest-json-robin';
	private const SAM = 'itest-json-sam';
	private const GUEST = 'itest-json-guest';

	private EmployeeJsonService $service;
	/** @var list<CriticalActionPerformedEvent> */
	private array $audit = [];
	private ?Dummy $guests = null;

	private bool $createdHrGroup = false;

	protected function setUp(): void {
		parent::setUp();
		// No group holds the HR role until one is chosen (§12)
		Server::get(IAppConfig::class)->setValueString(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP, 'hr');
		$users = Server::get(IUserManager::class);
		foreach ([self::HR, self::MANAGER, self::ROBIN, self::SAM] as $uid) {
			$users->createUser($uid, 'Itest-Password-' . strlen($uid) . 'json');
		}
		$users->get(self::ROBIN)->setDisplayName('Robin Sample');
		$users->get(self::ROBIN)->setSystemEMailAddress('robin.json@example.com');
		$users->get(self::SAM)->setDisplayName('Sam Example');
		$users->get(self::ROBIN)->setManagerUids([self::MANAGER]);
		$groups = Server::get(IGroupManager::class);
		$this->createdHrGroup = !$groups->groupExists('hr');
		($groups->get('hr') ?? $groups->createGroup('hr'))->addUser($users->get(self::HR));
		Server::get(ConfigService::class)->setPersonalValues(self::ROBIN, [ConfigLexicon::KEY_HOLIDAY_COUNTRY => 'DE']);
		Server::get(ConfigService::class)->setPersonalValues(self::ROBIN, [ConfigLexicon::KEY_HOLIDAY_REGION => 'BY']);
		Server::get(EmployeeService::class)->saveContract(self::ROBIN, '2024-03-01', null, [
			['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
		], self::HR);
		Server::get(IEventDispatcher::class)->addListener(CriticalActionPerformedEvent::class, function (CriticalActionPerformedEvent $event): void {
			$this->audit[] = $event;
		});
		$this->service = Server::get(EmployeeJsonService::class);
	}

	protected function tearDown(): void {
		foreach ([self::HR, self::MANAGER, self::ROBIN, self::SAM] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		if ($this->guests !== null) {
			Server::get(IUserManager::class)->removeBackend($this->guests);
		}
		if ($this->createdHrGroup) {
			Server::get(IGroupManager::class)->get('hr')?->delete();
		}
		Server::get(IAppConfig::class)->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_HR_GROUP);
		parent::tearDown();
	}

	public function testTheExportImportsAgainWithoutChanges(): void {
		$entries = $this->service->export();
		$robin = $this->entry($entries, self::ROBIN);
		self::assertSame(['user' => self::ROBIN, 'name' => 'Robin Sample', 'region' => 'DE-BY', 'start' => '2024-03-01', 'end' => null,
			'contract' => [['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]],
			'carryOver' => null,
			'vacation' => []], $robin);
		self::assertNull($this->entry($entries, self::SAM)['region']);

		$plan = $this->service->plan(EmployeeJsonService::format($entries));

		self::assertSame([], $plan['errors']);
		self::assertSame([], $plan['changes']);
		self::assertSame(count($entries), $plan['unchanged']);
	}

	public function testAnEntryReplacesRegionDatesAndContractWithHrAsTheAuthor(): void {
		$json = $this->json([
			['user' => 'robin.json@example.com', 'name' => 'ignored', 'region' => 'fr', 'start' => '2024-03-01', 'end' => '2027-06-30',
				'contract' => [
					['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
					['from' => '2027-01-01', 'weekdays' => [4, 1, 2, 3], 'percent' => 80],
				]],
		]);

		$plan = $this->service->plan($json);
		self::assertSame(self::ROBIN, $plan['changes'][0]['user']);
		self::assertSame(['region', 'end', 'contract'], array_column($plan['changes'][0]['fields'], 'field'));
		self::assertSame(['DE-BY', 'FR'], [$plan['changes'][0]['fields'][0]['before'], $plan['changes'][0]['fields'][0]['after']]);
		$historyBefore = count(Server::get(EmployeeService::class)->history(self::ROBIN));

		$this->apply($json);

		$employees = Server::get(EmployeeService::class);
		self::assertSame([1, 2, 3, 4], $employees->weekdaysOn(self::ROBIN, '2027-02-01'));
		self::assertSame('2027-06-30', $employees->getContract(self::ROBIN)['end']);
		self::assertSame(['holiday_country' => 'FR', 'holiday_region' => ''], Server::get(ConfigService::class)->getPersonalConfig(self::ROBIN));
		$history = array_slice($employees->history(self::ROBIN), 0, count($employees->history(self::ROBIN)) - $historyBefore);
		self::assertEqualsCanonicalizing(['contract', 'region'], array_column($history, 'field'));
		self::assertSame([self::HR, self::HR], array_column($history, 'actor'));
		$messages = array_map(static fn (CriticalActionPerformedEvent $e): array => [$e->getLogMessage(), $e->getParameters()], $this->audit);
		self::assertContains(['Contract of %s changed by %s', ['uid' => self::ROBIN, 'actor' => self::HR]], $messages);
		self::assertContains(['Region code of %s changed by %s', ['uid' => self::ROBIN, 'actor' => self::HR]], $messages);
	}

	public function testACarryOverRuleIsSetKeptAndTakenBack(): void {
		$entry = ['user' => self::ROBIN, 'region' => 'DE-BY', 'start' => '2024-03-01', 'end' => null,
			'contract' => [['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]];
		$rule = ['policy' => 'capped', 'cap' => 10.0, 'expiry' => '06-30'];
		$exported = fn (): mixed => $this->entry($this->service->export(), self::ROBIN)['carryOver'];

		$json = $this->json([[...$entry, 'carryOver' => ['policy' => 'capped', 'cap' => 10, 'expiry' => '06-30']]]);
		self::assertSame([['field' => 'carryOver', 'before' => null, 'after' => $rule]], $this->service->plan($json)['changes'][0]['fields']);
		$this->apply($json);
		self::assertSame($rule, $exported());
		self::assertSame([], $this->service->plan(EmployeeJsonService::format($this->service->export()))['changes']);

		// An entry without it keeps the rule: lists from before it existed still import
		$this->apply($this->json([$entry]));
		self::assertSame($rule, $exported());

		$this->apply($this->json([[...$entry, 'carryOver' => null]]));
		self::assertNull($exported());
		$history = array_slice(Server::get(EmployeeService::class)->history(self::ROBIN), 0, 2);
		self::assertSame([['carryover', self::HR], ['carryover', self::HR]], array_map(static fn (array $change): array => [$change['field'], $change['actor']], $history));
		self::assertSame([null, ['policy' => 'capped', 'cap' => 10.0, 'expiry' => '06-30']], [$history[0]['after'], array_diff_key($history[0]['before'] ?? [], ['from' => true])]);
		$messages = array_map(static fn (CriticalActionPerformedEvent $e): array => [$e->getLogMessage(), $e->getParameters()], $this->audit);
		self::assertContains(['Carry-over rule of %s changed by %s', ['uid' => self::ROBIN, 'actor' => self::HR]], $messages);
	}

	public function testAWrongCarryOverRuleIsReported(): void {
		$plan = $this->service->plan($this->json([
			['user' => self::ROBIN, 'region' => 'DE-BY', 'start' => '2024-03-01', 'end' => null, 'contract' => [], 'carryOver' => ['policy' => 'capped', 'expiry' => '02-30']],
		]));

		self::assertCount(1, $plan['errors']);
		self::assertStringStartsWith('Robin Sample: ', $plan['errors'][0]['message']);
	}

	public function testAnOversizedListIsRefusedBeforeReading(): void {
		$plan = $this->service->plan('[' . str_repeat(' ', 5 * 1024 * 1024) . ']');

		self::assertSame(['The list is too large: at most 5 MB'], array_column($plan['errors'], 'message'));
	}

	public function testVacationDaysAreSetForTheYearsListedOnly(): void {
		$year = $this->year();
		$default = Server::get(ConfigService::class)->getDefaultEntitlement();
		$entry = ['user' => self::ROBIN, 'region' => 'DE-BY', 'start' => '2024-03-01', 'end' => null,
			'contract' => [['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]];

		$json = $this->json([[...$entry, 'vacation' => [(string)$year => 24, (string)($year + 1) => 20]]]);
		self::assertSame([
			['field' => 'vacation', 'year' => $year, 'before' => $default, 'after' => 24.0, 'stored' => false],
			['field' => 'vacation', 'year' => $year + 1, 'before' => $default, 'after' => 20.0, 'stored' => false],
		], $this->service->plan($json)['changes'][0]['fields']);
		$this->apply($json);

		// Leaving this year out keeps its days
		$this->apply($this->json([[...$entry, 'vacation' => [(string)($year + 1) => 22]]]));

		self::assertSame(24.0, $this->annual($year)['baseDays']);
		self::assertSame(22.0, $this->annual($year + 1)['baseDays']);
		self::assertSame([$year => 24.0, $year + 1 => 22.0], $this->entry($this->service->export(), self::ROBIN)['vacation']);
	}

	public function testDaysListedAtTheDefaultAreStored(): void {
		$year = $this->year();
		$default = Server::get(ConfigService::class)->getDefaultEntitlement();
		$entry = ['user' => self::ROBIN, 'region' => 'DE-BY', 'start' => '2024-03-01', 'end' => null,
			'contract' => [['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]];
		$json = $this->json([[...$entry, 'vacation' => [(string)$year => (int)$default]]]);

		self::assertSame(
			[['field' => 'vacation', 'year' => $year, 'before' => $default, 'after' => $default, 'stored' => false]],
			$this->service->plan($json)['changes'][0]['fields'],
		);
		$this->apply($json);

		self::assertNotNull($this->annual($year)['entitlementId']);
		self::assertSame([$year => $default], $this->entry($this->service->export(), self::ROBIN)['vacation']);
		self::assertSame([], $this->service->plan($json)['changes']);
	}

	public function testAnAdjustmentNeedsANoteAndImportsAgainWithoutChanges(): void {
		$year = $this->year();
		$entry = ['user' => self::ROBIN, 'region' => 'DE-BY', 'start' => '2024-03-01', 'end' => null,
			'contract' => [['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]];
		$adjust = fn (array $adjustment): string => $this->json([[...$entry, 'adjustment' => [(string)$year => $adjustment]]]);

		self::assertSame(['Robin Sample: the adjustment of ' . $year . ' needs a "note" saying why'], array_column($this->service->plan($adjust(['days' => 2]))['errors'], 'message'));

		$this->apply($adjust(['days' => 2, 'note' => 'Community event']));
		self::assertSame(2.0, $this->annual($year)['manualAdjustment']);
		// The export lists it and imports again as it is, the note being in the history
		$entries = $this->service->export();
		self::assertSame([$year => ['days' => 2.0]], $this->entry($entries, self::ROBIN)['adjustment']);
		self::assertSame([], $this->service->plan(EmployeeJsonService::format($entries))['changes']);

		// A new figure replaces it, applied as the difference
		$json = $adjust(['days' => 3, 'note' => 'Company week']);
		self::assertSame([['field' => 'adjustment', 'year' => $year, 'before' => 2.0, 'after' => 3.0, 'note' => 'Company week']], $this->service->plan($json)['changes'][0]['fields']);
		$this->apply($json);
		$history = Server::get(EntitlementService::class)->historyFor((int)$this->annual($year)['entitlementId']);
		self::assertSame(['Community event', 'Company week'], array_map(static fn (EntitlementEvent $event): ?string => $event->getNote(), $history));
		self::assertSame(3.0, $this->annual($year)['manualAdjustment']);
	}

	public function testAYearOutsideTheContractHasNoDefaultDays(): void {
		$year = $this->year();
		$default = Server::get(ConfigService::class)->getDefaultEntitlement();
		$start = ($year + 1) . '-03-01';
		$entry = ['user' => self::SAM, 'region' => null, 'start' => $start, 'end' => null,
			'contract' => [['from' => $start, 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]];
		Server::get(EmployeeService::class)->saveContract(self::SAM, $start, null, $entry['contract'], self::HR);
		$balance = array_values(array_filter(
			Server::get(BalanceService::class)->getBalance(self::SAM, $year)['balances'],
			static fn (array $balance): bool => $balance['typeKey'] === 'annual',
		));

		// Like the balance, which gives no default before the start date
		self::assertSame(0.0, $balance[0]['entitlement']);
		$entries = $this->service->export();
		self::assertSame([], $this->entry($entries, self::SAM)['vacation']);
		self::assertSame([], $this->service->plan(EmployeeJsonService::format($entries))['changes']);

		// The default days are a change for that year, not what is there
		self::assertSame(
			[['field' => 'vacation', 'year' => $year, 'before' => 0.0, 'after' => $default, 'stored' => false]],
			$this->service->plan($this->json([[...$entry, 'vacation' => [(string)$year => (int)$default]]]))['changes'][0]['fields'],
		);
	}

	public function testHrDoesNotSetTheirOwnVacationDays(): void {
		$year = $this->year();
		$entry = ['user' => self::HR, 'region' => null, 'start' => null, 'end' => null, 'contract' => []];
		$own = $this->json([[...$entry, 'vacation' => [(string)$year => 40]]]);
		$message = self::HR . ': somebody else from HR has to change your own vacation days';

		$plan = $this->controller(self::HR)->importJson($own, true)->getData();
		self::assertSame([$message], array_column($plan['errors'], 'message'));
		self::assertSame(422, $this->controller(self::HR)->importJson($own, false)->getStatus());
		self::assertSame([], Server::get(EntitlementMapper::class)->findForEmployee(self::HR, $year));

		// The same list without a change to them goes through
		$unchanged = $this->json([[...$entry, 'vacation' => [(string)$year => Server::get(ConfigService::class)->getDefaultEntitlement()]]]);
		self::assertSame([], $this->controller(self::HR)->importJson($unchanged, true)->getData()['errors']);
	}

	public function testWrongVacationDaysAreReported(): void {
		$year = $this->year();
		$entry = ['user' => self::SAM, 'region' => null, 'start' => null, 'end' => null, 'contract' => []];
		$errors = static fn (array $vacation): array => array_column(Server::get(EmployeeJsonService::class)->plan(json_encode([[...$entry, 'vacation' => $vacation]]))['errors'], 'message');

		self::assertSame(['Sam Example: vacation days can be set for 2000 to ' . ($year + 1) . ', not 1999'], $errors(['1999' => 10]));
		self::assertSame(['Sam Example: vacation days can be set for 2000 to ' . ($year + 1) . ', not ' . ($year + 2)], $errors([(string)($year + 2) => 10]));
		self::assertSame(['Sam Example: the vacation days of ' . $year . ' are a whole number of days, like 30'], $errors([(string)$year => -1]));
		self::assertSame(['Sam Example: the vacation days of ' . $year . ' are a whole number of days, like 30'], $errors([(string)$year => 27.5]));
		self::assertSame(['Sam Example: the vacation days of ' . $year . ' are a whole number of days, like 30'], $errors([(string)$year => '30']));
		self::assertSame(['Sam Example: "vacation" is the days per year, like {"2026": 30}'], $errors([30]));
	}

	public function testVacationDaysOfPastYearsImport(): void {
		// HR sets 0 for the years before the figures they trust, back to the start date
		$json = $this->json([['user' => self::SAM, 'region' => null, 'start' => null, 'end' => null, 'contract' => [], 'vacation' => ['2016' => 0, '2017' => 0]]]);

		$this->apply($json);

		$days = array_map(static fn (int $year): array => array_map(static fn ($e): float => $e->getBaseDays(), Server::get(EntitlementMapper::class)->findForEmployee(self::SAM, $year)), [2016, 2017]);
		self::assertSame([[0.0], [0.0]], $days);
	}

	public function testANumericUserIdImports(): void {
		$users = Server::get(IUserManager::class);
		$users->createUser('90417', 'Itest-Password-numeric-json');
		try {
			$this->apply($this->json([
				['user' => '90417', 'region' => 'FR', 'start' => '2026-01-01', 'end' => null, 'contract' => []],
			]));

			self::assertSame('2026-01-01', Server::get(EmployeeService::class)->getContract('90417')['start']);
		} finally {
			$users->get('90417')?->delete();
		}
	}

	public function testNothingIsWrittenWhileOneEntryIsWrong(): void {
		$json = $this->json([
			['user' => self::SAM, 'region' => 'DE_BY', 'start' => null, 'end' => null, 'contract' => []],
			['user' => 'itest-json-nobody', 'region' => null, 'start' => null, 'end' => null, 'contract' => []],
		]);

		$plan = $this->service->plan($json);
		self::assertSame([], $plan['changes']);
		self::assertSame([['line' => 9, 'entry' => 2, 'message' => 'itest-json-nobody is not a user']], $plan['errors']);

		try {
			$this->apply($json);
			self::fail('The import went through');
		} catch (ValidationException) {
		}
		self::assertSame('', Server::get(ConfigService::class)->getPersonalConfig(self::SAM)['holiday_country']);

		// The same list without the wrong entry writes, reading DE_BY as DE-BY
		$this->apply($this->json([['user' => self::SAM, 'region' => 'DE_BY', 'start' => null, 'end' => null, 'contract' => []]]));
		self::assertSame(['holiday_country' => 'DE', 'holiday_region' => 'BY'], Server::get(ConfigService::class)->getPersonalConfig(self::SAM));
	}

	public function testDuplicatesAndBadValuesAreReportedWithTheirLine(): void {
		$entry = ['region' => null, 'start' => null, 'end' => null, 'contract' => []];
		$json = $this->json([
			['user' => self::ROBIN, ...$entry],
			['user' => 'robin.json@example.com', ...$entry],
			['user' => self::SAM, ...$entry, 'contract' => [
				['from' => '2026-07-01', 'weekdays' => [1, 2, 3, 4], 'percent' => 80],
				['from' => '2026-07-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
			]],
			['user' => self::MANAGER, ...$entry, 'region' => '*'],
			['user' => self::HR, 'region' => null, 'start' => '2026-02-30', 'end' => null, 'contract' => []],
			['user' => self::HR],
		]);

		$errors = $this->service->plan($json)['errors'];

		self::assertSame([2, 3, 4, 5, 6], array_column($errors, 'entry'));
		// Each entry opens on the line before its "user"
		$lines = explode("\n", $json);
		$opening = static fn (int $nth): int => array_keys(array_filter($lines, static fn (string $line): bool => str_contains($line, '"user"')))[$nth - 1];
		self::assertSame(array_map($opening, [2, 3, 4, 5, 6]), array_column($errors, 'line'));
		self::assertSame('robin.json@example.com is already in entry 1', $errors[0]['message']);
		self::assertSame('Sam Example: Two changes start on 2026-07-01', $errors[1]['message']);
		self::assertStringStartsWith(self::MANAGER . ': * is for public holidays everywhere', $errors[2]['message']);
		self::assertSame(self::HR . ': Dates are written YYYY-MM-DD', $errors[3]['message']);
		self::assertStringStartsWith(self::HR . ': "region" is missing', $errors[4]['message']);
	}

	public function testGuestsAreNotEmployees(): void {
		if (!class_exists(Dummy::class)) {
			self::markTestSkipped('The server test helpers are not installed.');
		}
		$this->guests = new class extends Dummy {
			#[\Override]
			public function getBackendName(): string {
				return 'Guests';
			}
		};
		$this->guests->createUser(self::GUEST, 'Itest-Password-guest');
		Server::get(IUserManager::class)->registerBackend($this->guests);

		$errors = $this->service->plan($this->json([['user' => self::GUEST, 'region' => 'DE', 'start' => null, 'end' => null, 'contract' => []]]))['errors'];

		self::assertSame(self::GUEST . ' is not an employee', $errors[0]['message']);
		self::assertNotContains(self::GUEST, array_column($this->service->export(), 'user'));
	}

	public function testAChangeSinceTheReviewIsNotOverwritten(): void {
		// HR edits Robin's end date in the whole list; Sam's entry stays as exported
		$entries = $this->service->export();
		$entries = array_map(static fn (array $entry): array => $entry['user'] === self::ROBIN ? [...$entry, 'end' => '2027-06-30'] : $entry, $entries);
		$json = EmployeeJsonService::format($entries);
		$review = $this->controller(self::HR)->importJson($json, true)->getData();
		self::assertSame([self::ROBIN], array_column($review['changes'], 'user'));

		// Meanwhile Sam sets their region code, which the list would set back to none
		Server::get(EmployeeService::class)->saveRegion(self::SAM, 'FR', self::SAM);

		$response = $this->controller(self::HR)->importJson($json, false, $review['fingerprint']);

		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		self::assertSame('Nothing was saved: the data of these employees changed since your review. Review the changes again.', $response->getData()['message']);
		self::assertSame('FR', Server::get(ConfigService::class)->getPersonalConfig(self::SAM)['holiday_country']);
		self::assertNull(Server::get(EmployeeService::class)->getContract(self::ROBIN)['end']);

		// Reviewing again shows what the list would undo, and applies with the new fingerprint
		$again = $this->controller(self::HR)->importJson($json, true)->getData();
		self::assertNotSame($review['fingerprint'], $again['fingerprint']);
		self::assertSame([self::ROBIN, self::SAM], array_column($again['changes'], 'user'));
		self::assertSame(Http::STATUS_OK, $this->controller(self::HR)->importJson($json, false, $again['fingerprint'])->getStatus());
	}

	public function testOnlyTheReviewedListIsApplied(): void {
		$reviewed = $this->json([['user' => self::SAM, 'region' => 'FR', 'start' => null, 'end' => null, 'contract' => []]]);
		$other = $this->json([['user' => self::SAM, 'region' => 'CZ', 'start' => null, 'end' => null, 'contract' => []]]);
		$fingerprint = $this->service->plan($reviewed, self::HR)['fingerprint'];

		self::assertSame(Http::STATUS_CONFLICT, $this->controller(self::HR)->importJson($other, false, $fingerprint)->getStatus());
		// Applying without a review is refused the same way
		self::assertSame(Http::STATUS_CONFLICT, $this->controller(self::HR)->importJson($reviewed, false)->getStatus());
		self::assertSame('', Server::get(ConfigService::class)->getPersonalConfig(self::SAM)['holiday_country']);
	}

	public function testOccSetsVacationDaysWithoutAnActor(): void {
		$file = tempnam(sys_get_temp_dir(), 'itest-employees');
		file_put_contents($file, $this->json([['user' => self::SAM, 'region' => null, 'start' => null, 'end' => null, 'contract' => [], 'vacation' => [(string)$this->year() => 24]]]));
		$tester = new CommandTester(Server::get(ImportEmployees::class));

		self::assertSame(0, $tester->execute(['file' => $file]));
		unlink($file);
		$history = Server::get(EntitlementEventMapper::class)->findForEmployee(self::SAM);
		self::assertSame([24.0], array_map(static fn (EntitlementEvent $e): float => $e->getNewValue(), $history));
		self::assertNull($history[0]->getActorUid());
	}

	public function testOccDryRunWritesNothing(): void {
		$file = tempnam(sys_get_temp_dir(), 'itest-employees');
		file_put_contents($file, $this->json([['user' => self::SAM, 'region' => 'CZ', 'start' => '2026-09-01', 'end' => null, 'contract' => []]]));
		$tester = new CommandTester(Server::get(ImportEmployees::class));

		self::assertSame(0, $tester->execute(['file' => $file, '--dry-run' => true]));
		self::assertStringContainsString('Dry run: 1 employees would change', $tester->getDisplay());
		self::assertSame('', Server::get(ConfigService::class)->getPersonalConfig(self::SAM)['holiday_country']);
		self::assertNull(Server::get(EmployeeService::class)->getContract(self::SAM)['start']);

		self::assertSame(0, $tester->execute(['file' => $file]));
		unlink($file);
		self::assertSame('CZ', Server::get(ConfigService::class)->getPersonalConfig(self::SAM)['holiday_country']);
		self::assertSame([null, null], array_column(Server::get(EmployeeService::class)->history(self::SAM), 'actor'));
	}

	/**
	 * @param list<array<string, mixed>> $entries
	 * @return array<string, mixed>
	 */
	private function entry(array $entries, string $uid): array {
		foreach ($entries as $entry) {
			if ($entry['user'] === $uid) {
				return $entry;
			}
		}
		self::fail("$uid is not in the export");
	}

	/**
	 * Reviews the list and applies it as HR.
	 *
	 * @return array<string, mixed>
	 */
	private function apply(string $json): array {
		return $this->service->import($json, self::HR, (string)$this->service->plan($json, self::HR)['fingerprint']);
	}

	private function year(): int {
		return Server::get(BalanceService::class)->currentYear();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function annual(int $year): array {
		foreach (Server::get(BalanceService::class)->getBalance(self::ROBIN, $year)['balances'] as $balance) {
			if ($balance['typeKey'] === 'annual') {
				return $balance;
			}
		}
		self::fail('No annual balance');
	}

	/**
	 * @param list<array<string, mixed>> $entries
	 */
	private function json(array $entries): string {
		return json_encode($entries, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
	}

	private function controller(string $uid): EmployeeController {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
		return new EmployeeController('absence', Server::get(IRequest::class), $uid, Server::get(IUserManager::class),
			Server::get(IGroupManager::class), Server::get(ISearch::class), Server::get(EmployeeDirectory::class),
			Server::get(EmployeeListService::class), $this->service, Server::get(RegionReminderService::class), Server::get(PermissionService::class),
			Server::get(LoggerInterface::class), Server::get(IFactory::class)->get('absence'), Server::get(CoverageService::class), Server::get(BatchChangeService::class));
	}
}
