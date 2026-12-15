<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\Entitlement;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\ValidationException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Everybody's region code, start and end date, contract, carry-over rule,
 * vacation days and adjustments as one JSON list HR edits and imports again (§6.5). An entry
 * replaces what it names for that employee; employees not in the list are left
 * alone, and so are the years an entry's vacation days or adjustments leave out and the
 * carry-over rule of an entry without one. The import checks every
 * entry first and writes nothing while one is wrong, and every change goes
 * through {@see EmployeeService}, which keeps the history and the audit log.
 * The review hands out a fingerprint of what it compared, and the import
 * refuses when that is no longer what is stored.
 *
 * @psalm-import-type Contract from EmployeeService
 * @psalm-import-type Period from EmployeeService
 * @psalm-import-type CarryOverOverrideValues from EmployeeService
 * @psalm-type Entry = array{user: string, name: string, region: ?string, start: ?string, end: ?string, contract: list<Period>, carryOver: ?CarryOverOverrideValues, vacation: array<int, float>, adjustment?: array<int, array{days: float}>}
 * @psalm-type Change = array{user: string, name: string, line: ?int, fields: list<array{field: 'region'|'start'|'end', before: ?string, after: ?string}|array{field: 'contract', before: list<Period>, after: list<Period>}|array{field: 'vacation'|'adjustment', year: int, before: float, after: float, note?: string, stored?: bool}|array{field: 'carryOver', before: ?CarryOverOverrideValues, after: ?CarryOverOverrideValues}>}
 * @psalm-type Wanted = array{region: string, contract: Contract, carryOver: CarryOverOverrideValues|null|false, vacation: array<int, float>, adjustment: array<int, array{days: float, note: string}>}
 * @psalm-type Write = array{contract: ?Contract, region: ?string, carryOver: CarryOverOverrideValues|null|false, vacation: array<int, float>, adjustment: array<int, array{delta: float, note: string}>}
 * @psalm-type Problem = array{line: ?int, entry: ?int, message: string}
 * @psalm-type Plan = array{changes: list<Change>, unchanged: int, errors: list<Problem>, fingerprint: ?string}
 */
class EmployeeJsonService {
	use TTransactional;

	public const FIELDS = ['region', 'start', 'end', 'contract'];
	private const IMPORT_LIMIT = 5000;
	// A full list of IMPORT_LIMIT employees is far below this; refused before decoding,
	// as are the leave and holiday lists
	public const SIZE_LIMIT = 5 * 1024 * 1024;
	// Vacation days can be set for any past year, as through the API, and for next
	// year at most: a year further on is more likely a typo than a plan
	private const FUTURE_YEARS = 1;

	public function __construct(
		private EmployeeDirectory $directory,
		private EmployeeService $employees,
		private ConfigService $config,
		private HolidayService $holidays,
		private EntitlementService $entitlements,
		private EntitlementMapper $entitlementMapper,
		private LeaveTypeMapper $leaveTypes,
		private BalanceService $balances,
		private IUserManager $userManager,
		private IDBConnection $db,
		private AuditLog $audit,
		private IL10N $l,
	) {
	}

	/**
	 * Every employee in the import format, by name.
	 *
	 * @return list<Entry>
	 */
	public function export(): array {
		$uids = $this->directory->listAll();
		$this->employees->preload($uids);
		$regions = $this->config->getRegionCodes();
		$year = $this->balances->currentYear();
		$annual = $this->annualEntitlements([$year, $year + 1]);
		$entries = [];
		foreach ($uids as $uid) {
			$contract = $this->employees->getContract($uid);
			// The current year and the next one, as stored: a year without a row is left out
			$days = [];
			foreach ([$year, $year + 1] as $entitlementYear) {
				if (isset($annual[$uid][$entitlementYear])) {
					$days[$entitlementYear] = $annual[$uid][$entitlementYear]->getBaseDays();
				}
			}
			$entry = [
				'user' => $uid,
				'name' => $this->displayName($uid),
				'region' => ($regions[$uid] ?? '') === '' ? null : $regions[$uid],
				'start' => $contract['start'],
				'end' => $contract['end'],
				'contract' => $contract['periods'],
				'carryOver' => $this->carryOver($uid),
				'vacation' => $days,
			];
			// Only the years that have one, few people do
			$adjustment = [];
			foreach ($annual[$uid] ?? [] as $entitlementYear => $entitlement) {
				if ($entitlement->getManualAdjustment() !== 0.0) {
					$adjustment[$entitlementYear] = ['days' => $entitlement->getManualAdjustment()];
				}
			}
			if ($adjustment !== []) {
				ksort($adjustment);
				$entry['adjustment'] = $adjustment;
			}
			$entries[] = $entry;
		}
		usort($entries, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: strcmp($a['user'], $b['user']));
		return $entries;
	}

	/**
	 * The list as text: one key per line, one contract period per line.
	 *
	 * @param list<Entry> $entries
	 */
	public static function format(array $entries): string {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
		$blocks = [];
		foreach ($entries as $entry) {
			$lines = [];
			foreach ($entry as $key => $value) {
				if ($key === 'contract') {
					$periods = array_map(static fn (array $period): string => "\t\t\t" . sprintf(
						'{ "from": %s, "weekdays": [%s], "percent": %s }',
						json_encode($period['from'], $flags), implode(', ', $period['weekdays']), json_encode($period['percent'], $flags),
					), $value);
					$lines[] = "\t\t\"contract\": " . ($periods === [] ? '[]' : "[\n" . implode(",\n", $periods) . "\n\t\t]");
				} elseif ($key === 'carryOver' && is_array($value)) {
					$lines[] = "\t\t\"carryOver\": " . sprintf(
						'{ "policy": %s, "cap": %s, "expiry": %s }',
						json_encode($value['policy'], $flags), json_encode($value['cap'], $flags), json_encode($value['expiry'], $flags),
					);
				} elseif ($key === 'vacation') {
					$years = array_map(static fn (string $year, float $days): string => json_encode($year, $flags) . ': ' . json_encode($days, $flags), array_map('strval', array_keys($value)), $value);
					$lines[] = "\t\t\"vacation\": " . ($years === [] ? '{}' : '{ ' . implode(', ', $years) . ' }');
				} elseif ($key === 'adjustment') {
					$years = array_map(static fn (string $year, array $adjustment): string => json_encode($year, $flags) . ': ' . json_encode($adjustment, $flags), array_map('strval', array_keys($value)), $value);
					$lines[] = "\t\t\"adjustment\": { " . implode(', ', $years) . ' }';
				} else {
					$lines[] = "\t\t" . json_encode($key, $flags) . ': ' . json_encode($value, $flags);
				}
			}
			$blocks[] = "\t{\n" . implode(",\n", $lines) . "\n\t}";
		}
		return $blocks === [] ? "[]\n" : "[\n" . implode(",\n", $blocks) . "\n]\n";
	}

	/**
	 * What importing the list would change, without writing anything.
	 *
	 * @param ?string $actor the HR member importing, null from occ
	 * @return Plan
	 */
	public function plan(string $json, ?string $actor = null): array {
		return $this->check($json, $actor)['plan'];
	}

	/**
	 * Writes the list, all of it or nothing, as long as it and the stored data
	 * of the employees it names are what the review saw. Without that check, a
	 * change made since (by another HR member, or someone's own region code)
	 * would be overwritten with what the list held before it.
	 *
	 * @param string $reviewed the fingerprint of the review, from {@see plan()}
	 * @return Plan
	 * @throws ValidationException while an entry is wrong
	 * @throws ConflictException when the list or the data changed since the review
	 */
	public function import(string $json, ?string $actor, string $reviewed): array {
		['plan' => $plan, 'writes' => $writes] = $this->check($json, $actor);
		if ($plan['errors'] !== []) {
			throw new ValidationException($this->l->n('Nothing was saved: %n entry is wrong.', 'Nothing was saved: %n entries are wrong.', count($plan['errors'])));
		}
		if ($plan['fingerprint'] === null || !hash_equals($plan['fingerprint'], $reviewed)) {
			throw new ConflictException($this->l->t('Nothing was saved: the data of these employees changed since your review. Review the changes again.'));
		}
		try {
			$this->atomic(function () use ($writes, $actor): void {
				foreach ($writes as $uid => $write) {
					// PHP turns numeric uids used as keys into integers
					$uid = (string)$uid;
					if ($write['contract'] !== null) {
						$this->employees->saveContract($uid, $write['contract']['start'], $write['contract']['end'], $write['contract']['periods'], $actor);
					}
					if ($write['region'] !== null) {
						$this->employees->saveRegion($uid, $write['region'], $actor);
					}
					if ($write['carryOver'] !== false) {
						$this->employees->saveCarryOver($uid, $write['carryOver'], $actor);
					}
					foreach ($write['vacation'] as $year => $days) {
						$this->entitlements->setForEmployee($actor, $uid, $year, $this->annualTypeId(), ['baseDays' => $days]);
					}
					foreach ($write['adjustment'] as $year => ['delta' => $delta, 'note' => $note]) {
						$this->entitlements->setForEmployee($actor, $uid, $year, $this->annualTypeId(), ['adjustmentDelta' => $delta, 'adjustmentNote' => $note]);
					}
				}
			}, $this->db);
		} catch (\Throwable $e) {
			$this->audit->discard();
			throw $e;
		}
		$this->audit->flush();
		return $plan;
	}

	/**
	 * The line each entry of a JSON list starts on, for messages that point
	 * into the text HR edited. Expects valid JSON.
	 *
	 * @return list<int>
	 */
	public static function entryLines(string $json): array {
		$lines = [];
		$line = 1;
		$depth = 0;
		$inString = false;
		$escaped = false;
		$expectEntry = false;
		$length = strlen($json);
		for ($i = 0; $i < $length; $i++) {
			$char = $json[$i];
			if ($char === "\n") {
				$line++;
				continue;
			}
			if ($inString) {
				if ($escaped) {
					$escaped = false;
				} elseif ($char === '\\') {
					$escaped = true;
				} elseif ($char === '"') {
					$inString = false;
				}
				continue;
			}
			if ($char === ' ' || $char === "\t" || $char === "\r") {
				continue;
			}
			if ($depth === 1 && $expectEntry && $char !== ']') {
				$lines[] = $line;
				$expectEntry = false;
			}
			if ($char === '"') {
				$inString = true;
			} elseif ($char === '{' || $char === '[') {
				$depth++;
				$expectEntry = $depth === 1;
			} elseif ($char === '}' || $char === ']') {
				$depth--;
			} elseif ($char === ',' && $depth === 1) {
				$expectEntry = true;
			}
		}
		return $lines;
	}

	/**
	 * @return array{plan: Plan, writes: array<string, Write>}
	 */
	private function check(string $json, ?string $actor): array {
		if (strlen($json) > self::SIZE_LIMIT) {
			return $this->failed([$this->problem(null, null, $this->l->t('The list is too large: at most %d MB', [self::SIZE_LIMIT / 1024 / 1024]))]);
		}
		try {
			$entries = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			return $this->failed([$this->problem(null, null, $this->l->t('This is not valid JSON: %s', [$e->getMessage()]))]);
		}
		if (!is_array($entries) || !array_is_list($entries)) {
			return $this->failed([$this->problem(null, null, $this->l->t('Expected a list of employees, like [{"user": "jdoe", "region": "DE-BY", "start": null, "end": null, "contract": []}]'))]);
		}
		if (count($entries) > self::IMPORT_LIMIT) {
			return $this->failed([$this->problem(null, null, $this->l->t('At most %d employees per import', [self::IMPORT_LIMIT]))]);
		}

		$lines = self::entryLines($json);
		$errors = [];
		$seen = [];
		$wanted = [];
		foreach ($entries as $index => $entry) {
			$line = $lines[$index] ?? null;
			try {
				[$uid, $after] = $this->read($entry, $seen);
				$seen[$uid] = $index + 1;
				$wanted[$uid] = ['line' => $line, 'after' => $after];
			} catch (ValidationException $e) {
				$errors[] = $this->problem($line, $index + 1, $e->getMessage());
			}
		}
		if ($errors !== []) {
			return $this->failed($errors);
		}
		return $this->compare($wanted, $actor);
	}

	/**
	 * Checks one entry and puts it in the stored form.
	 *
	 * @param array<string, int> $seen uid => entry number, of the entries before
	 * @return array{0: string, 1: Wanted}
	 * @throws ValidationException
	 */
	private function read(mixed $entry, array $seen): array {
		if (!is_array($entry) || array_is_list($entry)) {
			throw new ValidationException($this->l->t('Each entry is an object with "user", "region", "start", "end" and "contract"'));
		}
		$user = $entry['user'] ?? null;
		if (!is_string($user) || trim($user) === '') {
			throw new ValidationException($this->l->t('An entry has no "user"'));
		}
		$user = trim($user);
		$uid = $this->directory->resolveUser($user);
		if ($uid === null) {
			throw new ValidationException($this->l->t('%s is not a user', [$user]));
		}
		if (!$this->directory->isEmployee($uid)) {
			throw new ValidationException($this->l->t('%s is not an employee', [$user]));
		}
		if (isset($seen[$uid])) {
			throw new ValidationException($this->l->t('%1$s is already in entry %2$d', [$user, $seen[$uid]]));
		}
		$name = $this->displayName($uid);
		try {
			return [$uid, $this->readFields($entry)];
		} catch (ValidationException $e) {
			throw new ValidationException($this->l->t('%1$s: %2$s', [$name, $e->getMessage()]));
		}
	}

	/**
	 * @param array<array-key, mixed> $entry
	 * @return Wanted
	 * @throws ValidationException
	 */
	private function readFields(array $entry): array {
		foreach (self::FIELDS as $field) {
			if (!array_key_exists($field, $entry)) {
				throw new ValidationException($this->l->t('"%s" is missing, write null to leave it empty', [$field]));
			}
		}

		$region = $entry['region'];
		if ($region !== null && !is_string($region)) {
			throw new ValidationException($this->l->t('the region code is text, like "DE-BY", or null'));
		}
		$region = $region === null || trim($region) === '' ? '' : $this->holidays->normalizeRegion($region);
		if ($region === HolidayService::EVERYWHERE) {
			throw new ValidationException($this->l->t('* is for public holidays everywhere, not a person\'s region code'));
		}

		foreach (['start', 'end'] as $field) {
			if ($entry[$field] !== null && !is_string($entry[$field])) {
				throw new ValidationException($this->l->t('"%s" is a date written YYYY-MM-DD, or null', [$field]));
			}
		}
		if (!is_array($entry['contract']) || !array_is_list($entry['contract'])) {
			throw new ValidationException($this->l->t('"contract" is a list of periods, like [{"from": "2026-01-01", "weekdays": [1, 2, 3, 4, 5], "percent": 100}]'));
		}
		foreach ($entry['contract'] as $period) {
			if (!is_array($period)) {
				throw new ValidationException($this->l->t('each contract period is an object with "from", "weekdays" and "percent"'));
			}
		}
		/** @var list<array{from?: mixed, weekdays?: mixed, percent?: mixed}> $periods */
		$periods = $entry['contract'];
		return [
			'region' => $region,
			'contract' => $this->employees->validate($entry['start'], $entry['end'], $periods),
			'carryOver' => $this->readCarryOver($entry),
			'vacation' => $this->readVacation($entry['vacation'] ?? []),
			'adjustment' => $this->readAdjustment($entry['adjustment'] ?? []),
		];
	}

	/**
	 * The carry-over rule, optional: false when the entry leaves it out, null
	 * for the company setting.
	 *
	 * @param array<array-key, mixed> $entry
	 * @return CarryOverOverrideValues|null|false
	 * @throws ValidationException
	 */
	private function readCarryOver(array $entry): array|null|false {
		if (!array_key_exists('carryOver', $entry)) {
			return false;
		}
		$rule = $entry['carryOver'];
		if ($rule === null) {
			return null;
		}
		if (!is_array($rule) || array_is_list($rule)) {
			throw new ValidationException($this->l->t('"carryOver" is null for the company setting, or a rule like {"policy": "capped", "cap": 10, "expiry": "03-31"}'));
		}
		return $this->employees->validateCarryOver($rule);
	}

	/**
	 * Someone's own carry-over rule as the list holds it, null for the company setting.
	 *
	 * @return ?CarryOverOverrideValues
	 */
	private function carryOver(string $uid): ?array {
		$override = $this->employees->carryOverOverride($uid);
		return $override === null ? null : ['policy' => $override['policy'], 'cap' => $override['cap'], 'expiry' => $override['expiry']];
	}

	/**
	 * The vacation days by year, optional: years left out keep their days.
	 *
	 * @return array<int, float>
	 * @throws ValidationException
	 */
	private function readVacation(mixed $vacation): array {
		// json_decode() turns {} into [] and year keys into integers
		if (!is_array($vacation) || ($vacation !== [] && array_is_list($vacation))) {
			throw new ValidationException($this->l->t('"vacation" is the days per year, like {"2026": 30}'));
		}
		$days = [];
		foreach ($vacation as $year => $value) {
			$this->assertYear($year);
			if ((!is_int($value) && !is_float($value)) || $value < 0 || $value > 366 || floor((float)$value) !== (float)$value) {
				throw new ValidationException($this->l->t('the vacation days of %d are a whole number of days, like 30', [(int)$year]));
			}
			$days[(int)$year] = (float)$value;
		}
		ksort($days);
		return $days;
	}

	/**
	 * The adjustment of each year it lists, optional: what is added to or taken
	 * from that year's vacation days, as on the profile. A change needs a note
	 * saying why, checked once it is compared.
	 *
	 * @return array<int, array{days: float, note: string}>
	 * @throws ValidationException
	 */
	private function readAdjustment(mixed $adjustment): array {
		if (!is_array($adjustment) || ($adjustment !== [] && array_is_list($adjustment))) {
			throw new ValidationException($this->l->t('"adjustment" is the days per year with a note, like {"2026": {"days": 2, "note": "Community event"}}'));
		}
		$adjustments = [];
		foreach ($adjustment as $year => $value) {
			$this->assertYear($year);
			$days = is_array($value) ? ($value['days'] ?? null) : null;
			if ((!is_int($days) && !is_float($days)) || abs($days) > 366 || floor((float)$days) !== (float)$days) {
				throw new ValidationException($this->l->t('the adjustment of %d is a whole number of days with a note, like {"days": 2, "note": "Community event"}', [(int)$year]));
			}
			/** @var array<array-key, mixed> $value */
			$note = $value['note'] ?? '';
			if (!is_string($note) || mb_strlen($note) > 2000) {
				throw new ValidationException($this->l->t('the note of the adjustment of %d is text, at most 2000 characters', [(int)$year]));
			}
			$adjustments[(int)$year] = ['days' => (float)$days, 'note' => trim($note)];
		}
		ksort($adjustments);
		return $adjustments;
	}

	/**
	 * @throws ValidationException
	 */
	private function assertYear(int|string $year): void {
		$current = $this->balances->currentYear();
		if (!preg_match('/^\d{4}$/', (string)$year) || (int)$year < EntitlementValidator::MIN_YEAR || (int)$year > $current + self::FUTURE_YEARS) {
			throw new ValidationException($this->l->t('vacation days can be set for %1$d to %2$d, not %3$s', [EntitlementValidator::MIN_YEAR, $current + self::FUTURE_YEARS, (string)$year]));
		}
	}

	/**
	 * @param array<string, array{line: ?int, after: Wanted}> $wanted
	 * @return array{plan: Plan, writes: array<string, Write>}
	 */
	private function compare(array $wanted, ?string $actor): array {
		$uids = array_map('strval', array_keys($wanted));
		$this->employees->preload($uids);
		$regions = $this->config->getRegionCodes();
		$years = array_values(array_unique(array_merge([], ...array_map(static fn (array $want): array => [...array_keys($want['after']['vacation']), ...array_keys($want['after']['adjustment'])], array_values($wanted)))));
		$annual = $years === [] ? [] : $this->annualEntitlements($years);

		$changes = [];
		$writes = [];
		$errors = [];
		$unchanged = 0;
		$compared = [];
		foreach ($wanted as $uid => ['line' => $line, 'after' => $after]) {
			$uid = (string)$uid;
			$before = $this->employees->getContract($uid);
			$region = $regions[$uid] ?? '';
			$fields = [];
			if ($region !== $after['region']) {
				$fields[] = ['field' => 'region', 'before' => $region === '' ? null : $region, 'after' => $after['region'] === '' ? null : $after['region']];
			}
			foreach (['start', 'end'] as $field) {
				if ($before[$field] !== $after['contract'][$field]) {
					$fields[] = ['field' => $field, 'before' => $before[$field], 'after' => $after['contract'][$field]];
				}
			}
			if ($before['periods'] !== $after['contract']['periods']) {
				$fields[] = ['field' => 'contract', 'before' => $before['periods'], 'after' => $after['contract']['periods']];
			}
			$carryOver = $this->carryOver($uid);
			$carryOverChanges = $after['carryOver'] !== false && $after['carryOver'] !== $carryOver;
			if ($carryOverChanges) {
				$fields[] = ['field' => 'carryOver', 'before' => $carryOver, 'after' => $after['carryOver']];
			}
			$days = [];
			$stored = [];
			foreach ($after['vacation'] as $year => $wantedDays) {
				$row = $annual[$uid][$year] ?? null;
				// No row yet means what the balance shows
				$current = $row !== null ? $row->getBaseDays() : $this->balances->defaultAnnualDays($uid, $year);
				$stored[$year] = $row?->getBaseDays();
				// Days the list gives are stored, also when the balance already counts with them.
				// Not your own: somebody else from HR stores those.
				if ($current !== $wantedDays || ($row === null && $wantedDays > 0.0 && $uid !== $actor)) {
					$days[$year] = $wantedDays;
					$fields[] = ['field' => 'vacation', 'year' => $year, 'before' => $current, 'after' => $wantedDays, 'stored' => $row !== null];
				}
			}
			$adjustments = [];
			$storedAdjustments = [];
			foreach ($after['adjustment'] as $year => ['days' => $wantedDays, 'note' => $note]) {
				$current = isset($annual[$uid][$year]) ? $annual[$uid][$year]->getManualAdjustment() : 0.0;
				$storedAdjustments[$year] = $current;
				if ($current === $wantedDays) {
					continue;
				}
				// Applied as the difference, so the history says what changed and why
				$adjustments[$year] = ['delta' => $wantedDays - $current, 'note' => $note];
				$fields[] = ['field' => 'adjustment', 'year' => $year, 'before' => $current, 'after' => $wantedDays, 'note' => $note];
				if ($note === '') {
					$errors[] = $this->problem($line, null, $this->l->t('%1$s: %2$s', [$this->displayName($uid), $this->l->t('the adjustment of %d needs a "note" saying why', [$year])]));
				}
			}
			$compared[] = [$uid, $region, $before, $carryOver, $stored, $storedAdjustments, $after];
			$contractChanges = $before !== $after['contract'];
			// Nobody changes their own entitlement (§5.5), nor the contract and the
			// carry-over rule it follows from
			if ($uid === $actor) {
				$own = array_filter([
					$days !== [] || $adjustments !== [] ? $this->l->t('somebody else from HR has to change your own vacation days') : null,
					$contractChanges ? $this->l->t('somebody else from HR has to change your own contract') : null,
					$carryOverChanges ? $this->l->t('somebody else from HR has to change your own carry-over rule') : null,
				]);
				foreach ($own as $message) {
					$errors[] = $this->problem($line, null, $this->l->t('%1$s: %2$s', [$this->displayName($uid), $message]));
				}
			}
			if ($fields === []) {
				$unchanged++;
				continue;
			}
			$changes[] = ['user' => $uid, 'name' => $this->displayName($uid), 'line' => $line, 'fields' => $fields];
			$writes[$uid] = [
				'contract' => $contractChanges ? $after['contract'] : null,
				'region' => $region !== $after['region'] ? $after['region'] : null,
				'carryOver' => $carryOverChanges ? $after['carryOver'] : false,
				'vacation' => $days,
				'adjustment' => $adjustments,
			];
		}

		if ($errors !== []) {
			return $this->failed($errors);
		}
		// Unchanged entries count too: their stored data changing since would turn them into a write
		$fingerprint = hash('sha256', json_encode($compared, JSON_THROW_ON_ERROR));
		return ['plan' => ['changes' => $changes, 'unchanged' => $unchanged, 'errors' => [], 'fingerprint' => $fingerprint], 'writes' => $writes];
	}

	/**
	 * @param list<Problem> $errors
	 * @return array{plan: Plan, writes: array<string, Write>}
	 */
	private function failed(array $errors): array {
		return ['plan' => ['changes' => [], 'unchanged' => 0, 'errors' => $errors, 'fingerprint' => null], 'writes' => []];
	}

	/**
	 * @return Problem
	 */
	private function problem(?int $line, ?int $entry, string $message): array {
		return ['line' => $line, 'entry' => $entry, 'message' => $message];
	}

	/**
	 * The annual leave entitlements stored, by employee and year.
	 *
	 * @param list<int> $years
	 * @return array<string, array<int, Entitlement>>
	 */
	private function annualEntitlements(array $years): array {
		$typeId = $this->annualTypeId();
		$entitlements = [];
		foreach ($years as $year) {
			foreach ($this->entitlementMapper->findForYear($year) as $entitlement) {
				if ($entitlement->getTypeId() === $typeId) {
					$entitlements[$entitlement->getEmployeeUid()][$year] = $entitlement;
				}
			}
		}
		return $entitlements;
	}

	private function annualTypeId(): int {
		foreach ($this->leaveTypes->findAll() as $type) {
			if ($type->getKey() === LeaveType::ANNUAL_KEY) {
				return $type->getId();
			}
		}
		throw new ValidationException($this->l->t('There is no annual leave type to set vacation days for'));
	}

	private function displayName(string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $uid;
	}
}
