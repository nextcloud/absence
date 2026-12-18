<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\CarryOverRule;
use OCA\Absence\Db\CarryOverRuleMapper;
use OCA\Absence\Db\ContractPeriod;
use OCA\Absence\Db\ContractPeriodMapper;
use OCA\Absence\Db\EmployeeChange;
use OCA\Absence\Db\EmployeeChangeMapper;
use OCA\Absence\Db\Employment;
use OCA\Absence\Db\EmploymentMapper;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * The contract data HR keeps per employee (§6.4): start and end date, the
 * working weekdays and contract percentage from a date on, and their own
 * carry-over rule if HR gave them one (§6.2). Every change is kept in the
 * employee's history and sent to the admin audit log, and so is every change of
 * their manager (§2.1).
 *
 * @psalm-type Period = array{from: string, weekdays: list<int>, percent: ?int}
 * @psalm-type Contract = array{start: ?string, end: ?string, periods: list<Period>}
 * @psalm-import-type CarryOverPolicy from ConfigService
 * @psalm-type CarryOverOverrideValues = array{policy: CarryOverPolicy, cap: ?float, expiry: string}
 * @psalm-type CarryOverOverride = array{policy: CarryOverPolicy, cap: ?float, expiry: string, from: int}
 * @psalm-type Change = array{field: 'contract', actor: ?string, before: Contract, after: Contract, createdAt: string}|array{field: 'region', actor: ?string, before: string, after: string, createdAt: string}|array{field: 'manager', actor: ?string, before: list<?string>, after: list<?string>, createdAt: string}|array{field: 'carryover', actor: ?string, before: ?CarryOverOverride, after: ?CarryOverOverride, createdAt: string}|array{field: 'entitlement', actor: ?string, before: EntitlementFigure, after: EntitlementFigure, createdAt: string}
 * @psalm-type EntitlementFigure = array{year: int, typeId: int, figure: 'base_days'|'carry_over_days'|'manual_adjustment', days: float}
 */
class EmployeeService {
	use TTransactional;

	private const DATE = '/^\d{4}-\d{2}-\d{2}\z/';
	/** @var array<string, Contract> */
	private array $contracts = [];
	/** @var ?array<string, list<CarryOverRule>> uid => rules, oldest first */
	private ?array $carryOverRules = null;

	public function __construct(
		private EmploymentMapper $employments,
		private ContractPeriodMapper $periods,
		private CarryOverRuleMapper $carryOverRuleMapper,
		private EmployeeChangeMapper $history,
		private EmployeeDirectory $directory,
		private ConfigService $config,
		private ClockService $clock,
		private IDBConnection $db,
		private AuditLog $audit,
		private NotificationService $notifications,
		private HolidayService $holidays,
		private IL10N $l,
	) {
	}

	/**
	 * @return Contract
	 */
	public function getContract(string $uid): array {
		$this->preload([$uid]);
		return $this->contracts[$uid];
	}

	/**
	 * Loads the contracts of many employees in a fixed number of queries, for the
	 * balances of a whole company.
	 *
	 * @param list<string> $uids
	 */
	public function preload(array $uids): void {
		$missing = array_values(array_diff($uids, array_keys($this->contracts)));
		foreach (array_chunk($missing, 1000) as $chunk) {
			foreach ($chunk as $uid) {
				$this->contracts[$uid] = ['start' => null, 'end' => null, 'periods' => []];
			}
			foreach ($this->employments->findForEmployees($chunk) as $employment) {
				$this->contracts[$employment->getEmployeeUid()]['start'] = $employment->getStartDate();
				$this->contracts[$employment->getEmployeeUid()]['end'] = $employment->getEndDate();
			}
			foreach ($this->periods->findForEmployees($chunk) as $period) {
				$this->contracts[$period->getEmployeeUid()]['periods'][] = $this->describePeriod($period);
			}
		}
	}

	/**
	 * Removes someone's contract data and its history when their account goes,
	 * and their uid from the manager changes of other people: those keep null
	 * in its place.
	 */
	public function purge(string $uid): void {
		unset($this->contracts[$uid]);
		$this->carryOverRules = null;
		foreach (['absence_employments', 'absence_periods', 'absence_carryover', 'absence_emp_history'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($uid)))->executeStatement();
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'detail')->from('absence_emp_history')
			->where($qb->expr()->eq('field', $qb->createNamedParameter(EmployeeChange::MANAGER)))
			->andWhere($qb->expr()->like('detail', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter(json_encode($uid, JSON_THROW_ON_ERROR)) . '%')));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$forget = static fn (array $uids): array => array_map(static fn (?string $manager): ?string => $manager === $uid ? null : $manager, $uids);
		foreach ($rows as $row) {
			/** @var array{before: list<?string>, after: list<?string>} $detail */
			$detail = json_decode((string)$row['detail'], true, 512, JSON_THROW_ON_ERROR);
			$update = $this->db->getQueryBuilder();
			$update->update('absence_emp_history')
				->set('detail', $update->createNamedParameter(json_encode(['before' => $forget($detail['before']), 'after' => $forget($detail['after'])], JSON_THROW_ON_ERROR)))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}

	/**
	 * The weekdays someone works on a day, or null when HR has not entered any.
	 *
	 * @return list<int>|null ISO weekdays, Mon=1
	 */
	public function weekdaysOn(string $uid, string $date): ?array {
		$current = null;
		foreach ($this->getContract($uid)['periods'] as $period) {
			if ($period['from'] > $date) {
				break;
			}
			$current = $period;
		}
		return $current['weekdays'] ?? null;
	}

	/**
	 * Replaces someone's contract data with what HR entered.
	 *
	 * @param list<array{from?: mixed, weekdays?: mixed, percent?: mixed}> $periods
	 * @return Contract
	 * @throws NotFoundException|ValidationException
	 */
	public function saveContract(string $uid, ?string $start, ?string $end, array $periods, ?string $actor): array {
		$uid = $this->directory->canonicalUid($uid);
		if ($uid === null || !$this->directory->isEmployee($uid)) {
			throw new NotFoundException($this->l->t('Employee not found'));
		}
		$after = $this->validate($start, $end, $periods);
		$before = $this->getContract($uid);
		if ($before === $after) {
			return $before;
		}

		$this->atomic(function () use ($uid, $before, $after, $actor): void {
			$employment = $this->employments->findForEmployee($uid);
			if ($employment === null) {
				$employment = new Employment();
				$employment->setEmployeeUid($uid);
			}
			$employment->setStartDate($after['start']);
			$employment->setEndDate($after['end']);
			$employment->getId() === null ? $this->employments->insert($employment) : $this->employments->update($employment);

			$this->periods->deleteForEmployee($uid);
			foreach ($after['periods'] as $entry) {
				$period = new ContractPeriod();
				$period->setEmployeeUid($uid);
				$period->setValidFrom($entry['from']);
				$period->setWeekdays(implode(',', $entry['weekdays']));
				$period->setPercent($entry['percent']);
				$this->periods->insert($period);
			}
			$this->record($uid, EmployeeChange::CONTRACT, $before, $after, $actor);
		}, $this->db);
		$this->contracts[$uid] = $after;
		$this->audit->record(
			Operation::ContractUpdated, 'Contract of %s changed by %s', ['uid' => $uid, 'actor' => $actor ?? 'occ'],
		);
		return $after;
	}

	/**
	 * Sets someone's region code (§7.2) on their behalf, which their history and
	 * the admin audit log keep with who did it.
	 *
	 * @param string $code a code as `DE-BY`, or '' for none
	 * @throws NotFoundException|ValidationException
	 */
	public function saveRegion(string $uid, string $code, ?string $actor): void {
		if (!$this->directory->isEmployee($uid)) {
			throw new NotFoundException($this->l->t('Employee not found'));
		}
		// What HR set replaces a change the person asked for
		$this->withdrawProposedRegion($uid);
		$before = $this->regionCodeOf($uid);
		if ($before === $code) {
			return;
		}
		[$country, $region] = array_pad(explode('-', $code, 2), 2, '');
		$this->config->setPersonalValues($uid, [
			ConfigLexicon::KEY_HOLIDAY_COUNTRY => $country,
			ConfigLexicon::KEY_HOLIDAY_REGION => $region,
		]);
		$this->recordRegionChange($uid, $before, $code, $actor);
		$this->audit->record(
			Operation::RegionUpdated, 'Region code of %s changed by %s', ['uid' => $uid, 'actor' => $actor ?? 'occ'],
		);
	}

	/**
	 * Someone changes their own region code (§7.2). Where they had none, or only
	 * their country, it applies at once and HR hears of it. A complete one
	 * changes once HR approves; HR change their own at once.
	 *
	 * @return bool whether it applied, false when it waits for HR
	 * @throws ValidationException
	 */
	public function changeOwnRegion(string $uid, string $country, string $region, bool $isHr): bool {
		[$country, $region] = $this->config->normalizeRegionParts($country, $region);
		$code = ConfigService::regionCode($country, $region);
		$before = $this->regionCodeOf($uid);
		if ($code === $before) {
			$this->withdrawProposedRegion($uid);
			return true;
		}
		if ($isHr || $this->holidays->needsRegion($before)) {
			$this->config->setPersonalValues($uid, [ConfigLexicon::KEY_HOLIDAY_COUNTRY => $country, ConfigLexicon::KEY_HOLIDAY_REGION => $region]);
			$this->recordRegionChange($uid, $before, $code, $uid);
			$this->withdrawProposedRegion($uid);
			if (!$isHr) {
				$this->notifications->notifyRegionSet($uid, $before, $code);
			}
			return true;
		}
		$this->config->setProposedRegion($uid, $code);
		$this->notifications->notifyRegionProposed($uid, $before, $code);
		return false;
	}

	/** The region code someone asked for, waiting for HR (§7.2); '' when none */
	public function proposedRegionOf(string $uid): string {
		return $this->config->getProposedRegion($uid);
	}

	/**
	 * HR approve or reject the region code someone asked for (§7.2); the person
	 * hears which.
	 *
	 * @return string the person's region code after it
	 * @throws ConflictException|NotFoundException|ValidationException
	 */
	public function decideRegion(string $hrUid, string $uid, bool $approve): string {
		$proposed = $this->proposedRegionOf($uid);
		if ($proposed === '') {
			throw new ConflictException($this->l->t('No region change is waiting for approval.'));
		}
		if ($approve) {
			$this->saveRegion($uid, $proposed, $hrUid);
		}
		$this->withdrawProposedRegion($uid);
		$this->notifications->notifyRegionDecided($uid, $proposed, $approve, $hrUid);
		$this->audit->record(
			$approve ? Operation::RegionChangeApproved : Operation::RegionChangeRejected,
			'Region code %s asked by %s %s by %s', ['regionCode' => $proposed, 'uid' => $uid, 'decision' => $approve ? 'approved' : 'rejected', 'actor' => $hrUid],
		);
		return $this->regionCodeOf($uid);
	}

	private function withdrawProposedRegion(string $uid): void {
		if ($this->config->getProposedRegion($uid) === '') {
			return;
		}
		$this->config->setProposedRegion($uid, '');
		$this->notifications->dismissRegionProposal($uid);
	}

	/** Someone's region code, `DE-BY` or `DE`, '' when they have none (§7.2) */
	public function regionCodeOf(string $uid): string {
		$personal = $this->config->getPersonalConfig($uid);
		return ConfigService::regionCode($personal[ConfigLexicon::KEY_HOLIDAY_COUNTRY], $personal[ConfigLexicon::KEY_HOLIDAY_REGION]);
	}

	/**
	 * Keeps a region code change in the person's history, and takes back HR's
	 * reminder once the code is complete.
	 */
	public function recordRegionChange(string $uid, string $before, string $after, ?string $actor): void {
		if ($before !== $after) {
			$this->record($uid, EmployeeChange::REGION, $before, $after, $actor);
		}
		if (!$this->holidays->needsRegion($after)) {
			$this->notifications->dismissMissingRegion($uid);
		}
	}

	/**
	 * Keeps a change of someone's managers (§2.1) in their history and the admin
	 * audit log. A change a signed-in person made is also told to the employee
	 * and their former and new managers; one without, from occ, a background job
	 * or an account sync, is only kept, so that a first sync does not notify
	 * every manager of every employee.
	 *
	 * @param array<array-key, mixed> $before the configured manager uids
	 * @param array<array-key, mixed> $after
	 */
	public function recordManagerChange(string $uid, array $before, array $after, ?string $actor): void {
		$before = self::managerUids($before);
		$after = self::managerUids($after);
		if ($before === $after || !$this->directory->isEmployee($uid)) {
			return;
		}
		$this->record($uid, EmployeeChange::MANAGER, $before, $after, $actor);
		$this->audit->record(
			Operation::ManagerUpdated, 'Manager of %s changed from "%s" to "%s" by %s', ['uid' => $uid, 'oldManagers' => implode(',', $before), 'newManagers' => implode(',', $after), 'actor' => $actor ?? 'system'],
		);
		if ($actor !== null) {
			$this->notifications->notifyManagerChanged($uid, $before, $after, $actor);
		}
	}

	/**
	 * @param array<array-key, mixed> $uids
	 * @return list<string> trimmed, in their order, without blanks or repeats
	 */
	private static function managerUids(array $uids): array {
		$clean = [];
		foreach ($uids as $uid) {
			$uid = is_string($uid) ? trim($uid) : '';
			if ($uid !== '' && !in_array($uid, $clean, true)) {
				$clean[] = $uid;
			}
		}
		return $clean;
	}

	/**
	 * The carry-over rule HR set for someone that the rollover into $year and
	 * the expiry of the days carried into $year follow (§6.2), or null while the
	 * company setting applies.
	 *
	 * @return ?CarryOverOverrideValues
	 */
	public function ownCarryOverIn(string $uid, int $year): ?array {
		$rule = $this->ruleIn($uid, $year);
		$policy = $rule?->getPolicy();
		if ($rule === null || $policy === null) {
			return null;
		}
		return ['policy' => ConfigService::carryOverPolicy($policy), 'cap' => $rule->getCap(), 'expiry' => $rule->getExpiry() ?? ''];
	}

	/**
	 * The people who follow a carry-over rule of their own in $year.
	 *
	 * @return list<string>
	 */
	public function withOwnCarryOverIn(int $year): array {
		$uids = [];
		foreach (array_keys($this->carryOverRules()) as $uid) {
			if ($this->ruleIn((string)$uid, $year)?->getPolicy() !== null) {
				$uids[] = (string)$uid;
			}
		}
		return $uids;
	}

	/**
	 * The carry-over rule HR set for someone, the one the next rollover will
	 * follow; null when that is the company setting.
	 *
	 * @return ?CarryOverOverride
	 */
	public function carryOverOverride(string $uid): ?array {
		$rules = $this->carryOverRules()[$uid] ?? [];
		$latest = $rules === [] ? null : $rules[count($rules) - 1];
		$policy = $latest?->getPolicy();
		if ($latest === null || $policy === null) {
			return null;
		}
		return ['policy' => ConfigService::carryOverPolicy($policy), 'cap' => $latest->getCap(), 'expiry' => $latest->getExpiry() ?? '', 'from' => $latest->getFromYear()];
	}

	/**
	 * The year the next rollover carries days into: the current one until the
	 * rollover job ran for it, then the next one.
	 */
	public function nextRolloverYear(): int {
		return max($this->config->getLastRolloverYear() + 1, $this->clock->serverYear());
	}

	/**
	 * Sets someone's own carry-over rule, or with null puts them back on the
	 * company setting (§6.2). It applies from the next rollover on: the days
	 * already carried over and their expiry keep the rule they were computed
	 * with, so that rollover and expiry are never redone with another one.
	 *
	 * @param ?array<array-key, mixed> $override policy, cap and expiry
	 * @return ?CarryOverOverride
	 * @throws NotFoundException|ValidationException
	 */
	public function saveCarryOver(string $uid, ?array $override, ?string $actor): ?array {
		$uid = $this->directory->canonicalUid($uid);
		if ($uid === null || !$this->directory->isEmployee($uid)) {
			throw new NotFoundException($this->l->t('Employee not found'));
		}
		$values = $override === null ? null : $this->validateCarryOver($override);
		$before = $this->carryOverOverride($uid);
		if ($values === ($before === null ? null : array_diff_key($before, ['from' => true]))) {
			return $before;
		}
		$from = $this->nextRolloverYear();
		$after = $values === null ? null : $values + ['from' => $from];

		try {
			$this->atomic(function () use ($uid, $from, $values, $before, $after, $actor): void {
				$rule = null;
				foreach ($this->carryOverRuleMapper->findForEmployee($uid) as $stored) {
					if ($stored->getFromYear() === $from) {
						$rule = $stored;
					}
				}
				if ($rule === null) {
					$rule = new CarryOverRule();
					$rule->setEmployeeUid($uid);
					$rule->setFromYear($from);
				}
				$rule->setPolicy($values['policy'] ?? null);
				$rule->setCap($values['cap'] ?? null);
				$rule->setExpiry(($values['expiry'] ?? '') === '' ? null : $values['expiry']);
				$rule->getId() === null ? $this->carryOverRuleMapper->insert($rule) : $this->carryOverRuleMapper->update($rule);
				// On the company setting in every year again: no row is needed
				$own = array_filter($this->carryOverRuleMapper->findForEmployee($uid), static fn (CarryOverRule $stored): bool => $stored->getPolicy() !== null);
				if ($own === []) {
					$this->carryOverRuleMapper->deleteForEmployee($uid);
				}
				$this->record($uid, EmployeeChange::CARRYOVER, $before, $after, $actor);
			}, $this->db);
		} finally {
			$this->carryOverRules = null;
		}
		$this->audit->record(
			Operation::CarryOverRuleUpdated, 'Carry-over rule of %s changed by %s', ['uid' => $uid, 'actor' => $actor ?? 'occ'],
		);
		return $after;
	}

	/**
	 * Checks a carry-over rule as the company setting is checked (§12): the cap
	 * only counts for `capped`, the expiry not for `none`.
	 *
	 * @param array<array-key, mixed> $override
	 * @return CarryOverOverrideValues
	 * @throws ValidationException
	 */
	public function validateCarryOver(array $override): array {
		$policy = $override['policy'] ?? null;
		$check = [ConfigLexicon::KEY_CARRYOVER_POLICY => $policy];
		if ($policy === ConfigService::CARRYOVER_CAPPED) {
			$check[ConfigLexicon::KEY_CARRYOVER_CAP] = $override['cap'] ?? null;
		}
		if ($policy !== ConfigService::CARRYOVER_NONE) {
			$check[ConfigLexicon::KEY_CARRYOVER_EXPIRY] = $override['expiry'] ?? '';
		}
		$values = $this->config->normalizeAdminValues($check);
		return [
			'policy' => ConfigService::carryOverPolicy((string)$values[ConfigLexicon::KEY_CARRYOVER_POLICY]),
			'cap' => isset($values[ConfigLexicon::KEY_CARRYOVER_CAP]) ? (float)$values[ConfigLexicon::KEY_CARRYOVER_CAP] : null,
			'expiry' => (string)($values[ConfigLexicon::KEY_CARRYOVER_EXPIRY] ?? ''),
		];
	}

	/**
	 * Everybody's carry-over rules in one query: only the people HR gave a
	 * rule of their own have rows, a few each.
	 *
	 * @return array<string, list<CarryOverRule>>
	 */
	private function carryOverRules(): array {
		if ($this->carryOverRules === null) {
			$this->carryOverRules = [];
			foreach ($this->carryOverRuleMapper->findAll() as $rule) {
				$this->carryOverRules[$rule->getEmployeeUid()][] = $rule;
			}
		}
		return $this->carryOverRules;
	}

	private function ruleIn(string $uid, int $year): ?CarryOverRule {
		$current = null;
		foreach ($this->carryOverRules()[$uid] ?? [] as $rule) {
			if ($rule->getFromYear() > $year) {
				break;
			}
			$current = $rule;
		}
		return $current;
	}

	/**
	 * The detail of a change is stored as JSON: its shape follows the field, a
	 * contract, a region code, the manager uids (null for a deleted account) or a
	 * carry-over rule (null for the company setting) or vacation days.
	 *
	 * @param ?array{0: \DateTime, 1: \DateTime} $between all changes between two instants, else the latest 100
	 * @return list<Change>
	 */
	public function history(string $uid, ?array $between = null): array {
		return array_map(static function (EmployeeChange $change): array {
			$detail = json_decode($change->getDetail(), true, 512, JSON_THROW_ON_ERROR);
			/** @var Change $entry */
			$entry = [
				'field' => $change->getField(),
				'actor' => $change->getActorUid(),
				'before' => $detail['before'],
				'after' => $detail['after'],
				'createdAt' => $change->getCreatedAt()->format(\DateTimeInterface::ATOM),
			];
			return $entry;
		}, $between === null ? $this->history->findForEmployee($uid) : $this->history->findForEmployeeBetween($uid, ...$between));
	}

	/**
	 * Checks contract data and puts it in the stored form: periods sorted by
	 * date, weekdays sorted and unique.
	 *
	 * @param list<array{from?: mixed, weekdays?: mixed, percent?: mixed}> $periods
	 * @return Contract
	 * @throws ValidationException
	 */
	public function validate(?string $start, ?string $end, array $periods): array {
		$start = $start === '' ? null : $start;
		$end = $end === '' ? null : $end;
		foreach ([$start, $end] as $date) {
			if ($date !== null && !$this->isDate($date)) {
				throw new ValidationException($this->l->t('Dates are written YYYY-MM-DD'));
			}
		}
		if ($start !== null && $end !== null && $end < $start) {
			throw new ValidationException($this->l->t('The end date is before the start date'));
		}

		$clean = [];
		foreach ($periods as $period) {
			$from = $period['from'] ?? null;
			if (!is_string($from) || !$this->isDate($from)) {
				throw new ValidationException($this->l->t('Each change needs a start date written YYYY-MM-DD'));
			}
			if (isset($clean[$from])) {
				throw new ValidationException($this->l->t('Two changes start on %s', [$from]));
			}
			$weekdays = $period['weekdays'] ?? null;
			if (!is_array($weekdays) || $weekdays === []) {
				throw new ValidationException($this->l->t('Each change needs at least one working day'));
			}
			$days = [];
			foreach ($weekdays as $day) {
				if (!is_int($day) || $day < 1 || $day > 7) {
					throw new ValidationException($this->l->t('Working days are 1 (Monday) to 7 (Sunday)'));
				}
				$days[$day] = $day;
			}
			sort($days);
			$percent = $period['percent'] ?? null;
			if ($percent !== null && (!is_int($percent) || $percent < 1 || $percent > 100)) {
				throw new ValidationException($this->l->t('The contract percentage is between 1 and 100'));
			}
			$clean[$from] = ['from' => $from, 'weekdays' => $days, 'percent' => $percent];
		}
		ksort($clean);
		return ['start' => $start, 'end' => $end, 'periods' => array_values($clean)];
	}

	/**
	 * Checks that the working patterns HR enter follow on from each other (§6.4):
	 * with a start date, the first one starts on it, and none starts after the
	 * end date. Imports keep what they bring, so only the editor checks this.
	 *
	 * @param Contract $contract as {@see validate()} returns it, periods by date
	 * @throws ValidationException
	 */
	public function assertContinuous(array $contract): void {
		$periods = $contract['periods'];
		if ($periods === [] || $contract['start'] === null) {
			return;
		}
		if ($periods[0]['from'] !== $contract['start']) {
			throw new ValidationException($this->l->t('The first working pattern starts on the start date, %s', [$contract['start']]));
		}
		$last = $periods[count($periods) - 1]['from'];
		if ($contract['end'] !== null && $last > $contract['end']) {
			throw new ValidationException($this->l->t('A working pattern starts after the end date: %s', [$last]));
		}
	}

	private function isDate(string $value): bool {
		if (!preg_match(self::DATE, $value)) {
			return false;
		}
		[$year, $month, $day] = array_map('intval', explode('-', $value));
		return checkdate($month, $day, $year);
	}

	/**
	 * @return Period
	 */
	private function describePeriod(ContractPeriod $period): array {
		return ['from' => $period->getValidFrom(), 'weekdays' => $period->getWeekdayList(), 'percent' => $period->getPercent()];
	}

	/**
	 * Keeps a change of someone's vacation days in their history, next to the
	 * contract and the carry-over rule: one entry per figure, like the
	 * entitlement's own history (§6.1).
	 *
	 * @param 'base_days'|'carry_over_days'|'manual_adjustment' $figure
	 */
	public function recordEntitlementChange(string $uid, ?string $actor, int $year, int $typeId, string $figure, float $before, float $after): void {
		$this->record(
			$uid,
			EmployeeChange::ENTITLEMENT,
			['year' => $year, 'typeId' => $typeId, 'figure' => $figure, 'days' => round($before, 1)],
			['year' => $year, 'typeId' => $typeId, 'figure' => $figure, 'days' => round($after, 1)],
			$actor,
		);
	}

	private function record(string $uid, string $field, mixed $before, mixed $after, ?string $actor): void {
		$change = new EmployeeChange();
		$change->setEmployeeUid($uid);
		$change->setActorUid($actor);
		$change->setField($field);
		$change->setDetail(json_encode(['before' => $before, 'after' => $after], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
		$change->setCreatedAt($this->clock->now());
		$this->history->insert($change);
	}
}
