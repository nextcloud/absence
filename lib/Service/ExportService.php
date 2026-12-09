<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * CSV export for HR (spec §13). XLSX is offered as a documented CSV fallback so the
 * app carries no heavy spreadsheet dependency in phase 1.
 */
class ExportService {
	use DateRangeTrait;

	public function __construct(
		private LeaveRequestMapper $requestMapper,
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
			'ID', 'Employee', 'Account ID', 'Email', 'Manager', 'Type', 'Start', 'End', 'Working days', 'Status', 'Decided by', 'Decided at',
		]];
		foreach ($this->requestMapper->findAllInRange($from, $to) as $r) {
			if (($memberUids !== null && !isset($memberUids[$r->getEmployeeUid()]))
				|| ($typeId !== null && $r->getTypeId() !== $typeId)
				|| ($statuses !== [] && !in_array($r->getStatus(), $statuses, true))) {
				continue;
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
				$r->getDecidedBy() !== null ? $this->displayName($r->getDecidedBy()) : '',
				$r->getDecidedAt()?->format('Y-m-d H:i') ?? '',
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
