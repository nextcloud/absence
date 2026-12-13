<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\RequestEvent;
use OCA\Absence\Db\RequestEventMapper;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * CSV export for HR (spec §13). XLSX is offered as a documented CSV fallback so the
 * app carries no heavy spreadsheet dependency in phase 1.
 */
class ExportService {
	use DateRangeTrait;

	/** The history entries that start a request */
	private const ENTERED_EVENTS = [ActivityPublisher::SUBJECT_CREATED, RequestEvent::TYPE_IMPORTED, 'request_edited_superseding'];
	/** The history entries of a decision, by the column pair they fill; an approved withdrawal cancels the leave */
	private const DECISION_EVENTS = [
		ActivityPublisher::SUBJECT_APPROVED => 'approved',
		ActivityPublisher::SUBJECT_REJECTED => 'declined',
		ActivityPublisher::SUBJECT_CANCELLED => 'cancelled',
		'withdrawal_approved' => 'cancelled',
	];

	public function __construct(
		private LeaveRequestMapper $requestMapper,
		private RequestEventMapper $eventMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private ReportService $reportService,
		private PeopleFilter $people,
		private IUserManager $userManager,
		private IL10N $l,
	) {
	}

	/**
	 * The leave of a range, narrowed to the people, the one person, the type
	 * and the statuses of the filter, each optional.
	 *
	 * @param array{group?: ?string, manager?: ?string, region?: ?string, employeeUid?: ?string, typeId?: ?int, statuses?: list<string>} $filter
	 * @return array{filename:string,content:string}
	 */
	public function requestsCsv(string $from, string $to, array $filter = []): array {
		[$from, $to] = $this->assertValidRange($from, $to);
		// null = no filter; a set means "only these people", and an empty one nobody (§13)
		$memberUids = $this->people->uids(['group' => $filter['group'] ?? null, 'manager' => $filter['manager'] ?? null, 'region' => $filter['region'] ?? null]);
		$employeeUid = $filter['employeeUid'] ?? null;
		if ($employeeUid !== null && $employeeUid !== '') {
			$memberUids = $memberUids === null || isset($memberUids[$employeeUid]) ? [$employeeUid => true] : [];
		}
		$typeId = $filter['typeId'] ?? null;
		$statuses = $filter['statuses'] ?? [];
		$group = $filter['group'] ?? null;
		$types = $this->typeLabels();
		$rows = [[
			'ID', 'Employee', 'Account ID', 'Email', 'Manager', 'Type', 'Start', 'End', 'Working days', 'Status', 'Entered by', 'Entered at', 'Approved by', 'Approved at', 'Declined by', 'Declined at', 'Cancelled by', 'Cancelled at',
		]];
		$requests = array_values(array_filter(
			$this->requestMapper->findAllInRange($from, $to),
			static fn (LeaveRequest $r): bool => ($memberUids === null || isset($memberUids[$r->getEmployeeUid()]))
				&& ($typeId === null || $r->getTypeId() === $typeId)
				&& ($statuses === [] || in_array($r->getStatus(), $statuses, true)),
		));
		[$entered, $decisions] = $this->enteredAndDecided($requests);
		foreach ($requests as $r) {
			$id = (int)$r->getId();
			$enteredBy = $entered[$id] ?? null;
			$decision = [];
			foreach (['approved', 'declined', 'cancelled'] as $kind) {
				$event = $decisions[$id][$kind] ?? null;
				$decision[] = $event?->getActorUid() !== null ? $this->displayName($event->getActorUid()) : '';
				$decision[] = $event?->getCreatedAt()->format('Y-m-d H:i') ?? '';
			}
			// One lookup serves the name and the address.
			$employee = $this->userManager->get($r->getEmployeeUid());
			$rows[] = [
				(string)$r->getId(),
				$employee !== null ? $employee->getDisplayName() : $r->getEmployeeUid(),
				$r->getEmployeeUid(),
				(string)$employee?->getEMailAddress(),
				$r->getManagerUid() !== null ? $this->displayName($r->getManagerUid()) : '',
				$types[$r->getTypeId()] ?? (string)$r->getTypeId(),
				$r->getStartDate(),
				$r->getEndDate(),
				(string)$r->getWorkingDays(),
				$r->getStatus(),
				$enteredBy !== null ? $this->displayName($enteredBy) : '',
				$r->getCreatedAt()->format('Y-m-d H:i'),
				...$decision,
			];
		}
		return ['filename' => 'absence-requests-' . $from . '_' . $to . $this->groupSuffix($group) . '.csv', 'content' => $this->toCsv($rows)];
	}

	/**
	 * @param ?string $group restrict to the employees of one Nextcloud group
	 * @return array{filename:string,content:string}
	 */
	public function balancesCsv(int $year, ?string $group = null): array {
		$report = $this->reportService->balancesReport($year, $group);
		$rows = [[
			'Employee', 'Account ID', 'Email', 'Year', 'Type', 'Entitlement', 'Base', 'Carry-over', 'Adjustment', 'Used', 'Pending', 'Remaining', 'Available',
		]];
		// The report has one row per leave type: look each person up once.
		$emails = [];
		foreach ($report as $entry) {
			$uid = (string)$entry['employeeUid'];
			$emails[$uid] ??= (string)$this->userManager->get($uid)?->getEMailAddress();
			$rows[] = [
				$entry['displayName'],
				$uid,
				$emails[$uid],
				(string)$entry['year'],
				$entry['typeLabel'],
				(string)($entry['entitlement'] ?? ''),
				(string)$entry['baseDays'],
				(string)$entry['carryOverDays'],
				(string)$entry['manualAdjustment'],
				(string)$entry['used'],
				(string)$entry['pending'],
				(string)($entry['remaining'] ?? ''),
				(string)($entry['available'] ?? ''),
			];
		}
		return ['filename' => 'absence-balances-' . $year . $this->groupSuffix($group) . '.csv', 'content' => $this->toCsv($rows)];
	}

	/**
	 * Who entered each request, from its history: the person who asked, HR who
	 * recorded or imported it, or who edited it into a new one. And its last
	 * approval, decline and cancellation: leave HR recorded straight away was
	 * entered, nobody approved it.
	 *
	 * @param list<LeaveRequest> $requests
	 * @return array{0: array<int,?string>, 1: array<int,array<string,RequestEvent>>} the actor who entered it, and the events by decision, by request id
	 */
	private function enteredAndDecided(array $requests): array {
		$entered = [];
		$decisions = [];
		$ids = array_map(static fn (LeaveRequest $r): int => (int)$r->getId(), $requests);
		$events = $ids === [] ? [] : $this->eventMapper->findOfTypesForRequests($ids, [...self::ENTERED_EVENTS, ...array_keys(self::DECISION_EVENTS)]);
		foreach ($events as $event) {
			$id = $event->getRequestId();
			$kind = self::DECISION_EVENTS[$event->getEventType()] ?? null;
			if ($kind !== null) {
				$decisions[$id][$kind] = $event;
			} elseif (!array_key_exists($id, $entered)) {
				$entered[$id] = $event->getActorUid();
			}
		}
		return [$entered, $decisions];
	}

	/** Group marker for a filename, reduced to filesystem-safe characters. */
	private function groupSuffix(?string $group): string {
		if ($group === null || $group === '') {
			return '';
		}
		return '-' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $group);
	}

	/**
	 * @param list<list<string>> $rows
	 */
	private function toCsv(array $rows): string {
		// BOM so Excel opens UTF-8 correctly.
		$csv = "\xEF\xBB\xBF";
		foreach ($rows as $row) {
			// Every field is quoted (RFC 4180), so no value is ever read as more than one cell.
			$csv .= implode(',', array_map(
				fn (string $value): string => '"' . str_replace('"', '""', $this->sanitizeCell($value)) . '"',
				$row,
			)) . "\n";
		}
		return $csv;
	}

	/**
	 * Neutralize spreadsheet formula injection: a cell that begins with a formula
	 * trigger (=, +, -, @, tab or CR), also after leading spaces or quotes, is
	 * evaluated by Excel/LibreOffice/Sheets when the export is opened. Employee
	 * display names, account ids, e-mail addresses and leave-type labels are
	 * attacker-influenced free text, so prefix any such value with an apostrophe,
	 * which forces the client to treat the whole cell as literal text.
	 */
	private function sanitizeCell(string $value): string {
		// Plain numbers are never formulas: a negative adjustment like "-2" must stay
		// numeric instead of being exported as the text "'-2".
		if (is_numeric($value)) {
			return $value;
		}
		if (preg_match('/^[ "\']*[=+\-@\t\r]/', $value) === 1) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * @return array<int,string>
	 */
	private function typeLabels(): array {
		$labels = [];
		foreach ($this->leaveTypeMapper->findAll() as $type) {
			$labels[$type->getId()] = $type->getLabel();
		}
		return $labels;
	}

	private function displayName(string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $uid;
	}
}
