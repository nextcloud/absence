<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\RequestEvent;
use OCA\Absence\Db\RequestEventMapper;
use OCA\Absence\Exception\ValidationException;
use OCP\AppFramework\Db\TTransactional;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * JSON import of past leave (§6.5): the move from a shared calendar, where the
 * leave people already took has to land in the app as approved, HR-recorded
 * leave so their balances count it as used.
 *
 * Each entry is `{user, type?, from, to, workingDays, note?}`, `user` being a
 * uid or an e-mail address as in the entitlement import (§6.3). Like that
 * import it is all-or-nothing: one invalid entry and nothing is written.
 * Leave already in the app (same person, type and dates, still in force) is
 * skipped, so the same file can be imported twice. An entry that overlaps other
 * leave of that person, in the app and still in force or earlier in the file,
 * is invalid. So is an entry for the HR member who imports the list.
 *
 * The leave already sits in the old calendar and its owners know about it, so
 * the import has no side effects: no notification, e-mail, activity, CalDAV
 * write or {@see \OCA\Absence\Event\LeaveRequestChangedEvent}. Each request
 * gets a `request_imported` history event and the whole import one entry in
 * the server log.
 */
class LeaveImportService {
	use TTransactional;
	use DateRangeTrait;
	use WorkingDaysGuardTrait;

	public const MAX_ENTRIES = 5000;
	private const MAX_NOTE_LENGTH = 2000;
	private const EARLIEST = '2000-01-01';
	private const LATEST = '2100-12-31';

	public function __construct(
		private EmployeeDirectory $employees,
		private LeaveTypeMapper $leaveTypeMapper,
		private LeaveRequestMapper $requestMapper,
		private RequestEventMapper $eventMapper,
		private ManagerResolver $managerResolver,
		private IUserManager $userManager,
		private ClockService $clock,
		private IL10N $l,
		private LoggerInterface $logger,
		private IDBConnection $db,
		private IEventDispatcher $dispatcher,
	) {
	}

	/**
	 * Validate the whole list without writing anything: what would be added per
	 * person, what is skipped as already there, and every invalid entry with its
	 * 1-based position. While `errors` is not empty, {@see import()} refuses to write.
	 *
	 * @param ?string $actorUid the HR member importing, null from occ
	 * @return array{entries: int, days: float, skipped: int, people: list<array{uid: string, name: string, entries: int, days: float, skipped: int}>, errors: list<array{entry: int, user: string, message: string}>}
	 * @throws ValidationException when the input is not a list of entries at all
	 */
	public function preview(#[\SensitiveParameter] string $json, ?string $actorUid = null): array {
		return $this->analyse($json, $actorUid)[0];
	}

	/**
	 * @return array{0: array{entries: int, days: float, skipped: int, people: list<array{uid: string, name: string, entries: int, days: float, skipped: int}>, errors: list<array{entry: int, user: string, message: string}>}, 1: list<array{uid: string, type: LeaveType, from: string, to: string, workingDays: float, note: ?string}>}
	 * @throws ValidationException
	 */
	private function analyse(#[\SensitiveParameter] string $json, ?string $actorUid): array {
		$entries = $this->decode($json);
		$types = [];
		foreach ($this->leaveTypeMapper->findAll() as $type) {
			$types[$type->getKey()] = $type;
		}

		$plan = [];
		$errors = [];
		$people = [];
		/** @var array<string, list<array{key: string, from: string, to: string, entry: ?int}>> $booked uid => leave in force and, with their position, the entries before this one */
		$booked = [];
		foreach ($entries as $i => $entry) {
			$user = is_array($entry) && is_scalar($entry['user'] ?? null) ? trim((string)$entry['user']) : '';
			try {
				$row = $this->validate($entry, $types, $actorUid);
			} catch (ValidationException $e) {
				$errors[] = ['entry' => $i + 1, 'user' => $user, 'message' => $e->getMessage()];
				continue;
			}
			$uid = $row['uid'];
			if (!isset($booked[$uid])) {
				$booked[$uid] = [];
				foreach ($this->requestMapper->findAllForEmployee($uid) as $request) {
					if (in_array($request->getStatus(), LeaveRequest::ACTIVE_STATUSES, true)) {
						$booked[$uid][] = ['key' => $this->key($request->getTypeId(), $request->getStartDate(), $request->getEndDate()), 'from' => $request->getStartDate(), 'to' => $request->getEndDate(), 'entry' => null];
					}
				}
				$people[$uid] = ['uid' => $uid, 'name' => $this->userManager->getDisplayName($uid) ?? $uid, 'entries' => 0, 'days' => 0.0, 'skipped' => 0];
			}
			$key = $this->key((int)$row['type']->getId(), $row['from'], $row['to']);
			$overlapped = null;
			foreach ($booked[$uid] as $other) {
				// The same leave again, in the app or earlier in this file, is a duplicate
				if ($other['key'] === $key) {
					$people[$uid]['skipped']++;
					continue 2;
				}
				if ($other['from'] <= $row['to'] && $other['to'] >= $row['from']) {
					$overlapped ??= $other;
				}
			}
			if ($overlapped !== null) {
				$errors[] = ['entry' => $i + 1, 'user' => $user, 'message' => $overlapped['entry'] === null
					? $this->l->t('Overlaps leave already in the app (%1$s to %2$s)', [$overlapped['from'], $overlapped['to']])
					: $this->l->t('Overlaps entry %d of this list', [$overlapped['entry']])];
				continue;
			}
			$booked[$uid][] = ['key' => $key, 'from' => $row['from'], 'to' => $row['to'], 'entry' => $i + 1];
			$people[$uid]['entries']++;
			$people[$uid]['days'] += $row['workingDays'];
			$plan[] = $row;
		}

		$people = array_values($people);
		usort($people, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
		return [[
			'entries' => count($plan),
			'days' => (float)array_sum(array_column($people, 'days')),
			'skipped' => (int)array_sum(array_column($people, 'skipped')),
			'people' => $people,
			'errors' => $errors,
		], $plan];
	}

	/**
	 * Book every valid entry as approved leave, in one transaction.
	 *
	 * @param ?string $actorUid the HR member importing, null from occ
	 * @return array{entries: int, days: float, skipped: int, people: list<array{uid: string, name: string, entries: int, days: float, skipped: int}>, errors: list<array{entry: int, user: string, message: string}>} what was imported, as {@see preview()} reports it
	 * @throws ValidationException if any entry is invalid; nothing is written then
	 */
	public function import(#[\SensitiveParameter] string $json, ?string $actorUid): array {
		[$preview, $plan] = $this->analyse($json, $actorUid);
		if ($preview['errors'] !== []) {
			throw new ValidationException($this->l->n(
				'Nothing was imported: %n entry is invalid.',
				'Nothing was imported: %n entries are invalid.',
				count($preview['errors']),
			));
		}

		$now = $this->clock->now();
		$this->atomic(function () use ($plan, $actorUid, $now): void {
			foreach ($plan as $row) {
				$uid = $row['uid'];
				$request = new LeaveRequest();
				$request->setEmployeeUid($uid);
				$request->setManagerUid($this->managerResolver->getManagerUid($uid));
				$request->setTypeId((int)$row['type']->getId());
				$request->setStartDate($row['from']);
				$request->setEndDate($row['to']);
				$request->setWorkingDays($row['workingDays']);
				$request->setReason($row['note']);
				$request->setStatus(LeaveRequest::STATUS_APPROVED);
				$request->setDecidedBy($actorUid);
				$request->setDecidedAt($now);
				$request->setEscalated(false);
				$request->setCreatedAt($now);
				$request->setUpdatedAt($now);
				$request = $this->requestMapper->insert($request);

				$event = new RequestEvent();
				$event->setRequestId((int)$request->getId());
				$event->setActorUid($actorUid);
				$event->setEventType(RequestEvent::TYPE_IMPORTED);
				$event->setDetail($this->detail($row, false));
				$event->setHrDetail($row['note'] !== null ? $this->detail($row, true) : null);
				$event->setConfidential($row['type']->getHrOnly());
				$event->setCreatedAt($now);
				$this->eventMapper->insert($event);
			}
		}, $this->db);

		$this->logger->info('Absence action: leave_imported', [
			'app' => 'absence',
			'action' => 'leave_imported',
			'actor' => $actorUid,
			'entries' => $preview['entries'],
			'skipped' => $preview['skipped'],
			'people' => count(array_filter($preview['people'], static fn (array $p): bool => $p['entries'] > 0)),
			'workingDays' => $preview['days'],
		]);
		$this->dispatcher->dispatchTyped(Operation::RequestsImported->event(
			'Absence leave import of %s entries by %s', ['count' => (string)$preview['entries'], 'actor' => $actorUid ?? 'system'],
		));
		return $preview;
	}

	/**
	 * @return list<mixed>
	 * @throws ValidationException
	 */
	private function decode(#[\SensitiveParameter] string $json): array {
		if (strlen($json) > EmployeeJsonService::SIZE_LIMIT) {
			throw new ValidationException($this->l->t('The list is too large: at most %d MB', [EmployeeJsonService::SIZE_LIMIT / 1024 / 1024]));
		}
		try {
			$entries = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new ValidationException($this->l->t('This is not valid JSON: %s', [$e->getMessage()]));
		}
		if (!is_array($entries) || !array_is_list($entries) || $entries === []) {
			throw new ValidationException($this->l->t('Expected a list of leave, like [{"user": "alice", "from": "2026-03-02", "to": "2026-03-06", "workingDays": 5}]'));
		}
		if (count($entries) > self::MAX_ENTRIES) {
			throw new ValidationException($this->l->t('At most %d entries per import', [self::MAX_ENTRIES]));
		}
		return $entries;
	}

	/**
	 * @param array<string, LeaveType> $types by key
	 * @return array{uid: string, type: LeaveType, from: string, to: string, workingDays: float, note: ?string}
	 * @throws ValidationException
	 */
	private function validate(#[\SensitiveParameter] mixed $entry, array $types, ?string $actorUid): array {
		if (!is_array($entry)) {
			throw new ValidationException($this->l->t('Not an object'));
		}
		$user = is_scalar($entry['user'] ?? null) ? trim((string)$entry['user']) : '';
		$uid = $this->employees->resolveUser($user);
		if ($uid === null) {
			throw new ValidationException($this->l->t('Unknown user "%s"', [$user]));
		}
		if (!$this->employees->isEmployee($uid)) {
			throw new ValidationException($this->l->t('"%s" is not an employee', [$uid]));
		}
		// Imported leave is approved as it is booked, and nobody approves their own.
		if ($uid === $actorUid) {
			throw new ValidationException($this->l->t('Somebody else from HR has to import your own leave'));
		}

		$key = is_string($entry['type'] ?? null) && trim($entry['type']) !== '' ? trim($entry['type']) : LeaveType::ANNUAL_KEY;
		$type = $types[$key] ?? null;
		if ($type === null || !$type->getEnabled()) {
			throw new ValidationException($this->l->t('Unknown leave type "%s"', [$key]));
		}

		[$from, $to] = $this->assertValidRange(
			is_string($entry['from'] ?? null) ? $entry['from'] : '',
			is_string($entry['to'] ?? null) ? $entry['to'] : '',
		);
		if ($from < self::EARLIEST || $to > self::LATEST) {
			throw new ValidationException($this->l->t('The dates must be between 2000 and 2100.'));
		}
		$workingDays = $this->normaliseWorkingDays($entry['workingDays'] ?? null);
		$this->assertWorkingDaysFitRange($workingDays, $from, $to);

		$note = is_string($entry['note'] ?? null) ? trim($entry['note']) : '';
		if (mb_strlen($note) > self::MAX_NOTE_LENGTH) {
			throw new ValidationException($this->l->t('The note is too long.'));
		}
		// as when the leave is asked for in the app, such as what a compensatory day makes up for
		if ($note === '' && $type->getRequiresNote()) {
			throw new ValidationException($this->l->t('%s needs a note.', [$type->getLabel()]));
		}

		return ['uid' => $uid, 'type' => $type, 'from' => $from, 'to' => $to, 'workingDays' => $workingDays, 'note' => $note !== '' ? $note : null];
	}

	private function key(int $typeId, string $from, string $to): string {
		return $typeId . '/' . $from . '/' . $to;
	}

	/**
	 * @param array{uid: string, type: LeaveType, from: string, to: string, workingDays: float, note: ?string} $row
	 * @param bool $withNote whether to quote the note, which only HR is shown (§3.7)
	 */
	private function detail(#[\SensitiveParameter] array $row, bool $withNote): string {
		$days = rtrim(rtrim(number_format($row['workingDays'], 1, '.', ''), '0'), '.');
		$range = $row['from'] === $row['to'] ? $row['from'] : $row['from'] . ' – ' . $row['to'];
		$parts = [$row['type']->getLabel() . ', ' . $range . ' (' . $days . ($days === '1' ? ' day' : ' days') . ')'];
		if ($withNote && $row['note'] !== null) {
			$parts[] = 'Note: “' . $row['note'] . '”';
		}
		$parts[] = 'Imported by HR';
		return implode(' · ', $parts);
	}
}
