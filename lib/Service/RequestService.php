<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Api\AbsenceProvider;
use OCA\Absence\AuditLog\Operation;
use OCA\Absence\Db\Attachment;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\RequestComment;
use OCA\Absence\Db\RequestCommentMapper;
use OCA\Absence\Db\RequestEvent;
use OCA\Absence\Db\RequestEventMapper;
use OCA\Absence\Event\LeaveRequestChangedEvent;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * The workflow orchestrator: enforces the request state machine (§4) and the
 * apply / review / edit / withdraw / escalate flows (§5), coordinating balances,
 * notifications and activity.
 *
 * Two rules hold throughout:
 *
 *  - Every sequence that writes more than one row runs inside a transaction, so
 *    a half-applied workflow cannot survive a failure. The dangerous case is
 *    approving an edit: the new request is approved and the request it
 *    supersedes is retired, and if only the first half landed the employee would
 *    hold two overlapping approved requests, both counted against the balance.
 *  - Anything that decides "may this be written?" by reading first — the overlap
 *    check above all — runs while holding {@see withEmployeeLock()} for that
 *    employee, because the check and the write are otherwise two steps that a
 *    concurrent request can interleave.
 *
 * External side effects (notifications, activity) deliberately happen
 * *after* the transaction commits: they are not rollback-able, so firing them
 * from inside would announce leave that the database then refused.
 *
 * @psalm-import-type AbsenceRequest from ResponseDefinitions
 * @psalm-import-type AbsenceRequestBalance from ResponseDefinitions
 * @psalm-import-type AbsenceRequestComment from ResponseDefinitions
 * @psalm-import-type AbsenceRequestCommentRecord from ResponseDefinitions
 * @psalm-import-type AbsenceRequestDecision from ResponseDefinitions
 * @psalm-import-type AbsenceRequestDetail from ResponseDefinitions
 * @psalm-import-type AbsenceRequestEvent from ResponseDefinitions
 * @psalm-import-type AbsenceRequestEventRecord from RequestEvent
 * @psalm-import-type AbsenceRequestListItem from ResponseDefinitions
 */
class RequestService {
	use TTransactional {
		atomic as private transactional;
	}
	use WorkingDaysGuardTrait;
	use DateRangeTrait;

	/** Change events of the running transaction, dispatched once it commits */
	private array $pendingEvents = [];

	/** Cap on free-text fields to keep rows bounded and prevent storage abuse. */
	private const MAX_REASON_LENGTH = 2000;
	private const MAX_COMMENT_LENGTH = 4000;

	/** Longest leave somebody may apply for themselves, in days from start to end. */
	private const MAX_SPAN_DAYS = 366;
	/** HR records long leave too (parental leave); the coverage view reads this much. */
	private const MAX_HR_SPAN_DAYS = 3660;
	/** History entry for a change of the disability flag, shown to HR only (§5.8) */
	public const EVENT_DISABILITY = 'disability_changed';

	public function __construct(
		private LeaveRequestMapper $requestMapper,
		private RequestCommentMapper $commentMapper,
		private RequestEventMapper $eventMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private ManagerResolver $managerResolver,
		private PermissionService $permission,
		private ClockService $clock,
		private CoverageService $coverage,
		private BalanceService $balances,
		private NoticeService $notice,
		private NotificationService $notifications,
		private ActivityPublisher $activity,
		private EmployeeDirectory $employees,
		private AttachmentService $attachments,
		private IUserManager $userManager,
		private IL10N $l,
		private LoggerInterface $logger,
		private IDBConnection $db,
		private ILockingProvider $lockingProvider,
		private AbsenceProvider $absenceProvider,
		private IEventDispatcher $eventDispatcher,
		private ReplacementService $replacements,
		private ConfigService $config,
		private WorkingDayCounter $workingDayCounter,
		private ManagerAvailability $availability,
	) {
	}

	/**
	 * TTransactional::atomic(), plus the change events: queued while the
	 * transaction runs, dispatched after the outermost commit, dropped on rollback.
	 */
	protected function atomic(callable $fn, IDBConnection $db): mixed {
		try {
			$result = $this->transactional($fn, $db);
		} catch (\Throwable $e) {
			if (!$db->inTransaction()) {
				$this->pendingEvents = [];
			}
			throw $e;
		}
		if (!$db->inTransaction()) {
			$this->dispatchPendingEvents();
		}
		return $result;
	}

	/**
	 * Run $fn while holding an exclusive lock on one employee's requests.
	 *
	 * The overlap rule ("no two requests covering the same day") cannot be
	 * expressed as a database constraint — it is a range comparison, not an
	 * equality — so it has to be enforced by reading before writing. That read
	 * and the following write are only safe together if nothing else is writing
	 * for the same employee at the same time, which is what this serialises.
	 * Scoped per employee so unrelated people never wait on each other.
	 *
	 * The provider does not queue: if someone else holds the lock this fails
	 * immediately rather than blocking a web request, and the caller is asked to
	 * retry. Losing the race is rare and retrying is cheap, whereas holding a PHP
	 * worker open waiting for a lock is not.
	 *
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 * @throws ConflictException if a competing write holds the lock
	 */
	private function withEmployeeLock(string $employeeUid, callable $fn): mixed {
		// Hashed: the lock table's key column holds 64 characters, a uid alone can be that long.
		$key = 'absence/employee/' . md5($employeeUid);
		try {
			$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE, 'leave of ' . $employeeUid);
		} catch (LockedException) {
			throw new ConflictException($this->l->t('Another change to this leave is being processed. Please try again.'));
		}
		try {
			return $fn();
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * The request as it is now, for a transition (§4) to decide on. Call it inside
	 * the transaction: the row stays locked until that ends, so the status checked
	 * here is the status the write replaces, with or without {@see withEmployeeLock()}.
	 *
	 * @param string[] $from statuses the transition may start from
	 * @param ?\DateTimeInterface $seen when given, the `updatedAt` the decision is based on
	 * @throws ConflictException when the request has moved on since
	 * @throws NotFoundException
	 */
	private function freshForTransition(int $id, array $from, ?\DateTimeInterface $seen = null): LeaveRequest {
		try {
			$request = $this->requestMapper->findForUpdate($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException($this->l->t('Request not found'));
		}
		if (!in_array($request->getStatus(), $from, true)
			|| ($seen !== null && $request->getUpdatedAt()->getTimestamp() !== $seen->getTimestamp())) {
			throw new ConflictException($this->l->t('This request was changed in the meantime. Please reload it and try again.'));
		}
		return $request;
	}

	/**
	 * The `updatedAt` a client last saw, as the API serialised it.
	 *
	 * @throws ValidationException
	 */
	private function seenUpdatedAt(?string $updatedAt): ?\DateTimeImmutable {
		if ($updatedAt === null) {
			return null;
		}
		$seen = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $updatedAt);
		if ($seen === false) {
			throw new ValidationException($this->l->t('Invalid date: %s', [$updatedAt]));
		}
		return $seen;
	}

	/**
	 * A decision is about the version of the request the decider saw (§5.2).
	 *
	 * @throws ValidationException
	 */
	private function requireSeen(?\DateTimeImmutable $seen): \DateTimeImmutable {
		if ($seen === null) {
			throw new ValidationException($this->l->t('updatedAt is missing: reload the request and decide again.'));
		}
		return $seen;
	}

	// ---------------------------------------------------------------- reads ----

	/**
	 * A request the actor may not see is refused like one that does not exist:
	 * ids are sequential, so a different answer would tell how many there are.
	 *
	 * @throws NotFoundException
	 */
	public function get(string $actorUid, int $id): LeaveRequest {
		try {
			$request = $this->requestMapper->find($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException($this->l->t('Request not found'));
		}
		if (!$this->permission->canView($actorUid, $request)) {
			throw new NotFoundException($this->l->t('Request not found'));
		}
		return $request;
	}

	/**
	 * Detailed view: request + comments + coverage (when the actor may decide).
	 *
	 * @return AbsenceRequestDetail
	 * @throws NotFoundException
	 */
	public function getDetail(string $actorUid, int $id): array {
		$request = $this->get($actorUid, $id);
		// A confidential absence (§5.7): the employee may see that it exists —
		// dates and status — but the category and every piece of content that
		// could reveal it (reason, comments, the history with its type
		// labels) belong to HR alone.
		$viewerIsHr = $this->permission->isHr($actorUid);
		$withheld = !$viewerIsHr && $this->permission->isHrOnlyRequest($request);
		$data = $this->serialize($request, $viewerIsHr, $withheld, $this->replacements->forRequest((int)$request->getId()));
		if ($withheld) {
			return [
				...$data,
				'comments' => [],
				'history' => [],
				'canDecide' => false,
				'canModify' => false,
				'attachments' => [],
				'canAttach' => false,
				'noteProvided' => null,
				'balance' => null,
				'countedDays' => null,
				'shortNotice' => null,
				'managerAway' => null,
			];
		}
		// What was written while the absence was confidential stays with HR,
		// whatever its type is now (§5.7).
		$comments = array_map(
			static fn (RequestComment $c): array => $c->jsonSerialize(),
			array_values(array_filter(
				$this->commentMapper->findForRequest($id),
				static fn (RequestComment $c): bool => $viewerIsHr || !$c->getConfidential(),
			)),
		);
		$history = array_map(
			static function (RequestEvent $e) use ($viewerIsHr): array {
				$event = $e->jsonSerialize();
				// Reasons, notes and comments in the history are for HR alone (§3.7)
				if ($viewerIsHr) {
					$event['detail'] = $e->getHrDetail() ?? $e->getDetail();
				}
				return $event;
			},
			array_values(array_filter(
				$this->eventMapper->findForRequest($id),
				// The disability flag and its changes are for HR alone (§5.8)
				static fn (RequestEvent $e): bool => $viewerIsHr
					|| ($e->getEventType() !== self::EVENT_DISABILITY && !$e->getConfidential()),
			)),
		);
		[$comments, $history] = $this->withAuthorNames($comments, $history);
		$canDecide = $this->permission->canDecide($actorUid, $request);
		$detail = [
			...$data,
			'comments' => $comments,
			'history' => $history,
			'canDecide' => $canDecide,
			'canModify' => $this->permission->canModify($actorUid, $request),
			// Attachments follow their own, narrower visibility (HR + the employee,
			// §3.8): the service returns [] for anyone else.
			'attachments' => array_map(
				static fn (Attachment $a): array => $a->jsonSerialize(),
				$this->attachments->listForRequest($actorUid, $id),
			),
			'canAttach' => $this->attachments->canAttach($actorUid, $request),
			// The manager learns whether the doctor's note was provided to HR, never the note (§5.6)
			'noteProvided' => $this->isSickLeaveRequest($request) && !$this->attachments->canSee($actorUid, $request)
				? $this->attachments->isProvided($id)
				: null,
			// What this absence leaves the person with. Without it, seeing that somebody
			// took three days says nothing about whether they have any left, and the only
			// way to find out was to abandon the view for the Balances report and come
			// back. Gated on canViewBalanceOf(), the same rule the balance endpoints use,
			// so a colleague who may read the request still cannot read the allowance.
			'balance' => $this->permission->canViewBalanceOf($actorUid, $request->getEmployeeUid())
				? $this->balanceFor($request)
				: null,
			// What the dates add up to, so whoever reviews the leave sees a hand-typed
			// count that is off. Same people as the balance: it tells the working days.
			'countedDays' => $this->permission->canViewBalanceOf($actorUid, $request->getEmployeeUid())
				? $this->countedDaysFor($request)
				: null,
			// Only for someone who may decide, like the coverage summary: it is there to
			// inform a decision, and the employee already knows how late they asked.
			'shortNotice' => $canDecide ? $this->notice->warningFor($request) : null,
			'managerAway' => $this->managerAwayFor($actorUid, $request),
		];
		if ($canDecide) {
			$detail['coverage'] = $this->coverage->getRequestCoverage($request, $actorUid);
		}
		return $detail;
	}

	/**
	 * The employee's balance for this absence's leave type, in the year it starts.
	 *
	 * That year, not the current one, because usage is attributed the same way
	 * ({@see BalanceService}) — reporting this year's allowance next to last year's
	 * leave would describe a different thing entirely.
	 *
	 * nextYear is what a leave over New Year takes from the following year,
	 * once the year it starts in is used up, and following is that year's
	 * balance, null for leave within one year.
	 *
	 * Null for a type with no ceiling to spend: unpaid and special leave count
	 * against nothing, so "how many are left" has no answer to give.
	 *
	 * @return ?AbsenceRequestBalance
	 */
	private function balanceFor(LeaveRequest $request): ?array {
		$year = (int)substr($request->getStartDate(), 0, 4);
		$row = $this->balanceRow($request, $year);
		if ($row === null) {
			return null;
		}
		$following = null;
		if ((int)substr($request->getEndDate(), 0, 4) > $year) {
			$next = $this->balanceRow($request, $year + 1);
			$following = $next === null ? null : [
				'year' => $year + 1,
				'used' => $next['used'],
				'pending' => $next['pending'],
				'available' => $next['available'],
			];
		}
		return [
			'year' => $year,
			'entitlement' => $row['entitlement'],
			'used' => $row['used'],
			'pending' => $row['pending'],
			'remaining' => $row['remaining'],
			'available' => $row['available'],
			'nextYear' => $this->balances->daysInNextYear($request),
			'following' => $following,
		];
	}

	/**
	 * The balance row of the request's type in $year, null for a type without a ceiling.
	 *
	 * @return ?array{entitlement: float, used: float, pending: float, remaining: float, available: float}
	 */
	private function balanceRow(LeaveRequest $request, int $year): ?array {
		foreach ($this->balances->getBalance($request->getEmployeeUid(), $year)['balances'] as $row) {
			// The three are null together, for a type without a ceiling
			if ($row['typeId'] === $request->getTypeId() && $row['entitlement'] !== null && $row['remaining'] !== null && $row['available'] !== null) {
				return ['entitlement' => $row['entitlement'], 'used' => $row['used'], 'pending' => $row['pending'], 'remaining' => $row['remaining'], 'available' => $row['available']];
			}
		}
		return null;
	}

	/**
	 * Serialize a list of requests, resolving display names so the client can
	 * name people instead of printing uids.
	 *
	 * @param array<string,mixed> $filters
	 * @return list<AbsenceRequestListItem>
	 */
	public function listSerialized(string $actorUid, array $filters, ?int $limit, ?int $offset): array {
		$viewerIsHr = $this->permission->isHr($actorUid);
		$hrOnlyIds = $this->leaveTypeMapper->hrOnlyTypeIds();
		$requests = $this->list($actorUid, $filters, $limit, $offset);
		$decisions = empty($filters['decision']) ? [] : $this->decisionInfo($actorUid, $requests);
		$replacements = $this->replacements->forRequests(array_map(static fn (LeaveRequest $r): int => (int)$r->getId(), $requests));
		return array_map(
			function (LeaveRequest $r) use ($viewerIsHr, $hrOnlyIds, $decisions, $replacements): array {
				$data = $this->serialize($r, $viewerIsHr, !$viewerIsHr && in_array($r->getTypeId(), $hrOnlyIds, true), $replacements[(int)$r->getId()] ?? []);
				if (isset($decisions[$r->getId()])) {
					$data['decision'] = $decisions[$r->getId()];
				}
				return $data;
			},
			$requests,
		);
	}

	/**
	 * What a decider needs to see on each row of their queue: since when the
	 * request waits, the days available once it is approved, and who else in the
	 * team is off then. Only for the requests the actor may decide and that wait
	 * for a decision. Balances and absences are read for the whole list at once.
	 *
	 * @param LeaveRequest[] $requests
	 * @return array<int,AbsenceRequestDecision> keyed by request id
	 */
	private function decisionInfo(string $actorUid, array $requests): array {
		$open = array_values(array_filter(
			$requests,
			fn (LeaveRequest $r): bool => in_array($r->getStatus(), [...LeaveRequest::PENDING_STATUSES, LeaveRequest::STATUS_WITHDRAWAL_PENDING], true)
				&& $this->permission->canDecide($actorUid, $r),
		));

		$uidsByYear = [];
		foreach ($open as $r) {
			if ($this->permission->canViewBalanceOf($actorUid, $r->getEmployeeUid())) {
				$uidsByYear[(int)substr($r->getStartDate(), 0, 4)][$r->getEmployeeUid()] = true;
			}
		}
		$balances = [];
		foreach ($uidsByYear as $year => $uids) {
			$balances[$year] = $this->balances->getBalancesForEmployees(array_map('strval', array_keys($uids)), $year);
		}

		$othersOff = $this->coverage->othersOffFor($open);
		$info = [];
		foreach ($open as $r) {
			$withdrawal = $r->getStatus() === LeaveRequest::STATUS_WITHDRAWAL_PENDING;
			$info[$r->getId()] = [
				// A withdrawal waits from when it was asked for, not from the original request
				'waitingSince' => ($withdrawal ? $r->getUpdatedAt() : $r->getCreatedAt())?->format(\DateTimeInterface::ATOM),
				'availableAfter' => $this->availableAfter($r, $balances[(int)substr($r->getStartDate(), 0, 4)][$r->getEmployeeUid()] ?? []),
				'othersOff' => $othersOff[$r->getId()] ?? [],
			];
		}
		return $info;
	}

	/**
	 * The days of the request's type left to book once it is approved. Pending
	 * days already count against `available`, so approving a request leaves it
	 * as it is, and approving a withdrawal gives the request's days back. Null
	 * for a type that counts against nothing, or a balance the actor may not read.
	 *
	 * @param list<array<string,mixed>> $rows the employee's balance rows for the year the leave starts
	 */
	private function availableAfter(LeaveRequest $request, array $rows): ?float {
		foreach ($rows as $row) {
			if ($row['typeId'] !== $request->getTypeId() || $row['entitlement'] === null) {
				continue;
			}
			$available = (float)$row['available'];
			return $request->getStatus() === LeaveRequest::STATUS_WITHDRAWAL_PENDING
				? $available + $request->getWorkingDays()
				: $available;
		}
		return null;
	}

	/**
	 * A request as served to one viewer (§5.7/§5.8), with the display names of
	 * the people on it, falling back to "Deleted account" when an account no
	 * longer exists.
	 *
	 * A withheld (confidential) request is reduced to the bare fact of the
	 * absence: dates and status stay (the calendar shows that much anyway); the
	 * category, everything written about it and who decided or recorded it go.
	 * The client renders a null type as a neutral "Absent". The disability flag
	 * exists for HR eyes only.
	 *
	 * @param bool $withheld whether the viewer may not see what the request is about
	 * @param list<Replacement> $replacements who covers for it
	 * @return AbsenceRequest
	 */
	private function serialize(LeaveRequest $request, bool $viewerIsHr, bool $withheld, array $replacements): array {
		$data = $request->jsonSerialize();
		if ($withheld) {
			$data['typeId'] = null;
			$data['reason'] = null;
			$data['decisionComment'] = null;
			$data['decidedBy'] = null;
		}
		if (!$viewerIsHr) {
			$data['disability'] = null;
		}
		// The employee's name is always attached: managers and HR spend most of
		// their time in this app looking at *other people's* leave, and a raw uid
		// is not who they are looking for.
		$data['employeeName'] = $this->displayName($request->getEmployeeUid());
		// The one covering from the first day, also on its own for the clients that
		// know a single replacement
		$data['replacementUid'] = ($replacements[0] ?? null)?->getReplacementUid();
		if ($data['replacementUid'] !== null) {
			$data['replacementName'] = $this->displayName($data['replacementUid']);
		}
		$data['replacements'] = $this->replacements->serialize($replacements);
		if ($data['decidedBy'] !== null) {
			$data['decidedByName'] = $this->displayName($data['decidedBy']);
		}
		return $data;
	}

	/**
	 * Add the display names of the comment authors and of the people in the
	 * history of a request detail. Each person is looked up once.
	 *
	 * @param list<AbsenceRequestCommentRecord> $comments
	 * @param list<AbsenceRequestEventRecord> $history
	 * @return array{list<AbsenceRequestComment>, list<AbsenceRequestEvent>}
	 */
	private function withAuthorNames(#[\SensitiveParameter] array $comments, #[\SensitiveParameter] array $history): array {
		$names = [];
		// The escalation job's actor is no account, even where an account has its uid
		$actors = array_filter(
			array_column($history, 'actorUid'),
			static fn (?string $uid): bool => $uid !== null && $uid !== RequestEvent::ACTOR_SYSTEM,
		);
		foreach ([...array_column($comments, 'authorUid'), ...$actors] as $uid) {
			$names[$uid] ??= $this->displayName($uid);
		}
		return [
			array_map(
				static fn (array $comment): array => [...$comment, 'authorName' => $names[$comment['authorUid']] ?? null],
				$comments,
			),
			array_map(
				fn (array $event): array => [...$event, 'actorName' => $this->actorName($event, $names)],
				$history,
			),
		];
	}

	/**
	 * Who made a history entry, by name. Null for the escalation job and for an
	 * import from occ: neither is an account.
	 *
	 * @param AbsenceRequestEventRecord $event
	 * @param array<string,string> $names uid => display name
	 */
	private function actorName(array $event, array $names): ?string {
		$uid = $event['actorUid'];
		if ($uid === null) {
			// Any other entry lost its actor with the account
			return $event['eventType'] === RequestEvent::TYPE_IMPORTED ? null : $this->l->t('Deleted account');
		}
		return $names[$uid] ?? null;
	}

	/**
	 * Who decides a pending request and until when they are on leave, so the
	 * employee knows why nothing happens yet. Only for the people who may see
	 * the balance, and not for leave without an end date, which goes to HR.
	 *
	 * @return ?array{name: string, until: string}
	 */
	private function managerAwayFor(string $actorUid, LeaveRequest $request): ?array {
		if ($request->getStatus() !== LeaveRequest::STATUS_PENDING
			|| !$this->permission->canViewBalanceOf($actorUid, $request->getEmployeeUid())) {
			return null;
		}
		$managerUid = $this->managerResolver->getManagerUid($request->getEmployeeUid());
		$until = $managerUid === null ? null : $this->availability->awayUntil($managerUid, $this->clock->serverToday());
		return $managerUid === null || $until === null || $until === '' ? null : ['name' => $this->displayName($managerUid), 'until' => $until];
	}

	/** A user's display name, or "Deleted account" when no account has the uid. */
	private function displayName(string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $this->l->t('Deleted account');
	}

	/**
	 * Serialize a single request for one actor, applying the same confidentiality
	 * withholding as the read paths (§5.7/§5.8): a non-HR viewer never receives the
	 * category/reason of a confidential absence, nor the disability flag of any
	 * request. The write endpoints (approve/reject/update/cancel) return their
	 * result through this so a mutation response cannot leak what a read would not.
	 *
	 * @return AbsenceRequest
	 */
	public function serializeForActor(string $actorUid, LeaveRequest $request): array {
		$viewerIsHr = $this->permission->isHr($actorUid);
		return $this->serialize($request, $viewerIsHr, !$viewerIsHr && $this->permission->isHrOnlyRequest($request), $this->replacements->forRequest((int)$request->getId()));
	}

	/**
	 * List requests scoped by role (own / reports / all for HR).
	 *
	 * @param array<string,mixed> $filters
	 * @return list<LeaveRequest>
	 */
	public function list(string $actorUid, array $filters, ?int $limit, ?int $offset): array {
		$scope = (string)($filters['scope'] ?? 'mine');
		$query = [];
		if (isset($filters['status'])) {
			$query['status'] = $this->statusFilter((string)$filters['status']);
		}
		if (isset($filters['typeId'])) {
			$query['typeId'] = (int)$filters['typeId'];
		}
		if (isset($filters['from'])) {
			$query['from'] = $this->normaliseDate((string)$filters['from']);
		}
		if (isset($filters['to'])) {
			$query['to'] = $this->normaliseDate((string)$filters['to']);
		}
		// The type filter ignores confidential types (§5.7) for anyone but HR, like
		// every other surface where they see no category.
		if (isset($query['typeId']) && $scope !== 'hr'
			&& in_array($query['typeId'], $this->leaveTypeMapper->hrOnlyTypeIds(), true)
			&& !$this->permission->isHr($actorUid)) {
			return [];
		}

		if ($scope === 'reports' || $scope === 'approvals') {
			// The people who report to the actor today, as canView() has it: the
			// manager stored on a request is the one it was made under (§2.1).
			$reports = $this->managerResolver->getDirectReports($actorUid);
			// One of them only, never somebody else's
			if (!empty($filters['employeeUid'])) {
				$reports = array_values(array_intersect($reports, [(string)$filters['employeeUid']]));
			}
			$query['employeeUids'] = $reports;
			return $this->requestMapper->findFiltered($query, $limit, $offset);
		}
		if ($scope === 'hr') {
			$this->permission->assertHr($actorUid);
			if (!empty($filters['employeeUid'])) {
				$query['employeeUid'] = (string)$filters['employeeUid'];
			}
			return $this->requestMapper->findFiltered($query, $limit, $offset);
		}
		// Default: the actor's own requests.
		$query['employeeUid'] = $actorUid;
		return $this->requestMapper->findFiltered($query, $limit, $offset);
	}

	/**
	 * The statuses a list is narrowed to: one, or several separated by commas.
	 *
	 * @return list<string>
	 * @throws ValidationException
	 */
	private function statusFilter(string $csv): array {
		$statuses = array_values(array_filter(array_map('trim', explode(',', $csv)), static fn (string $status): bool => $status !== ''));
		foreach ($statuses as $status) {
			if (!in_array($status, [...LeaveRequest::ACTIVE_STATUSES, ...LeaveRequest::TERMINAL_STATUSES], true)) {
				throw new ValidationException($this->l->t('Unknown status: %s', [$status]));
			}
		}
		return $statuses;
	}

	// -------------------------------------------------------------- create ----

	/**
	 * Apply for leave (§5.1).
	 *
	 * @param array{typeId:int,startDate:string,endDate:string,reason?:?string,employeeUid?:?string,workingDays?:?float,replacementUid?:?string,replacements?:?list<array{uid: string, firstDay?: string}>,disability?:?bool,openEnded?:?bool} $data
	 * @throws ValidationException|ConflictException|ForbiddenException
	 */
	public function create(string $actorUid, #[\SensitiveParameter] array $data): LeaveRequest {
		$type = $this->resolveType((int)($data['typeId'] ?? 0));

		// Whose leave this is: HR may record leave on behalf of another employee.
		$named = trim((string)($data['employeeUid'] ?? ''));
		$employeeUid = $named === '' ? $actorUid : $this->employees->canonicalUid($named);
		$onBehalf = $employeeUid !== $actorUid;
		$isHr = $this->permission->isHr($actorUid);
		// A line manager records the sick leave of their own reports (§5.6)
		$managerRecordsSick = $onBehalf && !$isHr && $employeeUid !== null
			&& $this->isSelfReportableSick($type)
			&& $this->managerResolver->getManagerUid($employeeUid) === $actorUid;
		if ($onBehalf && !$isHr && !$managerRecordsSick) {
			throw new ForbiddenException($this->l->t('Only HR can record leave for another employee.'));
		}
		// Guests are external accounts, not staff: they have no entitlement and take
		// no leave, so no record may be created for one — including by HR (§2.2).
		// Nor for a disabled account: they left.
		if ($employeeUid === null || !$this->employees->isActive($employeeUid)) {
			throw new ValidationException($this->l->t('Leave can only be recorded for an employee.'));
		}
		// Some types (e.g. sick leave) are recorded by HR, not self-requested (§5.6),
		// unless employees may report their own sick leave.
		// HR reporting their own is a report too: their manager and colleagues in HR hear of it
		$selfReportedSick = !$onBehalf && $this->isSelfReportableSick($type);
		if (!$type->getEmployeeRequestable() && !$isHr && !$selfReportedSick && !$managerRecordsSick) {
			throw new ForbiddenException($this->l->t('This leave type is recorded by HR, not self-requested.'));
		}

		$start = $this->normaliseDate((string)($data['startDate'] ?? ''));
		$end = $this->normaliseDate((string)($data['endDate'] ?? ''));
		$this->validateRange($actorUid, $start, $end, $type, (string)($data['reason'] ?? ''), byManager: $managerRecordsSick);
		// HR adding leave that is already over corrects the record (§5.6): only HR
		// may enter it at all (validateRange()), it is booked straight through, and
		// nobody is asked or pinged about days that are gone, HR's own included.
		$correction = $isHr && $end < $this->clock->userToday();
		// Not demanded when HR is recording for somebody else, nor for a correction —
		// see ReplacementService::plan().
		$replacements = $this->replacements->plan($employeeUid, $type, $start, $end, $this->replacements->wanted([], $data), required: !$onBehalf && !$correction);

		// The employee enters the number of working days; the manager verifies it (§7).
		// Sick leave can leave the count to the server: a manager recording it does not know their report's week
		$workingDays = ($data['workingDays'] ?? null) === null && self::isSickLeave($type)
			? (float)max(1, $this->workingDayCounter->count($employeeUid, $start, $end))
			: $this->normaliseWorkingDays($data['workingDays'] ?? null);
		$this->assertWorkingDaysFitRange($workingDays, $start, $end);

		// Sick leave with no known end (§5.6): it ends today for now, and moves on
		// each day until somebody says the person is back
		$openEnded = !empty($data['openEnded']) && self::isSickLeave($type);
		if ($openEnded && $end < $this->clock->userToday()) {
			throw new ValidationException($this->l->t('Sick leave that is over has an end date.'));
		}

		$managerUid = $this->managerResolver->getManagerUid($employeeUid);
		// HR-only flag (§5.8): silently ignored from anyone else, so a crafted
		// self-service payload cannot set it and does not fail the request either.
		$disability = $isHr && !empty($data['disability']);
		$now = $this->clock->now();

		// The overlap check only means anything if nothing else can insert for this
		// employee between it and the insert below.
		$request = $this->withEmployeeLock($employeeUid, fn (): LeaveRequest => $this->atomic(function () use (
			$actorUid, $employeeUid, $onBehalf, $correction, $type, $start, $end, $workingDays, $replacements, $managerUid, $now, $data, $disability, $openEnded,
		): LeaveRequest {
			// Falling sick on vacation gives the vacation days back (§5.6)
			$taken = self::isSickLeave($type) ? $this->makeRoomForSickLeave($actorUid, $employeeUid, $start, $end) : [];
			$this->assertNoOverlap($employeeUid, $start, $end);

			$request = new LeaveRequest();
			$request->setEmployeeUid($employeeUid);
			$request->setManagerUid($managerUid);
			$request->setTypeId($type->getId());
			$request->setStartDate($start);
			$request->setEndDate($end);
			$request->setWorkingDays($workingDays);
			$request->setReason($data['reason'] ?? null);
			$request->setDisability($disability);
			$request->setCreatedAt($now);
			$request->setUpdatedAt($now);
			$request->setOpenEnded($openEnded);
			$request->setConfirmedAt($openEnded ? $now : null);

			// Non-requestable types, auto-approve types, any HR-recorded leave and HR's
			// corrections of the past are booked straight to APPROVED with no approval
			// workflow (§4.1, §5.6).
			$recordedDirectly = !$type->getEmployeeRequestable() || !$type->getRequiresApproval() || $onBehalf || $correction;
			if ($recordedDirectly) {
				$request->setStatus(LeaveRequest::STATUS_APPROVED);
				$request->setDecidedBy($actorUid);
				$request->setDecidedAt($now);
				$request->setEscalated(false);
			} elseif ($this->availability->needsHrNow($managerUid, $request, $this->clock->serverToday())) {
				// Nobody to decide, or the decider is on leave and not back in time
				// to decide before it starts (§5.4a). Leave starting later waits for them.
				$request->setStatus(LeaveRequest::STATUS_ESCALATED);
				$request->setEscalated(true);
			} else {
				$request->setStatus(LeaveRequest::STATUS_PENDING);
				$request->setEscalated(false);
			}

			$request = $this->requestMapper->insert($request);
			foreach ($taken as $days) {
				$days->setTakenById((int)$request->getId());
				$this->requestMapper->update($days);
			}
			$this->replacements->save((int)$request->getId(), $replacements);
			return $request;
		}, $this->db));

		// Side effects by resulting status. After the commit — see the class docblock.
		if ($request->getStatus() === LeaveRequest::STATUS_APPROVED) {
			// A correction of the past pings nobody: there is no replacement to brief
			// and no manager who could still act on it
			if (!$correction) {
				$this->notifications->notifyReplacementAssigned($request, $replacements);
			}
			// HR recorded it for somebody else (§5.6): their line manager was never
			// asked, so tell them. Not when the manager is the one who recorded it.
			if ($onBehalf && !$correction && $managerUid !== null && $managerUid !== $actorUid) {
				$this->notifications->notifyAbsenceRecorded($request, $managerUid);
			}
			$audience = [$actorUid];
			// Nobody approves sick leave, so the report is the news (§5.6): the
			// manager and HR hear of it at once, HR in the manager's place when
			// there is none. What a manager records, HR hears of.
			if ($selfReportedSick || $managerRecordsSick) {
				$told = array_values(array_unique(array_filter(
					[$selfReportedSick ? $managerUid : null, ...$this->permission->getHrUids()],
					static fn (?string $uid): bool => $uid !== null && $uid !== $employeeUid && $uid !== $actorUid,
				)));
				$this->notifications->notifySickReported($request, $told);
				$audience = [$actorUid, ...$told];
			}
			// One notification that waits for their return, with "I'm back"
			if ($openEnded) {
				$this->notifications->notifySickLeaveOpen($request);
			}
		} elseif ($request->getStatus() === LeaveRequest::STATUS_ESCALATED) {
			$audience = $this->permission->getHrUids();
			$this->notifications->notifyEscalation($request, $audience);
		} else {
			$this->notifications->notifyNewRequest($request, (string)$managerUid);
			$audience = [(string)$managerUid];
		}
		$this->activity->publish(ActivityPublisher::SUBJECT_CREATED, $this->activityParams($request), [$employeeUid, ...$audience], $request);
		$this->audit('request_created', $request, [
			'actor' => $actorUid,
			'detail' => $this->createdDetail($request, $type, $onBehalf, false, $selfReportedSick, $managerRecordsSick),
			'hrDetail' => $this->createdDetail($request, $type, $onBehalf, true, $selfReportedSick, $managerRecordsSick),
		]);
		if ($request->getDisability()) {
			$this->recordDisability($request, $actorUid);
		}
		return $request;
	}

	/**
	 * @param bool $withReason whether to quote the reason, which only HR is shown (§3.7)
	 */
	private function createdDetail(LeaveRequest $request, LeaveType $type, bool $onBehalf, bool $withReason, bool $selfReported = false, bool $byManager = false): ?string {
		// Lead with what was actually asked for. The history is the one place the
		// original ask survives: the request itself only ever shows its *current*
		// state, so once HR corrects the dates or the reason, nothing else can say
		// what the leave was booked for in the first place.
		$parts = [$this->historyLabel($type) . ', ' . $this->describeRange($request) . ' (' . $this->days($request->getWorkingDays()) . ')'];
		$reason = trim((string)$request->getReason());
		if ($withReason && $reason !== '') {
			$parts[] = 'Reason: ' . $this->quote($reason);
		}
		$how = match (true) {
			$selfReported => 'Reported by the employee',
			$byManager => 'Recorded by their manager',
			!$type->getEmployeeRequestable() => 'Recorded by HR',
			$onBehalf => 'Recorded by HR on behalf',
			$request->getStatus() === LeaveRequest::STATUS_APPROVED => 'Automatically approved',
			$request->getStatus() === LeaveRequest::STATUS_ESCALATED => $request->getManagerUid() === null
				? 'No line manager, routed to HR'
				: 'Manager is away, routed to HR',
			default => null,
		};
		if ($how !== null) {
			$parts[] = $how;
		}
		return implode(' · ', $parts);
	}

	/**
	 * The fields an edit may change, captured before it does.
	 *
	 * @return array<string,mixed>
	 */
	private function snapshot(LeaveRequest $request): array {
		return [
			'typeId' => $request->getTypeId(),
			'startDate' => $request->getStartDate(),
			'endDate' => $request->getEndDate(),
			'workingDays' => $request->getWorkingDays(),
			'reason' => (string)$request->getReason(),
			'replacements' => $this->replacementSummary($this->replacements->forRequest((int)$request->getId())),
		];
	}

	/**
	 * Who covers, for the history: "Kim", or "Kim from 2027-03-01, then Lou from 2027-03-04"
	 *
	 * @param list<Replacement> $replacements
	 */
	private function replacementSummary(array $replacements): string {
		if (count($replacements) < 2) {
			return $replacements === [] ? '' : $this->displayName($replacements[0]->getReplacementUid());
		}
		return implode(', then ', array_map(
			fn (Replacement $replacement): string => $this->displayName($replacement->getReplacementUid()) . ' from ' . $replacement->getFirstDay(),
			$replacements,
		));
	}

	/**
	 * The part of a {@see snapshot()} that the employee and the manager are shown:
	 * no type and no reason while the request is confidential (§5.7).
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	private function shownToEmployee(array $snapshot): array {
		if (in_array($snapshot['typeId'], $this->leaveTypeMapper->hrOnlyTypeIds(), true)) {
			$snapshot['typeId'] = null;
			$snapshot['reason'] = null;
		}
		return $snapshot;
	}

	/**
	 * What actually changed, field by field, as a sentence for the history timeline.
	 *
	 * Recording the resulting state instead — "adjusted to 2 – 6 March (5 days)" —
	 * is what the timeline used to do, and it cannot answer the question anybody
	 * opens the history to ask: not what the request says now (the request itself
	 * says that), but what somebody changed and by how much. A day count especially
	 * means nothing without the number it replaced.
	 *
	 * @param array<string,mixed> $before from {@see snapshot()}
	 * @param bool $withReason whether to quote the old and new reason, which only HR is shown (§3.7)
	 * @return ?string null when nothing observable changed
	 */
	private function describeChanges(#[\SensitiveParameter] array $before, LeaveRequest $after, bool $withReason): ?string {
		$parts = [];
		if ($before['typeId'] !== $after->getTypeId()) {
			$parts[] = 'Type ' . $this->typeLabel((int)$before['typeId']) . ' → ' . $this->typeLabel($after->getTypeId());
		}
		if ($before['startDate'] !== $after->getStartDate() || $before['endDate'] !== $after->getEndDate()) {
			$parts[] = 'Dates ' . $this->range((string)$before['startDate'], (string)$before['endDate'])
				. ' → ' . $this->describeRange($after);
		}
		$wasDays = (float)$before['workingDays'];
		$nowDays = $after->getWorkingDays();
		if (abs($wasDays - $nowDays) > 0.001) {
			$delta = $nowDays - $wasDays;
			$parts[] = 'Working days ' . $this->days($wasDays) . ' → ' . $this->days($nowDays)
				. ' (' . ($delta > 0 ? '+' : '−') . $this->days(abs($delta)) . ')';
		}
		$wasReason = trim((string)$before['reason']);
		$nowReason = trim((string)$after->getReason());
		if ($wasReason !== $nowReason) {
			$parts[] = match (true) {
				$nowReason === '' => 'Reason cleared',
				!$withReason => $wasReason === '' ? 'Reason added' : 'Reason changed',
				$wasReason === '' => 'Reason: ' . $this->quote($nowReason),
				default => 'Reason ' . $this->quote($wasReason) . ' → ' . $this->quote($nowReason),
			};
		}
		$wasRep = (string)$before['replacements'];
		$nowRep = $this->replacementSummary($this->replacements->forRequest((int)$after->getId()));
		if ($wasRep !== $nowRep) {
			$parts[] = $nowRep === ''
				? 'Replacement removed (' . $wasRep . ')'
				: ($wasRep === '' ? 'Replacement: ' . $nowRep
					: 'Replacement ' . $wasRep . ' → ' . $nowRep);
		}
		return $parts === [] ? null : implode('; ', $parts);
	}

	private function describeRange(LeaveRequest $request): string {
		return $this->range($request->getStartDate(), $request->getEndDate());
	}

	private function range(string $start, string $end): string {
		return $start === $end ? $start : $start . ' – ' . $end;
	}

	/** A day count without a trailing `.0`, so "5 days" rather than "5.0 days". */
	private function days(float $value): string {
		$formatted = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
		return $formatted . ($formatted === '1' ? ' day' : ' days');
	}

	private function quote(#[\SensitiveParameter] string $text): string {
		return '“' . $text . '”';
	}

	private function typeLabel(int $typeId): string {
		try {
			return $this->historyLabel($this->leaveTypeMapper->find($typeId));
		} catch (DoesNotExistException) {
			return 'type #' . $typeId;
		}
	}

	/**
	 * The name of a type as the history records it. The text stays as written
	 * whatever happens to the type or the request later, so a confidential
	 * type (§5.7) is recorded under the neutral wording.
	 */
	private function historyLabel(LeaveType $type): string {
		return $type->getHrOnly() ? 'Absent' : $type->getLabel();
	}

	// ---------------------------------------------------------------- edit ----

	/**
	 * Edit a request (§5.3). Behaviour depends on the current status and actor role.
	 *
	 * @param array<string,mixed> $data
	 */
	public function update(string $actorUid, int $id, #[\SensitiveParameter] array $data): LeaveRequest {
		$request = $this->get($actorUid, $id);
		if (!$this->permission->canModify($actorUid, $request)) {
			throw new ForbiddenException($this->l->t('Not allowed to edit this request'));
		}
		$isHr = $this->permission->isHr($actorUid);

		// HR override: edit in place on any open status. This is
		// also the only edit path for HR-recorded leave (e.g. sick), even the HR
		// member's own record — the employee path below would reject it (§5.6).
		if ($isHr && ($actorUid !== $request->getEmployeeUid() || $this->isHrRecordedType($request))) {
			$this->assertNotOwnRequestedType($actorUid, $request, $data);
			return $this->hrEdit($actorUid, $request, $data);
		}

		$status = $request->getStatus();
		if (in_array($status, LeaveRequest::PENDING_STATUSES, true)) {
			return $this->editInPlace($actorUid, $request, $data);
		}
		if ($status === LeaveRequest::STATUS_APPROVED) {
			if ($this->changesOnlyReplacements($request, $data)) {
				return $this->changeReplacements($actorUid, $request, $data);
			}
			return $this->createSuperseding($actorUid, $request, $data);
		}
		throw new ConflictException($this->l->t('This request can no longer be edited.'));
	}

	private function editInPlace(string $actorUid, LeaveRequest $request, #[\SensitiveParameter] array $data): LeaveRequest {
		$type = $this->editedType($request, $data);
		$this->assertSelfRequestable($type);
		$start = $this->normaliseDate((string)($data['startDate'] ?? $request->getStartDate()));
		$end = $this->normaliseDate((string)($data['endDate'] ?? $request->getEndDate()));
		$this->validateRange($actorUid, $start, $end, $type, (string)($data['reason'] ?? $request->getReason() ?? ''));

		$replacements = $this->replacements->plan($request->getEmployeeUid(), $type, $start, $end, $this->replacements->wanted($this->replacements->forRequest((int)$request->getId()), $data));
		$workingDays = $this->normaliseWorkingDays($data['workingDays'] ?? $request->getWorkingDays(), $request->getWorkingDays());
		$this->assertWorkingDaysFitRange($workingDays, $start, $end);

		// Captured before the entity is mutated below — afterwards the old values are gone.
		$before = $this->snapshot($request);

		$request = $this->withEmployeeLock($request->getEmployeeUid(), fn (): LeaveRequest => $this->atomic(function () use (
			$request, $type, $start, $end, $replacements, $workingDays, $data,
		): LeaveRequest {
			// The values validated above default to the ones loaded, so those have to be current too.
			$request = $this->freshForTransition((int)$request->getId(), LeaveRequest::PENDING_STATUSES, $request->getUpdatedAt());
			$this->assertNoOverlap($request->getEmployeeUid(), $start, $end, $this->chainExcludeIds($request));

			$request->setTypeId($type->getId());
			$request->setStartDate($start);
			$request->setEndDate($end);
			$request->setWorkingDays($workingDays);
			if (array_key_exists('reason', $data)) {
				$request->setReason($data['reason']);
			}
			$request->setUpdatedAt($this->clock->now());
			$this->replacements->save((int)$request->getId(), $replacements);
			return $this->requestMapper->update($request);
		}, $this->db));

		// Re-notify the decider that the request changed. The earlier notification
		// goes first: its Approve button answers the request as it was.
		$this->notifications->dismiss($request);
		if ($request->getStatus() === LeaveRequest::STATUS_ESCALATED) {
			$hrUids = $this->permission->getHrUids();
			$this->notifications->notifyEscalation($request, $hrUids);
			$affected = [$request->getEmployeeUid(), ...$hrUids];
		} elseif (($managerUid = $this->managerResolver->getManagerUid($request->getEmployeeUid())) !== null) {
			$this->notifications->notifyNewRequest($request, $managerUid);
			$affected = [$request->getEmployeeUid(), $managerUid];
		} else {
			$affected = [$request->getEmployeeUid()];
		}
		$this->activity->publish(ActivityPublisher::SUBJECT_UPDATED, $this->activityParams($request), $affected, $request);
		$this->audit('request_updated', $request, ['actor' => $actorUid, 'detail' => $this->describeChanges($before, $request, false), 'hrDetail' => $this->describeChanges($before, $request, true)], $before);
		return $request;
	}

	/**
	 * Whether an edit of approved leave only changes who covers it: the type,
	 * the dates, the working days and the reason are what was approved (§5.3).
	 *
	 * @param array<string,mixed> $data
	 */
	private function changesOnlyReplacements(LeaveRequest $request, #[\SensitiveParameter] array $data): bool {
		if (!array_key_exists('replacements', $data) && !array_key_exists('replacementUid', $data)) {
			return false;
		}
		if (isset($data['typeId']) && (int)$data['typeId'] !== $request->getTypeId()) {
			return false;
		}
		foreach (['startDate' => $request->getStartDate(), 'endDate' => $request->getEndDate()] as $key => $value) {
			if (isset($data[$key]) && $this->normaliseDate((string)$data[$key]) !== $value) {
				return false;
			}
		}
		if (isset($data['workingDays']) && abs((float)$data['workingDays'] - $request->getWorkingDays()) > 0.001) {
			return false;
		}
		return !array_key_exists('reason', $data) || trim((string)$data['reason']) === trim((string)$request->getReason());
	}

	/**
	 * Changes who covers approved leave, in place: nothing the manager decided
	 * changes, so it needs no new decision (§5.3). Whoever stops covering and
	 * whoever starts are told.
	 *
	 * @param array<string,mixed> $data
	 */
	private function changeReplacements(string $actorUid, LeaveRequest $request, #[\SensitiveParameter] array $data): LeaveRequest {
		// Same rule as any other edit: an edit in flight would bring its own replacements
		$this->assertNoPendingEdit($request);
		$was = $this->replacements->forRequest((int)$request->getId());
		$replacements = $this->replacements->plan($request->getEmployeeUid(), $this->editedType($request, $data), $request->getStartDate(), $request->getEndDate(), $this->replacements->wanted($was, $data));
		$before = $this->snapshot($request);

		$request = $this->withEmployeeLock($request->getEmployeeUid(), fn (): LeaveRequest => $this->atomic(function () use ($request, $replacements): LeaveRequest {
			$request = $this->freshForTransition((int)$request->getId(), [LeaveRequest::STATUS_APPROVED], $request->getUpdatedAt());
			$this->assertNoPendingEdit($request);
			$request->setUpdatedAt($this->clock->now());
			$this->replacements->save((int)$request->getId(), $replacements);
			return $this->requestMapper->update($request);
		}, $this->db));

		$now = $replacements;
		$uids = static fn (array $list): array => array_map(static fn (Replacement $r): string => $r->getReplacementUid(), $list);
		$released = array_values(array_filter($was, static fn (Replacement $r): bool => !in_array($r->getReplacementUid(), $uids($now), true)));
		$assigned = array_values(array_filter($now, static fn (Replacement $r): bool => !in_array($r->getReplacementUid(), $uids($was), true)));
		if ($released !== []) {
			$this->notifications->notifyReplacementCancelled($request, $released);
		}
		$this->notifications->notifyReplacementAssigned($request, $assigned);
		$this->audit('request_updated', $request, ['actor' => $actorUid, 'detail' => $this->describeChanges($before, $request, false), 'hrDetail' => $this->describeChanges($before, $request, true)], $before);
		return $request;
	}

	private function createSuperseding(string $actorUid, LeaveRequest $original, #[\SensitiveParameter] array $data): LeaveRequest {
		// Cheap up-front check so the caller gets the useful "there is already a
		// pending edit" message rather than a complaint about whatever they changed.
		// Authoritative re-check happens under the lock below.
		$this->assertNoPendingEdit($original);

		$type = $this->editedType($original, $data);
		$this->assertSelfRequestable($type);
		$start = $this->normaliseDate((string)($data['startDate'] ?? $original->getStartDate()));
		$end = $this->normaliseDate((string)($data['endDate'] ?? $original->getEndDate()));
		// Like an edit in place, what the caller did not send stays as it was.
		$reason = array_key_exists('reason', $data) ? $data['reason'] : $original->getReason();
		$this->validateRange($actorUid, $start, $end, $type, (string)$reason);
		$replacements = $this->replacements->plan($actorUid, $type, $start, $end, $this->replacements->wanted($this->replacements->forRequest((int)$original->getId()), $data));
		$workingDays = $this->normaliseWorkingDays($data['workingDays'] ?? $original->getWorkingDays(), $original->getWorkingDays());
		$this->assertWorkingDaysFitRange($workingDays, $start, $end);

		$now = $this->clock->now();
		$managerUid = $this->managerResolver->getManagerUid($actorUid);

		$new = $this->withEmployeeLock($actorUid, fn (): LeaveRequest => $this->atomic(function () use (
			$actorUid, $original, $type, $start, $end, $replacements, $workingDays, $managerUid, $now, $reason,
		): LeaveRequest {
			$original = $this->freshForTransition((int)$original->getId(), [LeaveRequest::STATUS_APPROVED], $original->getUpdatedAt());
			// Re-checked under the lock: two concurrent edits would otherwise both
			// find no sibling in the fast check above and both insert.
			$this->assertNoPendingEdit($original);
			// The original still occupies its dates; exclude it and its chain from the check.
			$this->assertNoOverlap($actorUid, $start, $end, $this->chainExcludeIds($original));

			$new = new LeaveRequest();
			$new->setEmployeeUid($actorUid);
			$new->setManagerUid($managerUid);
			$new->setTypeId($type->getId());
			$new->setStartDate($start);
			$new->setEndDate($end);
			$new->setWorkingDays($workingDays);
			$new->setReason($reason);
			$new->setSupersedesId($original->getId());
			// Routed like a new request (§5.4a): to HR only when the manager on
			// leave is not back in time to decide it
			$escalated = $this->availability->needsHrNow($managerUid, $new, $this->clock->serverToday());
			$new->setStatus($escalated ? LeaveRequest::STATUS_ESCALATED : LeaveRequest::STATUS_PENDING);
			$new->setEscalated($escalated);
			$new->setCreatedAt($now);
			$new->setUpdatedAt($now);
			$new = $this->requestMapper->insert($new);
			$this->replacements->save((int)$new->getId(), $replacements);
			return $new;
		}, $this->db));

		$detail = 'Edit of approved leave, pending re-approval';
		if ($new->getStatus() === LeaveRequest::STATUS_ESCALATED) {
			$audience = $this->permission->getHrUids();
			$this->notifications->notifyEscalation($new, $audience);
			$detail .= $managerUid === null ? ' · No line manager, routed to HR' : ' · Manager is away, routed to HR';
		} else {
			$this->notifications->notifyNewRequest($new, (string)$managerUid);
			$audience = [(string)$managerUid];
		}
		$this->activity->publish(ActivityPublisher::SUBJECT_CREATED, $this->activityParams($new), [$actorUid, ...$audience], $new);
		$this->audit('request_edited_superseding', $new, ['actor' => $actorUid, 'supersedes' => $original->getId(), 'detail' => $detail]);
		return $new;
	}

	/**
	 * Leave that ended before today: changing it corrects the record, which
	 * tells nobody, like entering past leave does. The manager could no longer
	 * act on it.
	 */
	private function endedBeforeToday(string $endDate): bool {
		return $endDate < $this->clock->userToday();
	}

	/**
	 * Put the fields of an HR edit (§5.5) on the request and validate the result.
	 *
	 * @param array<string,mixed> $data
	 * @throws ValidationException
	 */
	private function applyHrChanges(LeaveRequest $request, #[\SensitiveParameter] array $data): void {
		if (isset($data['typeId'])) {
			$request->setTypeId($this->resolveType((int)$data['typeId'])->getId());
		}
		if (isset($data['startDate'])) {
			$request->setStartDate($this->normaliseDate((string)$data['startDate']));
		}
		if (isset($data['endDate'])) {
			$request->setEndDate($this->normaliseDate((string)$data['endDate']));
		}
		if (array_key_exists('reason', $data)) {
			if ($data['reason'] !== null && mb_strlen((string)$data['reason']) > self::MAX_REASON_LENGTH) {
				throw new ValidationException($this->l->t('The reason is too long.'));
			}
			$request->setReason($data['reason']);
		}
		// Not resolveType(): that also rejects a disabled type, and HR must stay able
		// to correct a historical request whose type has since been retired. Only the
		// type's note and replacement rules are wanted here.
		try {
			$type = $this->leaveTypeMapper->find($request->getTypeId());
		} catch (DoesNotExistException) {
			throw new ValidationException($this->l->t('This request refers to a leave type that no longer exists.'));
		}
		if ($type->getRequiresNote() && trim((string)$request->getReason()) === '') {
			throw new ValidationException($this->l->t('This leave type requires a note.'));
		}
		// Who covers follows the dates, also when only they changed
		if (ReplacementService::inEdit($data) || isset($data['startDate']) || isset($data['endDate'])) {
			$this->replacements->save((int)$request->getId(), $this->replacements->plan(
				$request->getEmployeeUid(), $type, $request->getStartDate(), $request->getEndDate(),
				$this->replacements->wanted($this->replacements->forRequest((int)$request->getId()), $data), required: false,
			));
		}
		// HR may correct the working-day count (§5.5); otherwise it is kept as entered.
		if (array_key_exists('workingDays', $data) && $data['workingDays'] !== null) {
			$request->setWorkingDays($this->normaliseWorkingDays($data['workingDays'], $request->getWorkingDays()));
		}
		// HR-only flag (§5.8). Not part of describeChanges(): the history timeline
		// is visible to the employee and manager, and the flag is not.
		if (array_key_exists('disability', $data) && $data['disability'] !== null) {
			$request->setDisability((bool)$data['disability']);
		}
		$this->assertValidRange($request->getStartDate(), $request->getEndDate(), self::MAX_HR_SPAN_DAYS);
		$this->assertWorkingDaysFitRange($request->getWorkingDays(), $request->getStartDate(), $request->getEndDate());
	}

	private function hrEdit(string $actorUid, LeaveRequest $request, #[\SensitiveParameter] array $data): LeaveRequest {
		if (in_array($request->getStatus(), LeaveRequest::TERMINAL_STATUSES, true)) {
			throw new ConflictException($this->l->t('This request can no longer be edited.'));
		}
		[$request, $before, $hadDisability] = $this->withEmployeeLock($request->getEmployeeUid(), fn (): array => $this->atomic(function () use ($request, $data): array {
			// The changes go on the row as it is now, and only while it is still open.
			$request = $this->freshForTransition((int)$request->getId(), LeaveRequest::ACTIVE_STATUSES, $request->getUpdatedAt());
			// Before the setters overwrite them; the history reports the difference.
			$before = $this->snapshot($request);
			$hadDisability = $request->getDisability();
			$this->applyHrChanges($request, $data);
			$this->assertNoOverlap($request->getEmployeeUid(), $request->getStartDate(), $request->getEndDate(), $this->chainExcludeIds($request));
			$request->setUpdatedAt($this->clock->now());
			return [$this->requestMapper->update($request), $before, $hadDisability];
		}, $this->db));

		// The disability flag alone, or what a confidential request (§5.7) withholds,
		// leaves no trace the employee or the manager could read.
		if ($this->shownToEmployee($before) !== $this->shownToEmployee($this->snapshot($request))) {
			$this->activity->publish(ActivityPublisher::SUBJECT_UPDATED, $this->activityParams($request), [$request->getEmployeeUid()], $request);
		}
		$detail = $this->describeChanges($before, $request, false);
		$this->audit('request_hr_edited', $request, ['actor' => $actorUid, 'detail' => $detail, 'hrDetail' => $this->describeChanges($before, $request, true), 'disability' => $request->getDisability()], $before, history: $detail !== null);
		if ($request->getDisability() !== $hadDisability) {
			$this->recordDisability($request, $actorUid);
		}
		$after = $this->snapshot($request);
		if ($this->isSickLeaveRequest($request)
			&& [$before['typeId'], $before['startDate'], $before['endDate']] !== [$after['typeId'], $after['startDate'], $after['endDate']]
			&& !($this->endedBeforeToday($before['endDate']) && $this->endedBeforeToday($after['endDate']))) {
			$this->notifications->notifySickChanged($request, NotificationService::SUBJECT_SICK_DATES_CHANGED, $this->permission->sickLeaveWatchers($request, $actorUid));
		}
		return $request;
	}

	// -------------------------------------------------------------- cancel ----

	/**
	 * Cancel a pending request outright, or request withdrawal of an approved one
	 * (§5.3). HR can force-cancel anything (§5.5).
	 */
	public function cancel(string $actorUid, int $id): LeaveRequest {
		$request = $this->get($actorUid, $id);
		if (!$this->permission->canModify($actorUid, $request)) {
			throw new ForbiddenException($this->l->t('Not allowed to cancel this request'));
		}
		$status = $request->getStatus();
		// HR cancels directly (no withdrawal step) for others' requests and for
		// HR-recorded leave — including their own, which has no approval workflow (§5.6).
		$isHrOverride = $this->permission->isHr($actorUid)
			&& ($actorUid !== $request->getEmployeeUid() || $this->isHrRecordedType($request));

		if (in_array($status, LeaveRequest::TERMINAL_STATUSES, true)) {
			throw new ConflictException($this->l->t('This request is already closed.'));
		}
		// What a direct cancellation may start from: anything still open for HR,
		// only an undecided request for the employee.
		$cancellable = $isHrOverride ? LeaveRequest::ACTIVE_STATUSES : LeaveRequest::PENDING_STATUSES;

		if (in_array($status, LeaveRequest::PENDING_STATUSES, true)) {
			return $this->transitionToCancelled($actorUid, $request, $cancellable);
		}

		if ($status === LeaveRequest::STATUS_APPROVED) {
			if ($isHrOverride) {
				return $this->transitionToCancelled($actorUid, $request, $cancellable);
			}
			// Not while an edit of this leave is awaiting a decision (§5.3). The edit
			// excludes the original from its overlap check as part of the supersedes
			// chain, and retireSuperseded() only retires an original that is still
			// APPROVED — so moving this one to WITHDRAWAL_PENDING first and then
			// approving the edit would leave both in force, the same leave counted
			// twice, and a declined withdrawal would put two overlapping approved
			// requests on the same dates. Cancel the edit first, then withdraw.
			// Employee: approved leave requires a withdrawal approval step.
			$request = $this->withEmployeeLock($request->getEmployeeUid(), fn (): LeaveRequest => $this->atomic(function () use ($id): LeaveRequest {
				$request = $this->freshForTransition($id, [LeaveRequest::STATUS_APPROVED]);
				$this->assertNoPendingEdit($request);
				$request->setStatus(LeaveRequest::STATUS_WITHDRAWAL_PENDING);
				$request->setUpdatedAt($this->clock->now());
				return $this->requestMapper->update($request);
			}, $this->db));
			$recipients = $this->withdrawalDeciders($request);
			$this->notifications->notifyWithdrawal($request, $recipients);
			$this->activity->publish(ActivityPublisher::SUBJECT_WITHDRAWAL, $this->activityParams($request), [$request->getEmployeeUid(), ...$recipients], $request);
			$this->audit('withdrawal_requested', $request, ['actor' => $actorUid]);
			return $request;
		}

		if ($status === LeaveRequest::STATUS_WITHDRAWAL_PENDING && $isHrOverride) {
			return $this->transitionToCancelled($actorUid, $request, $cancellable);
		}
		throw new ConflictException($this->l->t('This request cannot be cancelled in its current state.'));
	}

	/**
	 * @param string[] $from statuses the cancellation may start from
	 * @param ?\DateTimeInterface $seen see {@see freshForTransition()}
	 */
	private function transitionToCancelled(string $actorUid, LeaveRequest $request, array $from, string $action = 'request_cancelled', ?\DateTimeInterface $seen = null): LeaveRequest {
		[$request, $wasApproved, $edits, $restored] = $this->withEmployeeLock($request->getEmployeeUid(), fn (): array => $this->atomic(function () use ($actorUid, $request, $from, $seen): array {
			$request = $this->freshForTransition((int)$request->getId(), $from, $seen);
			// If an already-approved leave is being cancelled, the replacement no longer
			// covers. WITHDRAWAL_PENDING counts too: it is approved leave awaiting a
			// withdrawal decision, so the replacement was told they cover (§5.1).
			$wasApproved = in_array($request->getStatus(), LeaveRequest::USED_STATUSES, true);
			$request = $this->decided($request, LeaveRequest::STATUS_CANCELLED, $actorUid);
			// An edit still waiting for a decision would bring the leave back once
			// approved, so it goes with it (§5.3)
			$edits = [];
			if ($wasApproved) {
				foreach ($this->requestMapper->findBySupersedesId((int)$request->getId()) as $edit) {
					if (in_array($edit->getStatus(), LeaveRequest::PENDING_STATUSES, true)) {
						$edits[] = $this->decided($edit, LeaveRequest::STATUS_CANCELLED, $actorUid);
					}
				}
			}
			return [$request, $wasApproved, $edits, $this->giveBackTakenDays($actorUid, $request)];
		}, $this->db));
		// Vacation days given back undecided wait for a decision again, like a new request
		foreach ($restored as $days) {
			if ($days->getStatus() === LeaveRequest::STATUS_ESCALATED) {
				$this->notifications->notifyEscalation($days, $this->permission->getHrUids());
			} elseif ($days->getStatus() === LeaveRequest::STATUS_PENDING) {
				$this->notifications->notifyNewRequest($days, (string)$days->getManagerUid());
			}
		}
		$this->notifications->dismiss($request);
		if ($wasApproved) {
			$this->notifications->notifyReplacementCancelled($request, $this->replacements->forRequest((int)$request->getId()));
		}
		// The current line manager: manager_uid keeps who was asked at the time
		$this->activity->publish(ActivityPublisher::SUBJECT_CANCELLED, $this->activityParams($request), [$request->getEmployeeUid(), (string)$this->managerResolver->getManagerUid($request->getEmployeeUid())], $request);
		$this->audit($action, $request, ['actor' => $actorUid]);
		foreach ($edits as $edit) {
			$this->notifications->dismiss($edit);
			$this->audit('request_cancelled', $edit, ['actor' => $actorUid, 'detail' => 'Cancelled along with the leave it changes']);
		}
		if ($this->isSickLeaveRequest($request) && !$this->endedBeforeToday($request->getEndDate())) {
			$this->notifications->notifySickChanged($request, NotificationService::SUBJECT_SICK_CANCELLED, $this->permission->sickLeaveWatchers($request, $actorUid));
		}
		return $request;
	}

	// ------------------------------------------------------------- decisions ----

	/**
	 * The request a decision is about, and the version the decider saw, once
	 * they may decide it.
	 *
	 * @return array{LeaveRequest, \DateTimeImmutable}
	 * @throws ValidationException|ForbiddenException|NotFoundException
	 */
	private function loadForDecision(string $actorUid, int $id, #[\SensitiveParameter] ?string $comment, ?string $updatedAt): array {
		if ($comment !== null && mb_strlen($comment) > self::MAX_COMMENT_LENGTH) {
			throw new ValidationException($this->l->t('Comment is too long.'));
		}
		$seen = $this->seenUpdatedAt($updatedAt);
		$request = $this->get($actorUid, $id);
		if (!$this->permission->canDecide($actorUid, $request)) {
			throw new ForbiddenException($this->l->t('Not allowed to decide this request'));
		}
		return [$request, $this->requireSeen($seen)];
	}

	/** Saves $request as decided by $actorUid now, in $status */
	private function decided(LeaveRequest $request, string $status, string $actorUid): LeaveRequest {
		$now = $this->clock->now();
		$request->setStatus($status);
		$request->setDecidedBy($actorUid);
		$request->setDecidedAt($now);
		$request->setUpdatedAt($now);
		return $this->requestMapper->update($request);
	}

	/**
	 * @param ?string $updatedAt the request's `updatedAt` as the decider last saw it,
	 *                           required: a request changed since is not decided (409)
	 */
	public function approve(string $actorUid, int $id, #[\SensitiveParameter] ?string $comment, ?string $updatedAt): LeaveRequest {
		[$request, $seen] = $this->loadForDecision($actorUid, $id, $comment, $updatedAt);
		$status = $request->getStatus();

		if (in_array($status, LeaveRequest::PENDING_STATUSES, true)) {
			// Approving an edit both approves the new request and retires the one it
			// supersedes. If only the first half committed, the employee would hold two
			// overlapping approved requests and be charged for both — so the two writes
			// are one transaction, taken under the employee's lock so a concurrent edit
			// cannot slip a new sibling in between.
			[$request, $retired] = $this->withEmployeeLock(
				$request->getEmployeeUid(),
				fn (): array => $this->atomic(function () use ($actorUid, $id, $comment, $seen): array {
					$request = $this->freshForTransition($id, LeaveRequest::PENDING_STATUSES, $seen);
					$request->setDecisionComment($comment);
					$request = $this->decided($request, LeaveRequest::STATUS_APPROVED, $actorUid);
					return [$request, $this->retireSuperseded($request)];
				}, $this->db),
			);

			// Side effects follow the commit; see the class docblock.
			if ($retired !== null) {
				// The retired request is closed now, so any decision it was still
				// waiting on is moot — a withdrawal request against it above all,
				// which would otherwise sit in the manager's notifications offering
				// to withdraw leave that no longer exists.
				$this->notifications->dismiss($retired);
				// retireSuperseded() cancels the original with a direct write, so it
				// never passes through transitionToCancelled() where the replacement
				// would normally be released. Whoever covered the *old* version and is
				// not covering the new one has to be told, or they go on believing they
				// are on the hook. Staying silent when the person is unchanged is
				// deliberate: they still cover, and "no longer covering" immediately
				// followed by "you are covering" is noise, not information.
				$covering = array_map(static fn (Replacement $r): string => $r->getReplacementUid(), $this->replacements->forRequest((int)$request->getId()));
				$released = array_values(array_filter(
					$this->replacements->forRequest((int)$retired->getId()),
					static fn (Replacement $r): bool => !in_array($r->getReplacementUid(), $covering, true),
				));
				if ($released !== []) {
					$this->notifications->notifyReplacementCancelled($retired, $released);
				}
			}
			// Clear the now-stale "needs a decision" notifications other deciders
			// (e.g. the rest of the HR group) still have, then notify the outcome.
			$this->notifications->dismiss($request);
			$this->notifications->notifyDecision($request, true);
			$this->notifications->notifyReplacementAssigned($request, $this->replacements->forRequest((int)$request->getId()));
			$this->activity->publish(ActivityPublisher::SUBJECT_APPROVED, $this->activityParams($request), [$request->getEmployeeUid(), $actorUid], $request);
			$this->audit('request_approved', $request, ['actor' => $actorUid, 'hrDetail' => $comment]);
			return $request;
		}

		if ($status === LeaveRequest::STATUS_WITHDRAWAL_PENDING) {
			// Approving a withdrawal cancels the leave.
			return $this->transitionToCancelled($actorUid, $request, [LeaveRequest::STATUS_WITHDRAWAL_PENDING], 'withdrawal_approved', $seen);
		}
		throw new ConflictException($this->l->t('This request cannot be approved in its current state.'));
	}

	/**
	 * @param ?string $updatedAt see {@see approve()}
	 */
	public function reject(string $actorUid, int $id, #[\SensitiveParameter] string $comment, ?string $updatedAt): LeaveRequest {
		if (trim($comment) === '') {
			throw new ValidationException($this->l->t('A comment is required when declining.'));
		}
		[$request, $seen] = $this->loadForDecision($actorUid, $id, $comment, $updatedAt);
		$status = $request->getStatus();

		if (in_array($status, LeaveRequest::PENDING_STATUSES, true)) {
			$request = $this->withEmployeeLock($request->getEmployeeUid(), fn (): LeaveRequest => $this->atomic(function () use ($actorUid, $id, $comment, $seen): LeaveRequest {
				$request = $this->freshForTransition($id, LeaveRequest::PENDING_STATUSES, $seen);
				$request->setDecisionComment($comment);
				return $this->decided($request, LeaveRequest::STATUS_REJECTED, $actorUid);
			}, $this->db));
			$this->notifications->dismiss($request);
			$this->notifications->notifyDecision($request, false);
			$this->activity->publish(ActivityPublisher::SUBJECT_REJECTED, $this->activityParams($request), [$request->getEmployeeUid(), $actorUid], $request);
			$this->audit('request_rejected', $request, ['actor' => $actorUid, 'hrDetail' => $comment]);
			return $request;
		}

		if ($status === LeaveRequest::STATUS_WITHDRAWAL_PENDING) {
			// Rejecting a withdrawal returns the leave to approved. Keep the original
			// approval comment intact and record the refusal as a comment instead —
			// the status change and that comment are one unit, or the employee could
			// see their leave reinstated with no stated reason.
			$request = $this->withEmployeeLock($request->getEmployeeUid(), fn (): LeaveRequest => $this->atomic(function () use ($actorUid, $id, $comment, $seen): LeaveRequest {
				$request = $this->freshForTransition($id, [LeaveRequest::STATUS_WITHDRAWAL_PENDING], $seen);
				$request->setStatus(LeaveRequest::STATUS_APPROVED);
				$request->setUpdatedAt($this->clock->now());
				$request = $this->requestMapper->update($request);
				$this->recordSystemComment($actorUid, $request, 'Withdrawal declined: ' . $comment);
				return $request;
			}, $this->db));
			$this->notifications->dismiss($request);
			// A declined withdrawal is not an approval — tell the employee their
			// leave stands, not "your leave was approved, enjoy!".
			$this->notifications->notifyWithdrawalRejected($request, $comment, $actorUid);
			$this->activity->publish(ActivityPublisher::SUBJECT_APPROVED, $this->activityParams($request), [$request->getEmployeeUid(), $actorUid], $request);
			$this->audit('withdrawal_rejected', $request, ['actor' => $actorUid, 'hrDetail' => $comment]);
			return $request;
		}
		throw new ConflictException($this->l->t('This request cannot be declined in its current state.'));
	}

	/**
	 * Mark a pending request as escalated to HR (used by the EscalationJob, §5.4).
	 */
	public function escalate(LeaveRequest $request): void {
		// Nobody needs to decide for somebody who left (disabled account)
		if ($request->getStatus() !== LeaveRequest::STATUS_PENDING || !$this->employees->isActive($request->getEmployeeUid())) {
			return;
		}
		$now = $this->clock->now();
		// A conditional flip, not an entity update: the caller picked this request
		// from a list read moments earlier, and the manager may have decided it in
		// between. markEscalated() refuses to overwrite anything but PENDING, so a
		// fresh decision can never be clobbered back to ESCALATED here.
		if (!$this->requestMapper->markEscalated((int)$request->getId(), $now)) {
			return;
		}
		$request->setStatus(LeaveRequest::STATUS_ESCALATED);
		$request->setEscalated(true);
		$request->setUpdatedAt($now);
		$hrUids = $this->permission->getHrUids();
		$this->notifications->notifyEscalation($request, $hrUids);
		$this->activity->publish(ActivityPublisher::SUBJECT_ESCALATED, $this->activityParams($request), [$request->getEmployeeUid(), ...$hrUids], $request);
		$this->audit('request_escalated', $request, ['actor' => RequestEvent::ACTOR_SYSTEM]);
	}

	/**
	 * Hand a request whose manager is gone over to HR: a pending one is escalated,
	 * and for a withdrawal awaiting its decision HR is asked again, as it stays
	 * in that state until somebody decides.
	 */
	public function handOverToHr(LeaveRequest $request): void {
		if ($request->getStatus() === LeaveRequest::STATUS_WITHDRAWAL_PENDING) {
			$this->notifications->notifyWithdrawal($request, $this->permission->getHrUids());
			return;
		}
		$this->escalate($request);
	}

	// ------------------------------------------------------------- comments ----

	public function addComment(string $actorUid, int $id, #[\SensitiveParameter] string $body): RequestComment {
		$request = $this->get($actorUid, $id);
		// The thread of a confidential absence (§5.7) is read by HR alone, so only
		// HR writes to it.
		$confidential = $this->permission->isHrOnlyRequest($request);
		if ($confidential && !$this->permission->isHr($actorUid)) {
			throw new ForbiddenException($this->l->t('Only HR can comment on this absence.'));
		}
		if (trim($body) === '') {
			throw new ValidationException($this->l->t('Comment cannot be empty.'));
		}
		if (mb_strlen($body) > self::MAX_COMMENT_LENGTH) {
			throw new ValidationException($this->l->t('Comment is too long.'));
		}
		$comment = new RequestComment();
		$comment->setRequestId($request->getId());
		$comment->setAuthorUid($actorUid);
		$comment->setBody($body);
		$comment->setConfidential($confidential);
		$comment->setCreatedAt($this->clock->now());
		$comment = $this->commentMapper->insert($comment);
		$this->audit('comment_added', $request, ['actor' => $actorUid, 'hrDetail' => $body]);
		$this->notifications->notifyComment($request, $comment, $this->commentRecipients($request));
		return $comment;
	}

	/**
	 * Who hears about a comment: the employee and their line manager, plus HR once
	 * the request has been through them, so a question HR asked does not sit
	 * unanswered. The author is filtered out by the notification service.
	 *
	 * @return string[]
	 */
	private function commentRecipients(LeaveRequest $request): array {
		// On a confidential absence (§5.7) the comment thread is HR-only: getDetail
		// hides comments from the employee and manager, so their content must not be
		// pushed out by notification/email either. Only HR hears about it.
		if ($this->permission->isHrOnlyRequest($request)) {
			return $this->involvedHr($request);
		}
		$recipients = [$request->getEmployeeUid(), (string)$this->managerResolver->getManagerUid($request->getEmployeeUid())];
		if ($request->getEscalated()) {
			$recipients = [...$recipients, ...$this->involvedHr($request)];
		}
		return array_values(array_unique(array_filter($recipients)));
	}

	/**
	 * The HR members who took the request up, by deciding it or commenting on it;
	 * all of HR while nobody has, as somebody still has to.
	 *
	 * @return list<string>
	 */
	private function involvedHr(LeaveRequest $request): array {
		$hr = array_values(array_unique(array_filter($this->permission->getHrUids())));
		$involved = array_map(static fn (RequestComment $comment): string => $comment->getAuthorUid(), $this->commentMapper->findForRequest((int)$request->getId()));
		$involved[] = (string)$request->getDecidedBy();
		$taken = array_values(array_intersect($hr, $involved));
		return $taken === [] ? $hr : $taken;
	}

	// --------------------------------------------------------------- helpers ----

	/**
	 * The disability flag (§5.8) was set or cleared: an entry in the request's
	 * history that only HR is shown, like the flag itself.
	 */
	private function recordDisability(LeaveRequest $request, string $actorUid): void {
		try {
			$event = new RequestEvent();
			$event->setRequestId((int)$request->getId());
			$event->setActorUid($actorUid);
			$event->setEventType(self::EVENT_DISABILITY);
			$event->setDetail($request->getDisability() ? 'Set' : 'Cleared');
			$event->setConfidential($this->permission->isHrOnlyRequest($request));
			$event->setCreatedAt($this->clock->now());
			$this->eventMapper->insert($event);
		} catch (\Throwable $e) {
			// History is best-effort: never let it break the workflow.
			$this->logger->warning('Absence: could not record history event', ['exception' => $e]);
		}
	}

	/**
	 * Record an important action: (1) a line in the Nextcloud server log and an
	 * entry in the admin audit log, both with ids only, and (2) an immutable entry
	 * in the request's own history timeline shown to the employee, manager and HR
	 * (§15.1). Its `detail` is what everyone reads; `hrDetail` is the same entry
	 * with the free text (reasons, notes, comments), which only HR reads (§3.7).
	 *
	 * @param array<string,mixed> $extra `actor` and the optional `detail` and `hrDetail` are consumed
	 */
	/**
	 * @param array<string,mixed>|null $before {@see snapshot()} of an edited request, for the change event
	 * @param bool $history false when the history entry would have nothing to say
	 */
	private function audit(string $action, LeaveRequest $request, #[\SensitiveParameter] array $extra = [], #[\SensitiveParameter] ?array $before = null, bool $history = true): void {
		$actor = (string)($extra['actor'] ?? RequestEvent::ACTOR_SYSTEM);
		$detail = isset($extra['detail']) && $extra['detail'] !== ''
			? (string)$extra['detail']
			: null;
		$hrDetail = isset($extra['hrDetail']) && $extra['hrDetail'] !== ''
			? (string)$extra['hrDetail']
			: null;

		$this->logger->info('Absence action: ' . $action, [
			'app' => 'absence',
			'action' => $action,
			'actor' => $actor,
			'requestId' => $request->getId(),
			'employee' => $request->getEmployeeUid(),
		]);
		$operation = match ($action) {
			'request_created' => Operation::RequestCreated,
			'request_updated' => Operation::RequestUpdated,
			'request_edited_superseding' => Operation::RequestResubmitted,
			'request_hr_edited' => Operation::RequestHrEdited,
			'request_approved' => Operation::RequestApproved,
			'request_rejected' => Operation::RequestRejected,
			'request_escalated' => Operation::RequestEscalated,
			'request_cancelled' => Operation::RequestCancelled,
			'request_restored' => Operation::RequestRestored,
			'request_sick_rescheduled' => Operation::RequestRescheduled,
			'withdrawal_requested' => Operation::WithdrawalRequested,
			'withdrawal_approved' => Operation::WithdrawalApproved,
			'withdrawal_rejected' => Operation::WithdrawalRejected,
			'comment_added' => Operation::CommentAdded,
		};
		$this->eventDispatcher->dispatchTyped($operation->event(
			'Absence request %s: %s by %s', ['requestId' => (string)$request->getId(), 'action' => $action, 'actor' => $actor],
		));

		// Other apps learn about changes to the absence itself, not about comments
		if ($action !== 'comment_added') {
			$this->pendingEvents[] = [$action, $request, $before];
			if (!$this->db->inTransaction()) {
				$this->dispatchPendingEvents();
			}
		}

		if (!$history) {
			return;
		}
		try {
			$event = new RequestEvent();
			$event->setRequestId((int)$request->getId());
			$event->setActorUid($actor);
			$event->setEventType($action);
			$event->setDetail($detail);
			$event->setHrDetail($hrDetail === $detail ? null : $hrDetail);
			// An edit that leaves a confidential type (§5.7) still describes it
			$hrOnlyIds = $this->leaveTypeMapper->hrOnlyTypeIds();
			$event->setConfidential(in_array($request->getTypeId(), $hrOnlyIds, true)
				|| in_array($before['typeId'] ?? null, $hrOnlyIds, true));
			$event->setCreatedAt($this->clock->now());
			$this->eventMapper->insert($event);
		} catch (\Throwable $e) {
			// History is best-effort: never let it break the workflow.
			$this->logger->warning('Absence: could not record history event', ['exception' => $e]);
		}
	}

	private function dispatchPendingEvents(): void {
		$events = $this->pendingEvents;
		$this->pendingEvents = [];
		foreach ($events as [$action, $request, $before]) {
			try {
				// Mapped at dispatch time: the request carries its committed state
				$this->eventDispatcher->dispatchTyped(new LeaveRequestChangedEvent(
					$action,
					$this->absenceProvider->toAbsence($request),
					$before === null ? null : $this->absenceProvider->toAbsence($request, $before),
				));
			} catch (\Throwable $e) {
				// A failing listener must never break the leave workflow
				$this->logger->warning('Absence: change event listener failed', ['exception' => $e]);
			}
		}
	}

	private function recordSystemComment(string $authorUid, LeaveRequest $request, #[\SensitiveParameter] string $body): void {
		$comment = new RequestComment();
		$comment->setRequestId($request->getId());
		$comment->setAuthorUid($authorUid);
		$comment->setBody($body);
		$comment->setConfidential($this->permission->isHrOnlyRequest($request));
		$comment->setCreatedAt($this->clock->now());
		$this->commentMapper->insert($comment);
	}

	/**
	 * Cancel the request this one supersedes (§5.3). Database only: the caller
	 * handles the side effects once the transaction commits.
	 *
	 * @return ?LeaveRequest the retired request, or null if there was nothing to retire
	 */
	private function retireSuperseded(LeaveRequest $request): ?LeaveRequest {
		if ($request->getSupersedesId() === null) {
			return null;
		}
		try {
			$original = $this->requestMapper->findForUpdate($request->getSupersedesId());
		} catch (DoesNotExistException) {
			return null;
		}
		// WITHDRAWAL_PENDING counts as still in force, not just APPROVED: it is approved
		// leave awaiting a decision on withdrawing it, so it still occupies the dates and
		// still counts against the balance. Leaving it standing here is what let an
		// approved edit and its original both be counted. cancel() now refuses to start
		// a withdrawal while an edit is pending, so this pair can no longer be created —
		// but rows that predate that guard still have to retire cleanly.
		if (!in_array($original->getStatus(), [
			LeaveRequest::STATUS_APPROVED,
			LeaveRequest::STATUS_WITHDRAWAL_PENDING,
		], true)) {
			return null;
		}
		$now = $this->clock->now();
		$original->setStatus(LeaveRequest::STATUS_CANCELLED);
		$original->setDecidedAt($now);
		$original->setUpdatedAt($now);
		return $this->requestMapper->update($original);
	}

	private function resolveType(int $typeId): LeaveType {
		try {
			$type = $this->leaveTypeMapper->find($typeId);
		} catch (DoesNotExistException) {
			throw new ValidationException($this->l->t('Unknown leave type.'));
		}
		if (!$type->getEnabled()) {
			throw new ValidationException($this->l->t('This leave type is disabled.'));
		}
		return $type;
	}

	/**
	 * The type an employee's edit keeps or moves to. The request's own type may
	 * have been disabled since it was asked for; a type to move to has to be enabled.
	 *
	 * @param array<string,mixed> $data
	 * @throws ValidationException
	 */
	private function editedType(LeaveRequest $request, #[\SensitiveParameter] array $data): LeaveType {
		$typeId = (int)($data['typeId'] ?? $request->getTypeId());
		if ($typeId !== $request->getTypeId()) {
			return $this->resolveType($typeId);
		}
		try {
			return $this->leaveTypeMapper->find($typeId);
		} catch (DoesNotExistException) {
			throw new ValidationException($this->l->t('Unknown leave type.'));
		}
	}

	/**
	 * Guard the employee edit paths against reclassifying a request into a leave type
	 * that only HR may record (e.g. sick leave). Without this an employee could edit
	 * their own request to an HR-only or non-balance-counting type, mirroring the same
	 * check {@see create()} applies on submission (§5.6).
	 *
	 * @throws ForbiddenException
	 */
	private function assertSelfRequestable(LeaveType $type): void {
		if (!$type->getEmployeeRequestable()) {
			throw new ForbiddenException($this->l->t('This leave type is recorded by HR, not self-requested.'));
		}
	}

	/** Whether the request's leave type is HR-recorded (not self-requestable, §5.6). */
	private function isHrRecordedType(LeaveRequest $request): bool {
		try {
			return !$this->leaveTypeMapper->find($request->getTypeId())->getEmployeeRequestable();
		} catch (DoesNotExistException) {
			return false;
		}
	}

	/** Whether the request is sick leave or one of its categories (§5.6). */
	/**
	 * The working days the dates add up to, from the contract on the first day
	 * and the public holidays. Null where the count is not typed by hand (sick
	 * leave counts itself), for open-ended leave and for a half day saved
	 * before leave was taken in full days (§3.3).
	 */
	private function countedDaysFor(LeaveRequest $request): ?int {
		if ($request->getOpenEnded() || $this->isSickLeaveRequest($request) || fmod($request->getWorkingDays(), 1.0) !== 0.0) {
			return null;
		}
		return $this->workingDayCounter->count($request->getEmployeeUid(), $request->getStartDate(), $request->getEndDate());
	}

	private function isSickLeaveRequest(LeaveRequest $request): bool {
		try {
			return self::isSickLeave($this->leaveTypeMapper->find($request->getTypeId()));
		} catch (DoesNotExistException) {
			return false;
		}
	}

	/**
	 * Nobody decides their own leave: an HR edit keeps the request approved, so
	 * on one's own record it only moves between the types HR records.
	 *
	 * @param array<string,mixed> $data
	 * @throws ForbiddenException|ValidationException
	 */
	private function assertNotOwnRequestedType(string $actorUid, LeaveRequest $request, #[\SensitiveParameter] array $data): void {
		if ($actorUid === $request->getEmployeeUid() && isset($data['typeId'])
			&& $this->resolveType((int)$data['typeId'])->getEmployeeRequestable()) {
			throw new ForbiddenException($this->l->t('Somebody else from HR has to change your own absence to this leave type.'));
		}
	}

	private function normaliseDate(string $date): string {
		$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
		// The round trip refuses what the parser would roll over, like 31 February.
		if ($dt === false || $dt->format('Y-m-d') !== $date
			|| (int)$dt->format('Y') < EntitlementValidator::MIN_YEAR || (int)$dt->format('Y') > EntitlementValidator::MAX_YEAR) {
			throw new ValidationException($this->l->t('Invalid date: %s', [$date]));
		}
		return $date;
	}

	/**
	 * Who is asked to decide a withdrawal (§5.3): the manager, like for a new
	 * request, when they can decide it and are not away today; otherwise HR,
	 * never the employee themselves. An unanswered one reaches HR later
	 * ({@see \OCA\Absence\BackgroundJob\ReminderJob}).
	 *
	 * @return list<string>
	 */
	public function withdrawalDeciders(LeaveRequest $request): array {
		$managerUid = $this->managerResolver->getManagerUid($request->getEmployeeUid());
		if ($managerUid !== null && $this->permission->canDecide($managerUid, $request) && !$this->managerCurrentlyAway($managerUid)) {
			return [$managerUid];
		}
		return array_values(array_diff($this->permission->getHrUids(), [$request->getEmployeeUid()]));
	}

	/**
	 * Whether the assigned manager is on approved leave today (§5.4a) — on the
	 * server's calendar, like every company-wide decision.
	 */
	private function managerCurrentlyAway(string $managerUid): bool {
		$today = $this->clock->serverToday();
		return $this->requestMapper->hasApprovedAbsenceCovering($managerUid, $today, $today);
	}

	private function validateRange(string $actorUid, string $start, string $end, LeaveType $type, #[\SensitiveParameter] string $reason, bool $byManager = false): void {
		// A manager recording sick leave may go back further than the person themselves (§5.6)
		$isHr = $this->permission->isHr($actorUid) || $byManager;
		$this->assertValidRange($start, $end, $isHr ? self::MAX_HR_SPAN_DAYS : self::MAX_SPAN_DAYS);
		// the employee's own today, not UTC's — see ClockService
		$today = $this->clock->userToday();
		if (!$isHr && $this->isSelfReportableSick($type)) {
			// "I was sick yesterday" is a report like any other, for a few days (§5.6)
			$daysBack = $this->config->getSickReportDaysBack();
			if ($start < (new \DateTimeImmutable($today))->modify("-{$daysBack} days")->format('Y-m-d')) {
				throw new ValidationException($this->l->n(
					'Sick leave can be reported up to %n day back. Ask HR to record older days.',
					'Sick leave can be reported up to %n days back. Ask HR to record older days.',
					$daysBack,
				));
			}
		} elseif ($end < $today && !$isHr) {
			throw new ValidationException($this->l->t('You cannot request leave entirely in the past.'));
		}
		if ($type->getRequiresNote() && trim($reason) === '') {
			throw new ValidationException($this->l->t('This leave type requires a note.'));
		}
		if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
			throw new ValidationException($this->l->t('The reason is too long.'));
		}
	}

	/**
	 * Sick leave takes its days from vacation it falls on (§5.6): leave that
	 * counts against a balance is shortened, split around the sick days, or
	 * cancelled when they cover all of it, and its days go back to the balance
	 * with the new count. Other leave on those days still refuses the sick
	 * leave, as does vacation with a change or a withdrawal waiting for a
	 * decision: what it becomes is not settled yet. Runs under the employee
	 * lock, in the transaction of the sick leave.
	 *
	 * @return list<LeaveRequest> the vacation days the sick leave took, cancelled,
	 *                            for the caller to tie to it: they are vacation
	 *                            again if it is cancelled ({@see giveBackTakenDays()})
	 * @throws ConflictException
	 */
	private function makeRoomForSickLeave(string $actorUid, string $employeeUid, string $start, string $end): array {
		$taken = [];
		foreach ($this->requestMapper->findOverlapping($employeeUid, $start, $end) as $vacation) {
			try {
				$counts = $this->leaveTypeMapper->find($vacation->getTypeId())->getCountsAgainstBalance();
			} catch (DoesNotExistException) {
				continue;
			}
			if (!$counts) {
				continue;
			}
			if ($vacation->getStatus() === LeaveRequest::STATUS_WITHDRAWAL_PENDING
				|| $vacation->getSupersedesId() !== null
				|| $this->requestMapper->findBySupersedesId((int)$vacation->getId()) !== []) {
				throw new ConflictException($this->l->t('Your leave on these days has a change waiting for approval. Cancel the change first, or ask HR to record the sick leave.'));
			}
			$before = $this->snapshot($vacation);
			$dayBefore = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
			$dayAfter = (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
			$head = $vacation->getStartDate() < $start ? [$vacation->getStartDate(), $dayBefore] : null;
			$tail = $vacation->getEndDate() > $end ? [$dayAfter, $vacation->getEndDate()] : null;
			$pieces = array_values(array_filter([$head, $tail], fn (?array $piece): bool => $piece !== null
				&& $this->workingDayCounter->count($employeeUid, $piece[0], $piece[1]) > 0));

			$now = $this->clock->now();
			if ($pieces === []) {
				$vacation->setTakenStatus($vacation->getStatus());
				$vacation->setStatus(LeaveRequest::STATUS_CANCELLED);
				$vacation->setUpdatedAt($now);
				$this->requestMapper->update($vacation);
				$this->audit('request_cancelled', $vacation, ['actor' => $actorUid, 'detail' => 'Replaced by sick leave'], $before);
				$taken[] = $vacation;
				continue;
			}
			[$keepStart, $keepEnd] = $pieces[0];
			$covering = $this->replacements->forRequest((int)$vacation->getId());
			$vacation->setStartDate($keepStart);
			$vacation->setEndDate($keepEnd);
			$vacation->setWorkingDays((float)$this->workingDayCounter->count($employeeUid, $keepStart, $keepEnd));
			$vacation->setUpdatedAt($now);
			$this->requestMapper->update($vacation);
			$this->replacements->save((int)$vacation->getId(), ReplacementService::within($covering, $keepStart, $keepEnd));
			$this->audit('request_sick_rescheduled', $vacation, ['actor' => $actorUid, 'detail' => $this->describeChanges($before, $vacation, false) . ' · Shortened by sick leave', 'hrDetail' => $this->describeChanges($before, $vacation, true) . ' · Shortened by sick leave'], $before);

			if (isset($pieces[1])) {
				[$restStart, $restEnd] = $pieces[1];
				$rest = new LeaveRequest();
				foreach (['EmployeeUid', 'ManagerUid', 'TypeId', 'Status', 'Reason', 'DecidedBy', 'DecidedAt', 'DecisionComment', 'Escalated', 'Disability'] as $field) {
					$rest->{'set' . $field}($vacation->{'get' . $field}());
				}
				$rest->setStartDate($restStart);
				$rest->setEndDate($restEnd);
				$rest->setWorkingDays((float)$this->workingDayCounter->count($employeeUid, $restStart, $restEnd));
				$rest->setCreatedAt($now);
				$rest->setUpdatedAt($now);
				$rest = $this->requestMapper->insert($rest);
				$this->replacements->save((int)$rest->getId(), ReplacementService::within($covering, $restStart, $restEnd));
				$this->audit('request_created', $rest, ['actor' => $actorUid, 'detail' => $this->historyLabel($this->leaveTypeMapper->find($rest->getTypeId())) . ', ' . $this->describeRange($rest) . ' (' . $this->days($rest->getWorkingDays()) . ') · Rest of a leave split by sick leave']);
			}

			// The days in between, from what was dropped before them to what was dropped after
			$takenStart = $head !== null && $pieces[0] === $head ? $start : $before['startDate'];
			$takenEnd = $tail !== null && end($pieces) === $tail ? $end : $before['endDate'];
			$days = new LeaveRequest();
			foreach (['EmployeeUid', 'ManagerUid', 'TypeId', 'Reason', 'DecidedBy', 'DecidedAt', 'DecisionComment', 'Escalated', 'Disability'] as $field) {
				$days->{'set' . $field}($vacation->{'get' . $field}());
			}
			$days->setStatus(LeaveRequest::STATUS_CANCELLED);
			$days->setTakenStatus($vacation->getStatus());
			$days->setTakenFromId((int)$vacation->getId());
			$days->setStartDate($takenStart);
			$days->setEndDate($takenEnd);
			$days->setWorkingDays((float)$this->workingDayCounter->count($employeeUid, $takenStart, $takenEnd));
			$days->setCreatedAt($now);
			$days->setUpdatedAt($now);
			$days = $this->requestMapper->insert($days);
			$this->replacements->save((int)$days->getId(), ReplacementService::within($covering, $takenStart, $takenEnd));
			$taken[] = $days;
		}
		return $taken;
	}

	/**
	 * Cancelled sick leave gives back to vacation the days it took from it
	 * (§5.6): they were vacation, the person does not get them back. They get
	 * the status they had, so undecided days wait for a decision again. Days
	 * other leave covers by now stay as they are, as do days cut from a request
	 * that was rejected or cancelled since. Runs in the transaction of the
	 * cancellation.
	 *
	 * @return list<LeaveRequest> the days given back
	 */
	private function giveBackTakenDays(string $actorUid, LeaveRequest $sickLeave): array {
		$restored = [];
		foreach ($this->requestMapper->findTakenBy((int)$sickLeave->getId()) as $days) {
			if ($days->getStatus() !== LeaveRequest::STATUS_CANCELLED
				|| ($days->getTakenFromId() !== null && !$this->stillBooked($days->getTakenFromId()))
				|| $this->requestMapper->findOverlapping($days->getEmployeeUid(), $days->getStartDate(), $days->getEndDate(), [$sickLeave->getId()]) !== []) {
				continue;
			}
			$status = $days->getTakenStatus() ?? LeaveRequest::STATUS_APPROVED;
			$before = $this->snapshot($days);
			if ($status !== LeaveRequest::STATUS_APPROVED) {
				// Asked for again like a new request: the current line manager, a new
				// escalation window from today (§5.4), and HR when there is nobody to
				// decide or the manager is away until after it starts (§5.4a)
				$managerUid = $this->managerResolver->getManagerUid($days->getEmployeeUid());
				$days->setManagerUid($managerUid);
				$days->setCreatedAt($this->clock->now());
				if ($status === LeaveRequest::STATUS_PENDING && $this->availability->needsHrNow($managerUid, $days, $this->clock->serverToday())) {
					$status = LeaveRequest::STATUS_ESCALATED;
				}
				$days->setEscalated($status === LeaveRequest::STATUS_ESCALATED);
			}
			$days->setStatus($status);
			$days->setTakenById(null);
			$days->setUpdatedAt($this->clock->now());
			$this->requestMapper->update($days);
			$this->audit('request_restored', $days, ['actor' => $actorUid, 'detail' => 'Vacation again: the sick leave on these days was cancelled'], $before);
			$restored[] = $days;
		}
		return $restored;
	}

	/**
	 * Whether the leave of a request is still booked, by it or by an edit that
	 * replaced it (§5.3): not rejected, cancelled or gone.
	 */
	private function stillBooked(int $id): bool {
		try {
			if (in_array($this->requestMapper->find($id)->getStatus(), LeaveRequest::ACTIVE_STATUSES, true)) {
				return true;
			}
		} catch (DoesNotExistException) {
			return false;
		}
		foreach ($this->requestMapper->findBySupersedesId($id) as $edit) {
			if ($this->stillBooked((int)$edit->getId())) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sick leave or any of its categories, confidential ones included (§5.6, §5.7).
	 */
	public static function isSickLeave(LeaveType $type): bool {
		return $type->getKey() === LeaveType::SICK_KEY || $type->getParentKey() === LeaveType::SICK_KEY;
	}

	/**
	 * Move the end of approved sick leave (§5.6): the person is back, it goes on
	 * longer, or open-ended leave grows by a day. Booked straight away like any
	 * sick leave, recorded in the history; the caller checks who may. When it
	 * grows, the added days are taken from vacation like new sick leave takes them.
	 *
	 * @param ?string $actorUid null for the app itself
	 * @throws ConflictException|NotFoundException|ValidationException
	 */
	public function rescheduleSickLeave(?string $actorUid, LeaveRequest $request, string $end, bool $openEnded, float $workingDays): LeaveRequest {
		$end = $this->normaliseDate($end);
		if ($end < $request->getStartDate()) {
			throw new ValidationException($this->l->t('Sick leave cannot end before it starts.'));
		}
		$workingDays = $this->normaliseWorkingDays($workingDays);
		$this->assertWorkingDaysFitRange($workingDays, $request->getStartDate(), $end);
		[$request, $before] = $this->withEmployeeLock($request->getEmployeeUid(), fn (): array => $this->atomic(function () use ($actorUid, $request, $end, $openEnded, $workingDays): array {
			$request = $this->freshForTransition((int)$request->getId(), [LeaveRequest::STATUS_APPROVED]);
			$before = $this->snapshot($request);
			if ($end > $request->getEndDate()) {
				$from = (new \DateTimeImmutable($request->getEndDate()))->modify('+1 day')->format('Y-m-d');
				foreach ($this->makeRoomForSickLeave($actorUid ?? RequestEvent::ACTOR_SYSTEM, $request->getEmployeeUid(), $from, $end) as $days) {
					$days->setTakenById((int)$request->getId());
					$this->requestMapper->update($days);
				}
			}
			$request->setEndDate($end);
			$request->setWorkingDays($workingDays);
			if ($openEnded && !$request->getOpenEnded()) {
				$request->setConfirmedAt($this->clock->now());
			}
			$request->setOpenEnded($openEnded);
			$this->assertNoOverlap($request->getEmployeeUid(), $request->getStartDate(), $end, $this->chainExcludeIds($request));
			$request->setUpdatedAt($this->clock->now());
			return [$this->requestMapper->update($request), $before];
		}, $this->db));

		$detail = $this->describeChanges($before, $request, false);
		$this->audit('request_sick_rescheduled', $request, ['actor' => $actorUid ?? RequestEvent::ACTOR_SYSTEM, 'detail' => $detail, 'hrDetail' => $this->describeChanges($before, $request, true)], $before, history: $detail !== null);
		return $request;
	}

	/**
	 * Sick leave or one of its categories the person may see, when employees may
	 * report their own (§5.6).
	 */
	private function isSelfReportableSick(LeaveType $type): bool {
		return ($type->getKey() === LeaveType::SICK_KEY || $type->isSickCategory()) && $this->config->canEmployeesReportSick();
	}

	/**
	 * Only one edit may be in flight per approved request: a second one would be
	 * excluded from the overlap check as part of the supersedes chain, and once the
	 * first edit is approved (retiring the original) nothing would retire the other —
	 * two overlapping approved requests, both counted against the balance (§5.3).
	 *
	 * @throws ConflictException
	 */
	private function assertNoPendingEdit(LeaveRequest $original): void {
		foreach ($this->requestMapper->findBySupersedesId($original->getId()) as $sibling) {
			if (!in_array($sibling->getStatus(), LeaveRequest::TERMINAL_STATUSES, true)) {
				throw new ConflictException($this->l->t('There is already a pending edit of this leave. Wait for its approval, or cancel it first.'));
			}
		}
	}

	/**
	 * @param int[] $excludeIds
	 */
	private function assertNoOverlap(string $employeeUid, string $start, string $end, array $excludeIds = []): void {
		if ($this->requestMapper->findOverlapping($employeeUid, $start, $end, $excludeIds) !== []) {
			throw new ConflictException($this->l->t('You already have a leave request overlapping these dates.'));
		}
	}

	/**
	 * The full supersedes-chain around a request (itself, the request it supersedes,
	 * and any pending edits that supersede it) — excluded from overlap checks so an
	 * approved original and its in-flight edit don't flag each other (§5.3).
	 *
	 * @return list<int>
	 */
	private function chainExcludeIds(LeaveRequest $request): array {
		$ids = [];
		$id = $request->getId();
		if ($id !== null) {
			$ids[] = $id;
		}
		$supersedesId = $request->getSupersedesId();
		if ($supersedesId !== null) {
			$ids[] = $supersedesId;
		}
		foreach ($this->requestMapper->findBySupersedesId($request->getId()) as $child) {
			$childId = $child->getId();
			if ($childId !== null) {
				$ids[] = $childId;
			}
		}
		return $ids;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function activityParams(LeaveRequest $request): array {
		return [
			'requestId' => $request->getId(),
			'employee' => $request->getEmployeeUid(),
			'start' => $request->getStartDate(),
			'end' => $request->getEndDate(),
		];
	}
}
