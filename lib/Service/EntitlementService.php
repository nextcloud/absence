<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\Db\Entitlement;
use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Db\EntitlementEventMapper;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Entitlement management for HR and the year-rollover / carry-over logic (§6).
 *
 * @psalm-import-type CarryOverRuleValues from ConfigService
 * @psalm-import-type AbsenceDefaultPreview from ResponseDefinitions
 */
class EntitlementService {
	use TTransactional;

	public function __construct(
		private EntitlementMapper $entitlementMapper,
		private EntitlementEventMapper $eventMapper,
		private LeaveRequestMapper $requestMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private BalanceService $balanceService,
		private ConfigService $config,
		private ClockService $clock,
		private ActivityPublisher $activity,
		private EmployeeDirectory $employees,
		private EntitlementValidator $validator,
		private IDBConnection $db,
		private IL10N $l,
		private LoggerInterface $logger,
		private AuditLog $audit,
		private EmployeeService $employeeService,
	) {
	}

	/**
	 * @return list<Entitlement>
	 */
	public function listForEmployee(string $employeeUid, ?int $year = null): array {
		return $this->entitlementMapper->findForEmployee($employeeUid, $year);
	}

	/**
	 * Update an entitlement row (HR). Manual adjustments require a note (§6.1).
	 *
	 * Two ways to move the manual adjustment, and the difference matters:
	 *
	 *  - `adjustmentDelta` **adds to** what is already there. This is how corrections
	 *    are actually made — "+2 for the wedding", later "−2, booked in error" — and
	 *    the two must cancel to nothing.
	 *  - `manualAdjustment` **sets** the running total outright, for the rare case of
	 *    overwriting it wholesale.
	 *
	 * Sending both is refused rather than guessed at.
	 *
	 * @param array{baseDays?:float,carryOverDays?:float,manualAdjustment?:float,adjustmentDelta?:float,adjustmentNote?:string} $data
	 */
	public function update(?string $actorUid, int $id, #[\SensitiveParameter] array $data): Entitlement {
		if (array_key_exists('adjustmentDelta', $data) && array_key_exists('manualAdjustment', $data)) {
			throw new ValidationException($this->l->t('Send either an adjustment to apply or an absolute adjustment, not both.'));
		}
		$this->validator->assertFigures($data);
		if ($actorUid !== null) {
			try {
				$this->assertNotOwn($actorUid, $this->entitlementMapper->find($id)->getEmployeeUid());
			} catch (DoesNotExistException) {
				throw new NotFoundException($this->l->t('Entitlement not found'));
			}
		}
		$note = trim((string)($data['adjustmentNote'] ?? ''));
		$delta = (float)($data['adjustmentDelta'] ?? 0.0);
		if (abs($delta) <= 0.001) {
			$delta = 0.0;
		} elseif ($note === '') {
			throw new ValidationException($this->l->t('A note is required when adjusting an entitlement.'));
		}

		// One transaction: the figures and their history are saved together or not at all.
		[$ent, $changes] = $this->atomic(function () use ($actorUid, $id, $data, $note, $delta): array {
			if ($delta !== 0.0) {
				// A correction on top of whatever corrections came before, so "+2" and a
				// later "-2" cancel. Added by the database, not to a value read earlier:
				// a correction somebody else saves at the same moment is kept too.
				$this->entitlementMapper->addToManualAdjustment($id, $delta);
			}
			try {
				$ent = $this->entitlementMapper->find($id);
			} catch (DoesNotExistException) {
				throw new NotFoundException($this->l->t('Entitlement not found'));
			}
			// Read before any setter runs: these are what the history reports moving from.
			$before = [
				EntitlementEvent::FIELD_BASE_DAYS => $ent->getBaseDays(),
				EntitlementEvent::FIELD_CARRY_OVER_DAYS => $ent->getCarryOverDays(),
				EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => round($ent->getManualAdjustment() - $delta, 1),
			];

			if (array_key_exists('baseDays', $data)) {
				$ent->setBaseDays((float)$data['baseDays']);
			}
			if (array_key_exists('carryOverDays', $data)) {
				$ent->setCarryOverDays((float)$data['carryOverDays']);
			}
			if (array_key_exists('manualAdjustment', $data)) {
				$adjustment = (float)$data['manualAdjustment'];
				if ($adjustment !== $ent->getManualAdjustment() && $note === '') {
					throw new ValidationException($this->l->t('A note is required when adjusting an entitlement.'));
				}
				$ent->setManualAdjustment($adjustment);
			}
			$ent->setUpdatedAt($this->clock->now());
			$ent = $this->entitlementMapper->update($ent);

			return [$ent, $this->recordChanges($actorUid, $ent, $before, $note)];
		}, $this->db);

		$this->activity->publish(ActivityPublisher::SUBJECT_BALANCE_ADJUSTED, [
			'employee' => $ent->getEmployeeUid(),
			'year' => $ent->getYear(),
			// Carried so the activity entry can say what happened rather than only
			// that something did. Empty when a save changed no figure.
			'summary' => $this->summarise($changes),
			'note' => $note,
		], $actorUid === null ? [$ent->getEmployeeUid()] : [$ent->getEmployeeUid(), $actorUid]);
		$this->logger->info('Absence action: entitlement_updated', [
			'app' => 'absence',
			'action' => 'entitlement_updated',
			'actor' => $actorUid,
			'entitlementId' => $ent->getId(),
			'employee' => $ent->getEmployeeUid(),
			'year' => $ent->getYear(),
		]);
		$this->audit->record(
			Operation::EntitlementUpdated, 'Absence entitlement %s updated by %s', ['entitlementId' => (string)$ent->getId(), 'actor' => $actorUid ?? 'system'],
		);
		$this->refreshCarryOver($ent->getEmployeeUid(), $ent->getYear());
		return $ent;
	}

	/**
	 * Create (or fetch) the entitlement row for a single employee and apply the
	 * given values (HR). Unlike bulkSet() this never touches other employees.
	 *
	 * @param array{baseDays?:float,carryOverDays?:float,manualAdjustment?:float,adjustmentDelta?:float,adjustmentNote?:string} $data
	 */
	public function setForEmployee(?string $actorUid, string $employeeUid, int $year, int $typeId, #[\SensitiveParameter] array $data): Entitlement {
		// Also rejects guests: they have no entitlement to set (§2.2).
		$employeeUid = $this->employees->canonicalUid($employeeUid);
		if ($employeeUid === null || !$this->employees->isEmployee($employeeUid)) {
			throw new ValidationException($this->l->t('Unknown employee.'));
		}
		$this->assertNotOwn($actorUid, $employeeUid);
		$this->assertCountingType($typeId);
		$this->validator->assertYear($year);
		$this->validator->assertFigures($data);
		$ent = $this->balanceService->ensureEntitlement($employeeUid, $year, $typeId);
		return $this->update($actorUid, $ent->getId(), $data);
	}

	/**
	 * Bulk-set the base entitlement for a whole group (or everyone) for a year,
	 * for a given counting leave type (§6.1). All or nothing, and recorded in each
	 * employee's entitlement history like a single edit.
	 *
	 * The actor's own entitlement is left out: somebody else changes it.
	 *
	 * @return array{affected: int, ownSkipped: bool} the employees changed, and
	 *                                                whether the actor's own entitlement was left out
	 */
	public function bulkSet(string $actorUid, int $year, int $typeId, float $baseDays, ?string $group): array {
		$this->validator->assertYear($year);
		$this->validator->assertFigures(['baseDays' => $baseDays]);
		$this->assertCountingType($typeId);
		[$changed, $ownSkipped] = $this->atomic(function () use ($actorUid, $year, $typeId, $baseDays, $group): array {
			$changed = [];
			$ownSkipped = false;
			foreach ($this->targetUids($group) as $uid) {
				if ($uid === $actorUid) {
					$ownSkipped = true;
					continue;
				}
				$ent = $this->balanceService->ensureEntitlement($uid, $year, $typeId);
				$before = [
					EntitlementEvent::FIELD_BASE_DAYS => $ent->getBaseDays(),
					EntitlementEvent::FIELD_CARRY_OVER_DAYS => $ent->getCarryOverDays(),
					EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => $ent->getManualAdjustment(),
				];
				$ent->setBaseDays($baseDays);
				$ent->setUpdatedAt($this->clock->now());
				$ent = $this->entitlementMapper->update($ent);
				$this->recordChanges($actorUid, $ent, $before, '');
				$changed[] = $uid;
			}
			return [$changed, $ownSkipped];
		}, $this->db);
		foreach ($changed as $uid) {
			$this->refreshCarryOver($uid, $year);
		}
		$count = count($changed);
		$this->logger->info('Absence action: entitlement_bulk_set', [
			'app' => 'absence',
			'action' => 'entitlement_bulk_set',
			'actor' => $actorUid,
			'year' => $year,
			'typeId' => $typeId,
			'baseDays' => $baseDays,
			'group' => $group,
			'affected' => $count,
		]);
		$this->audit->record(
			Operation::EntitlementsUpdated, 'Absence entitlements of leave type %s for %s set for %s people', ['leaveTypeId' => (string)$typeId, 'year' => (string)$year, 'count' => (string)$count],
		);
		return ['affected' => $count, 'ownSkipped' => $ownSkipped];
	}

	/**
	 * A new default can count from this year or the next: the past keeps the
	 * default it had (§6.1).
	 *
	 * @throws ValidationException
	 */
	private function assertDefaultChange(float $to, int $year): void {
		$this->validator->assertFigures(['baseDays' => $to]);
		$thisYear = $this->clock->serverYear();
		if ($year !== $thisYear && $year !== $thisYear + 1) {
			throw new ValidationException($this->l->t('A new default counts from this year or the next.'));
		}
	}

	/**
	 * uid => the annual entitlement stored for $year.
	 *
	 * @return array<string, Entitlement>
	 */
	private function annualRows(int $year, int $annualTypeId): array {
		$rows = [];
		foreach ($this->entitlementMapper->findForYear($year) as $ent) {
			if ($ent->getTypeId() === $annualTypeId) {
				$rows[$ent->getEmployeeUid()] = $ent;
			}
		}
		return $rows;
	}

	/**
	 * Whose vacation days of $year a default changing from $from to $to would
	 * move, the actor's included: their base as it stands, the new default for
	 * their working days as the base the following years start from (§6.6), the
	 * adjustment of $year for the months outside their contract and whether
	 * their days look set by hand (§6.1). Next to them, how many keep their days.
	 *
	 * @return array{list<array{uid: string, current: float, proposed: float, adjustment: float, months: int, setByHand: bool, daysPerWeek: float, start: ?string, end: ?string}>, int}
	 */
	private function defaultChanges(int $annualTypeId, float $from, float $to, int $year): array {
		$thisYear = $this->clock->serverYear();
		$stored = $this->annualRows($year, $annualTypeId);
		// Without a row for next year, the rollover continues this year's base
		$continued = $year > $thisYear ? $this->annualRows($thisYear, $annualTypeId) : [];
		$default = $this->config->getDefaultEntitlement();
		$active = array_values($this->employees->listActive());
		$this->employeeService->preload($active);

		$changes = [];
		$unchanged = 0;
		foreach ($active as $uid) {
			if (!$this->balanceService->isEmployedIn($uid, $year)) {
				continue;
			}
			$contract = $this->employeeService->getContract($uid);
			$proRata = ProRataService::compute($to, $year, $contract);
			$proposed = ProRataService::yearlyBase($to, $year, $contract);
			$value = ($stored[$uid] ?? $continued[$uid] ?? null)?->getBaseDays();
			$current = $value ?? $default;
			// Only a row of the year holds an adjustment of it: the rollover starts the next one at 0
			$adjustment = ProRataService::remainingCut($proRata['days'], $proposed, isset($stored[$uid]) ? $stored[$uid]->getManualAdjustment() : 0.0);
			if (abs($current - $proposed) < 0.001 && $adjustment === 0.0) {
				$unchanged++;
				continue;
			}
			// What the old default gave: in full, for the working days, or for the
			// months of the contract as bases used to be. A base continued from
			// this year was worked out for this year.
			$years = !isset($stored[$uid]) && isset($continued[$uid]) ? [$year, $thisYear] : [$year];
			$fromDefault = [$from];
			foreach ($years as $fromYear) {
				$fromDefault[] = ProRataService::yearlyBase($from, $fromYear, $contract);
				$fromDefault[] = ProRataService::compute($from, $fromYear, $contract)['days'];
			}
			$changes[] = [
				'uid' => $uid,
				'current' => $current,
				'proposed' => $proposed,
				'adjustment' => $adjustment,
				'months' => $proRata['months'],
				'setByHand' => $value !== null && array_filter($fromDefault, static fn (float $days): bool => abs($days - $value) < 0.001) === [],
				'daysPerWeek' => $proRata['daysPerWeek'],
				'start' => $contract['start'],
				'end' => $contract['end'],
			];
		}
		return [$changes, $unchanged];
	}

	/**
	 * What a default changing from $from to $to from $year on would give each
	 * employee who works that year (§6.1), for HR to pick who gets it before
	 * the default changes. The actor's own days are left out: somebody else
	 * changes them.
	 *
	 * @return AbsenceDefaultPreview
	 * @throws ValidationException
	 */
	public function previewDefault(string $actorUid, float $from, float $to, int $year): array {
		$this->assertDefaultChange($to, $year);
		$annualTypeId = $this->annualTypeId();
		if ($annualTypeId === null) {
			return ['year' => $year, 'rows' => [], 'unchanged' => 0, 'ownSkipped' => false];
		}
		[$changes, $unchanged] = $this->defaultChanges($annualTypeId, $from, $to, $year);
		$names = $this->employees->displayNames();
		$rows = [];
		$ownSkipped = false;
		foreach ($changes as $change) {
			if ($change['uid'] === $actorUid) {
				$ownSkipped = true;
				continue;
			}
			unset($change['months']);
			$rows[] = [
				'uid' => $change['uid'],
				'displayName' => $names[$change['uid']] ?? $change['uid'],
			] + $change;
		}
		usort($rows, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']) ?: strcmp($a['uid'], $b['uid']));
		return ['year' => $year, 'rows' => $rows, 'unchanged' => $unchanged, 'ownSkipped' => $ownSkipped];
	}

	/**
	 * Gives the employees in $uids the vacation days a default changing from
	 * $from to $to from $year on gives them (§6.1), worked out again here as
	 * previewDefault() does. Somebody it would not change is left alone, and so
	 * is the actor. All or nothing, and recorded in each entitlement history.
	 *
	 * @param list<string> $uids
	 * @return array{affected: int, ownSkipped: bool} the entitlements changed, and
	 *                                                whether the actor's own was left out
	 * @throws ValidationException
	 */
	public function applyDefault(string $actorUid, float $from, float $to, int $year, array $uids): array {
		$this->assertDefaultChange($to, $year);
		$annualTypeId = $this->annualTypeId();
		if ($annualTypeId === null) {
			return ['affected' => 0, 'ownSkipped' => false];
		}
		$ticked = array_fill_keys(array_map('strval', $uids), true);
		$apply = [];
		$ownSkipped = false;
		foreach ($this->defaultChanges($annualTypeId, $from, $to, $year)[0] as $change) {
			if ($change['uid'] === $actorUid) {
				$ownSkipped = true;
			} elseif (isset($ticked[$change['uid']])) {
				$apply[] = $change;
			}
		}
		$note = $this->l->t('Default entitlement changed from %1$s to %2$s days', [$this->days($from), $this->days($to)]);
		$this->atomic(function () use ($actorUid, $apply, $annualTypeId, $year, $note, $from, $to): void {
			foreach ($apply as $change) {
				$ent = $this->balanceService->ensureEntitlement($change['uid'], $year, $annualTypeId);
				// A row created just now reports the days the person had until now
				$before = [
					EntitlementEvent::FIELD_BASE_DAYS => $change['current'],
					EntitlementEvent::FIELD_CARRY_OVER_DAYS => $ent->getCarryOverDays(),
					EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => $ent->getManualAdjustment(),
				];
				$ent->setBaseDays($change['proposed']);
				$why = $note;
				// The months outside the contract stay in this year, the base goes on to the next
				if ($change['adjustment'] !== 0.0) {
					$ent->setManualAdjustment($ent->getManualAdjustment() + $change['adjustment']);
					$why = $this->l->t('Default entitlement changed from %1$s to %2$s days, pro rata for %3$d: employed %4$d of 12 months', [$this->days($from), $this->days($to), $year, $change['months']]);
				}
				$ent->setUpdatedAt($this->clock->now());
				$this->recordChanges($actorUid, $this->entitlementMapper->update($ent), $before, $why);
			}
		}, $this->db);
		$this->logger->info('Absence action: entitlement_default_applied', [
			'app' => 'absence',
			'action' => 'entitlement_default_applied',
			'actor' => $actorUid,
			'from' => $from,
			'to' => $to,
			'year' => $year,
			'affected' => count($apply),
		]);
		$this->audit->record(
			Operation::DefaultEntitlementApplied, 'Absence default entitlement change from %s to %s applied to %s people for %s', ['from' => $this->days($from), 'to' => $this->days($to), 'count' => (string)count($apply), 'year' => (string)$year],
		);
		return ['affected' => count($apply), 'ownSkipped' => $ownSkipped];
	}

	/**
	 * Writes down the default as it stands for every past year an employee has
	 * no annual entitlement for, so that a new default does not rewrite the
	 * past (§6.1). Call it before the default changes. No balance moves, so
	 * nothing goes to the history.
	 *
	 * @return int the entitlements created
	 */
	public function freezePastDefault(): int {
		$annualTypeId = $this->annualTypeId();
		if ($annualTypeId === null) {
			return 0;
		}
		// Before the first entitlement and the first leave there is no past to keep
		$firstLeave = $this->requestMapper->firstStartDate();
		$first = min(
			$this->entitlementMapper->firstYear() ?? PHP_INT_MAX,
			$firstLeave === null ? PHP_INT_MAX : (int)substr($firstLeave, 0, 4),
		);
		$employees = $this->employees->listAll();
		$created = 0;
		for ($year = $first; $year < $this->clock->serverYear(); $year++) {
			$has = [];
			foreach ($this->entitlementMapper->findForYear($year) as $ent) {
				if ($ent->getTypeId() === $annualTypeId) {
					$has[$ent->getEmployeeUid()] = true;
				}
			}
			foreach ($employees as $uid) {
				if (!isset($has[$uid])) {
					$this->balanceService->ensureEntitlement($uid, $year, $annualTypeId);
					$created++;
				}
			}
		}
		return $created;
	}

	/**
	 * Stores the vacation days of $year for every active employee who works that
	 * year and has none stored yet, at what their balance already counts with
	 * (§6.1). A new account gets its row on the next daily run, and a later change
	 * of the default no longer moves it by itself. No balance moves, so nothing
	 * goes to the history.
	 *
	 * @return int the entitlements created
	 */
	public function storeDefaultForYear(int $year): int {
		$annualTypeId = $this->annualTypeId();
		if ($annualTypeId === null) {
			return 0;
		}
		$has = [];
		foreach ($this->entitlementMapper->findForYear($year) as $ent) {
			if ($ent->getTypeId() === $annualTypeId) {
				$has[$ent->getEmployeeUid()] = true;
			}
		}
		$created = 0;
		foreach ($this->employees->listActive() as $uid) {
			if (isset($has[$uid]) || !$this->balanceService->isEmployedIn($uid, $year)) {
				continue;
			}
			// One employee failing must not keep the others from getting their row
			try {
				$this->balanceService->ensureEntitlement($uid, $year, $annualTypeId);
				$created++;
			} catch (\Throwable $e) {
				$this->logger->error('Absence: failed to store the default vacation days', [
					'app' => 'absence',
					'employee' => $uid,
					'year' => $year,
					'exception' => $e,
				]);
			}
		}
		if ($created > 0) {
			$this->logger->info('Absence action: default_entitlements_stored', [
				'app' => 'absence',
				'action' => 'default_entitlements_stored',
				'year' => $year,
				'created' => $created,
			]);
		}
		return $created;
	}

	/**
	 * Carry-over rollover from $fromYear into $fromYear + 1 (§6.2). Recomputed from
	 * $fromYear on every run, so running it again is safe.
	 *
	 * @return array{affected:int,skipped:int,failed:int} rows created or updated, rows
	 *                                                    left alone because their carry-over was set by hand, rows that failed
	 */
	public function rollover(int $fromYear): array {
		$toYear = $fromYear + 1;

		// [uid][typeId] => the base the new year continues: the prior year's, never
		// the global default, which would override entitlements HR customised.
		$targets = [];
		foreach ($this->entitlementMapper->findForYear($fromYear) as $prior) {
			$targets[$prior->getEmployeeUid()][$prior->getTypeId()] = $prior->getBaseDays();
		}
		// Employees without a row live on the configured default, for the annual
		// type only (§6.1): they carry over like everyone else.
		$annualTypeId = $this->annualTypeId();
		if ($annualTypeId !== null) {
			$default = $this->config->getDefaultEntitlement();
			foreach ($this->employees->listActive() as $uid) {
				$targets[$uid][$annualTypeId] ??= $default;
			}
		}

		$balances = $this->balanceService->getBalancesForEmployees(array_map('strval', array_keys($targets)), $fromYear);
		$existing = [];
		foreach ($this->entitlementMapper->findForYear($toYear) as $next) {
			$existing[$next->getEmployeeUid()][$next->getTypeId()] = $next;
		}
		$setByHand = $this->eventMapper->findIdsWithCarryOverNotSetBy($toYear, EntitlementEvent::ACTOR_SYSTEM);

		$result = ['affected' => 0, 'skipped' => 0, 'failed' => 0];
		foreach ($targets as $uid => $perType) {
			$uid = (string)$uid;
			// No entitlement for a year outside the contract (§6.4), and no carry-over
			// from one. Nor for somebody whose account is disabled: they left.
			if (!$this->balanceService->isEmployedIn($uid, $toYear) || $this->employees->isDisabled($uid)) {
				continue;
			}
			$carriesOver = $this->balanceService->isEmployedIn($uid, $fromYear);
			$rule = $this->balanceService->carryOverRule($uid, $toYear);
			foreach ($perType as $typeId => $baseDays) {
				// One employee whose rollover throws must not abort the others: log
				// the row, carry on, and report it so the caller can retry the year.
				try {
					$next = $existing[$uid][$typeId] ?? null;
					if ($next !== null && isset($setByHand[(int)$next->getId()])) {
						$result['skipped']++;
						continue;
					}
					$carry = $carriesOver ? $this->carryOverFrom($balances[$uid] ?? [], $typeId, $rule) : 0.0;
					$now = $this->clock->now();
					if ($next === null) {
						$before = 0.0;
						$next = new Entitlement();
						$next->setEmployeeUid($uid);
						$next->setYear($toYear);
						$next->setTypeId($typeId);
						$next->setBaseDays($baseDays);
						$next->setCarryOverDays($carry);
						$next->setManualAdjustment(0.0);
						$next->setCreatedAt($now);
						$next->setUpdatedAt($now);
						$next = $this->entitlementMapper->insert($next);
					} else {
						$before = $next->getCarryOverDays();
						$next->setCarryOverDays($carry);
						$next->setUpdatedAt($now);
						$next = $this->entitlementMapper->update($next);
					}
					$this->recordChanges(EntitlementEvent::ACTOR_SYSTEM, $next, [
						EntitlementEvent::FIELD_BASE_DAYS => $next->getBaseDays(),
						EntitlementEvent::FIELD_CARRY_OVER_DAYS => $before,
						EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => $next->getManualAdjustment(),
					], 'Year rollover');
					$result['affected']++;
				} catch (\Throwable $e) {
					$result['failed']++;
					$this->logger->error('Absence: failed to roll over entitlement', [
						'app' => 'absence',
						'employee' => $uid,
						'typeId' => $typeId,
						'fromYear' => $fromYear,
						'exception' => $e,
					]);
				}
			}
		}
		$this->logger->info('Absence action: carryover_rollover', [
			'app' => 'absence',
			'action' => 'carryover_rollover',
			'fromYear' => $fromYear,
			'toYear' => $toYear,
			'policy' => $this->config->getCarryOverPolicy(),
		] + $result);
		$this->audit->record(
			Operation::CarryOverApplied, 'Absence carry-over from %s to %s applied to %s entitlements', ['fromYear' => (string)$fromYear, 'toYear' => (string)$toYear, 'count' => (string)$result['affected']],
		);
		return $result;
	}

	/**
	 * What the next year would give someone's vacation if nothing else changed
	 * (§6.2a): the base the rollover continues and what it would carry over from
	 * what is left of the running year, under the rule of the next year. Null
	 * when the contract does not reach into the next year or the account is
	 * disabled, as the rollover gives them nothing either.
	 *
	 * @return array{year: int, baseDays: float, carryOverDays: float, days: float}|null
	 */
	public function estimateNextYear(string $employeeUid): ?array {
		$typeId = $this->annualTypeId();
		$year = $this->clock->serverYear();
		$nextYear = $year + 1;
		if ($typeId === null || !$this->balanceService->isEmployedIn($employeeUid, $nextYear) || $this->employees->isDisabled($employeeUid)) {
			return null;
		}
		$base = $this->config->getDefaultEntitlement();
		foreach ([$year, $nextYear] as $y) {
			foreach ($this->entitlementMapper->findForEmployee($employeeUid, $y) as $ent) {
				if ($ent->getTypeId() === $typeId) {
					$base = $ent->getBaseDays();
				}
			}
		}
		$carry = $this->balanceService->isEmployedIn($employeeUid, $year)
			? $this->carryOverFrom($this->balanceService->getBalancesForEmployees([$employeeUid], $year)[$employeeUid] ?? [], $typeId, $this->balanceService->carryOverRule($employeeUid, $nextYear))
			: 0.0;
		return ['year' => $nextYear, 'baseDays' => $base, 'carryOverDays' => $carry, 'days' => $base + $carry];
	}

	/**
	 * Recompute what someone carried into the running year after something in the
	 * year before changed: its days, an adjustment or its leave (§6.2). Only once
	 * the rollover job carried into the running year, and like it: with the rule
	 * the days were carried with, leaving a carry-over set by hand alone, and
	 * without what already expired. Changes to older years are not followed.
	 *
	 * @param int $changedYear the year that changed
	 * @return int rows changed
	 */
	public function refreshCarryOver(string $employeeUid, int $changedYear): int {
		$toYear = $this->clock->serverYear();
		if ($changedYear !== $toYear - 1 || $this->config->getLastRolloverYear() < $toYear) {
			return 0;
		}
		$rows = $this->entitlementMapper->findForEmployee($employeeUid, $toYear);
		if ($rows === [] || !$this->balanceService->isEmployedIn($employeeUid, $toYear) || $this->employees->isDisabled($employeeUid)) {
			return 0;
		}
		$setByHand = $this->eventMapper->findIdsWithCarryOverNotSetBy($toYear, EntitlementEvent::ACTOR_SYSTEM, $employeeUid);
		$carriesOver = $this->balanceService->isEmployedIn($employeeUid, $changedYear);
		$balances = $carriesOver ? $this->balanceService->getBalancesForEmployees([$employeeUid], $changedYear)[$employeeUid] ?? [] : [];
		$rule = $this->balanceService->carryOverRule($employeeUid, $toYear);
		$expiryDate = $this->balanceService->carryOverExpiryDate($toYear, $employeeUid);
		$usedByExpiry = $expiryDate !== null && $this->clock->serverToday() >= $expiryDate
			? $this->balanceService->usedDaysByCarryOverExpiry($toYear, $expiryDate, $employeeUid)[$employeeUid] ?? []
			: null;
		$changed = 0;
		foreach ($rows as $ent) {
			if (isset($setByHand[(int)$ent->getId()])) {
				continue;
			}
			$carry = $this->carryOverFrom($balances, $ent->getTypeId(), $rule);
			if ($usedByExpiry !== null) {
				$carry = $this->balanceService->carryOverKept($carry, $usedByExpiry[$ent->getTypeId()] ?? 0.0);
			}
			$before = $ent->getCarryOverDays();
			if (abs($carry - $before) < 0.001) {
				continue;
			}
			$ent->setCarryOverDays($carry);
			$ent->setUpdatedAt($this->clock->now());
			$ent = $this->entitlementMapper->update($ent);
			$this->recordChanges(EntitlementEvent::ACTOR_SYSTEM, $ent, [
				EntitlementEvent::FIELD_BASE_DAYS => $ent->getBaseDays(),
				EntitlementEvent::FIELD_CARRY_OVER_DAYS => $before,
				EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => $ent->getManualAdjustment(),
			], 'Carry-over recalculated');
			$changed++;
		}
		return $changed;
	}

	/**
	 * @param list<array<string,mixed>> $balanceRows one employee's balance rows for the year
	 * @param CarryOverRuleValues $rule
	 */
	private function carryOverFrom(array $balanceRows, int $typeId, array $rule): float {
		if ($rule['policy'] === ConfigService::CARRYOVER_NONE) {
			return 0.0;
		}
		$remaining = 0.0;
		foreach ($balanceRows as $row) {
			if ($row['typeId'] === $typeId && $row['remaining'] !== null) {
				$remaining = max(0.0, (float)$row['remaining']);
			}
		}
		if ($rule['policy'] === ConfigService::CARRYOVER_CAPPED) {
			return min($remaining, $rule['cap']);
		}
		return $remaining; // unlimited
	}

	private function annualTypeId(): ?int {
		foreach ($this->leaveTypeMapper->findAll() as $type) {
			if ($type->getKey() === LeaveType::ANNUAL_KEY && $type->getCountsAgainstBalance()) {
				return (int)$type->getId();
			}
		}
		return null;
	}

	/**
	 * Expire the carry-over that was not used by its expiry date (§6.2), the
	 * company's or the one of the person's own rule: what remains is the part
	 * covered by leave starting on or before that date. A later run finds
	 * nothing left to expire.
	 *
	 * @return int rows reduced
	 */
	public function expireCarryOver(int $year): int {
		// run from a background job: the server's today
		$today = $this->clock->serverToday();
		// [expiry date] => the days used by then, loaded once per date
		$used = [];
		$affected = 0;
		foreach ($this->entitlementMapper->findForYear($year) as $ent) {
			$carry = $ent->getCarryOverDays();
			if ($carry <= 0.0) {
				continue;
			}
			$expiryDate = $this->balanceService->carryOverExpiryDate($year, $ent->getEmployeeUid());
			if ($expiryDate === null || $today < $expiryDate) {
				continue;
			}
			$used[$expiryDate] ??= $this->balanceService->usedDaysByCarryOverExpiry($year, $expiryDate);
			$kept = $this->balanceService->carryOverKept($carry, $used[$expiryDate][$ent->getEmployeeUid()][$ent->getTypeId()] ?? 0.0);
			if ($carry - $kept < 0.001) {
				continue;
			}
			$ent->setCarryOverDays($kept);
			$ent->setUpdatedAt($this->clock->now());
			$ent = $this->entitlementMapper->update($ent);
			$this->recordChanges(EntitlementEvent::ACTOR_SYSTEM, $ent, [
				EntitlementEvent::FIELD_BASE_DAYS => $ent->getBaseDays(),
				EntitlementEvent::FIELD_CARRY_OVER_DAYS => $carry,
				EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => $ent->getManualAdjustment(),
			], 'Carry-over expired');
			$affected++;
		}
		if ($affected > 0) {
			$this->logger->info('Absence action: carryover_expired', [
				'app' => 'absence',
				'action' => 'carryover_expired',
				'year' => $year,
				'affected' => $affected,
			]);
			$this->audit->record(
				Operation::CarryOverExpired, 'Absence carry-over of %s expired on %s entitlements', ['year' => (string)$year, 'count' => (string)$affected],
			);
		}
		return $affected;
	}

	/**
	 * The chronological history of an entitlement, oldest first (§6.1).
	 *
	 * @return list<EntitlementEvent>
	 */
	public function historyFor(int $entitlementId): array {
		return $this->eventMapper->findForEntitlement($entitlementId);
	}

	/**
	 * Record one event per figure this save actually moved.
	 *
	 * One row per figure, not per save: "+2 days for the wedding" is then a fact
	 * that reads on its own, instead of something a reader has to diff out of a
	 * blob. The note is attached to every figure the save touched, because it is
	 * the reason the whole save happened.
	 *
	 * Best-effort, like the request timeline: an unwritable history must not cost
	 * HR the adjustment they just made.
	 *
	 * @param array<string,float> $before figure => value before the save
	 * @return EntitlementEvent[] the events actually written
	 */
	private function recordChanges(?string $actorUid, Entitlement $ent, array $before, #[\SensitiveParameter] string $note): array {
		$after = [
			EntitlementEvent::FIELD_BASE_DAYS => $ent->getBaseDays(),
			EntitlementEvent::FIELD_CARRY_OVER_DAYS => $ent->getCarryOverDays(),
			EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => $ent->getManualAdjustment(),
		];
		$written = [];
		foreach ($after as $field => $newValue) {
			$oldValue = $before[$field];
			// Float equality is the wrong test for days entered as decimals.
			if (abs($newValue - $oldValue) < 0.001) {
				continue;
			}
			try {
				$event = new EntitlementEvent();
				$event->setEntitlementId((int)$ent->getId());
				$event->setEmployeeUid($ent->getEmployeeUid());
				$event->setActorUid($actorUid);
				$event->setField($field);
				$event->setOldValue($oldValue);
				$event->setNewValue($newValue);
				$event->setNote($note !== '' ? $note : null);
				$event->setCreatedAt($this->clock->now());
				$written[] = $this->eventMapper->insert($event);
				// What someone changed by hand also reads in the profile history;
				// the rollover and the expiry stay in the vacation history alone.
				if ($actorUid !== EntitlementEvent::ACTOR_SYSTEM) {
					$this->employeeService->recordEntitlementChange($ent->getEmployeeUid(), $actorUid, $ent->getYear(), $ent->getTypeId(), $field, $oldValue, $newValue);
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Absence: could not record entitlement history', ['exception' => $e]);
			}
		}
		return $written;
	}

	/**
	 * The changes as one short line, for the activity feed and the log.
	 *
	 * @param EntitlementEvent[] $changes
	 */
	private function summarise(array $changes): string {
		$labels = [
			EntitlementEvent::FIELD_BASE_DAYS => 'base',
			EntitlementEvent::FIELD_CARRY_OVER_DAYS => 'carry-over',
			EntitlementEvent::FIELD_MANUAL_ADJUSTMENT => 'adjustment',
		];
		$parts = [];
		foreach ($changes as $change) {
			$delta = $change->getNewValue() - $change->getOldValue();
			$parts[] = ($labels[$change->getField()] ?? $change->getField())
				. ' ' . ($delta > 0 ? '+' : '−') . $this->days(abs($delta));
		}
		return implode(', ', $parts);
	}

	/** A day count without a trailing `.0`. */
	private function days(float $value): string {
		return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
	}

	/**
	 * Nobody changes their own entitlement (§5.5): somebody else from HR does.
	 * occ has no actor and may.
	 *
	 * @throws ForbiddenException
	 */
	private function assertNotOwn(?string $actorUid, string $employeeUid): void {
		if ($actorUid !== null && $actorUid === $employeeUid) {
			throw new ForbiddenException($this->l->t('Somebody else from HR has to change your own entitlement.'));
		}
	}

	/**
	 * An entitlement is only meaningful for a type that counts against the balance,
	 * and only for a type that exists.
	 *
	 * The mapper throws DoesNotExistException, which is not an AbsenceException, so
	 * letting it out turns a stale type id — an HR form left open while somebody else
	 * removed the type — into "An unexpected error occurred" and a 500 in the log,
	 * rather than a 422 saying what was wrong.
	 *
	 * @throws ValidationException
	 */
	private function assertCountingType(int $typeId): void {
		try {
			$type = $this->leaveTypeMapper->find($typeId);
		} catch (DoesNotExistException) {
			throw new ValidationException($this->l->t('Unknown leave type.'));
		}
		if (!$type->getCountsAgainstBalance()) {
			throw new ValidationException($this->l->t('Entitlements only apply to leave types that count against the balance.'));
		}
	}

	/**
	 * @return string[]
	 */
	private function targetUids(?string $group): array {
		return $this->employees->listActiveInGroup($group);
	}
}
