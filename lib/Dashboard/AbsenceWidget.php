<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Dashboard;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\BalanceService;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\ManagerResolver;
use OCA\Absence\Service\PermissionService;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Dashboard widget (spec §15.6). Role-aware:
 *  - every employee sees their own balance and upcoming/pending leave;
 *  - line managers additionally see requests from their team awaiting a decision;
 *  - HR sees the escalated queue across the whole company.
 *
 * Implemented as an API widget so the core Dashboard renders the item list — no
 * custom frontend bundle required.
 */
class AbsenceWidget implements IAPIWidget, IAPIWidgetV2, IIconWidget {
	public function __construct(
		private IL10N $l,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
		private LeaveRequestMapper $requestMapper,
		private ClockService $clock,
		private LeaveTypeMapper $leaveTypeMapper,
		private BalanceService $balanceService,
		private PermissionService $permission,
		private ManagerResolver $managerResolver,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'absence';
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l->t('Absence');
	}

	#[\Override]
	public function getOrder(): int {
		return 20;
	}

	#[\Override]
	public function getIconClass(): string {
		return 'icon-absence';
	}

	#[\Override]
	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('absence', 'app-dark.svg'));
	}

	#[\Override]
	public function getUrl(): ?string {
		return $this->urlGenerator->linkToRouteAbsolute('absence.page.index');
	}

	#[\Override]
	public function load(): void {
		// Nothing to enqueue: the core Dashboard renders the API items.
	}

	/**
	 * @return list<WidgetItem>
	 */
	#[\Override]
	public function getItems(string $userId, ?string $since = null, int $limit = 7): array {
		return $this->buildItems($userId, $limit);
	}

	#[\Override]
	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$items = $this->buildItems($userId, $limit);
		return new WidgetItems(
			$items,
			$this->l->t('Nothing booked yet. Time to plan a break? 🌴'),
		);
	}

	/**
	 * @return list<WidgetItem>
	 */
	private function buildItems(string $userId, int $limit): array {
		$appIcon = $this->getIconUrl();
		$base = $this->urlGenerator->linkToRouteAbsolute('absence.page.index');
		$isHr = $this->permission->isHr($userId);
		$reports = $this->managerResolver->getDirectReports($userId);
		$isManager = $reports !== [];
		$types = $this->typeLabels();
		// Confidential categories (§5.7): even the employee's own widget shows a
		// neutral label, matching every other non-HR surface.
		$hrOnlyIds = $isHr ? [] : $this->leaveTypeMapper->hrOnlyTypeIds();

		$items = [];

		// 1. Own balance summary (all employees).
		$summary = $this->balanceSummary($userId);
		if ($summary !== null) {
			$items[] = new WidgetItem(
				$summary['title'],
				$summary['subtitle'],
				$base . '#/my',
				$appIcon,
				'balance',
			);
		}

		// 2. Own upcoming / pending leave (all employees).
		$today = $this->clock->userToday();
		foreach ($this->ownUpcoming($userId) as $r) {
			$label = $this->typeLabel($r, $types, $hrOnlyIds);
			// For approved leave the countdown ("In 12 days") is the fun, useful line;
			// anything still undecided keeps its status, which is what matters there.
			$subtitle = $r->getStatus() === LeaveRequest::STATUS_APPROVED
				? $this->countdownLabel($r, $today)
				: $this->statusLabel($r->getStatus());
			$items[] = new WidgetItem(
				$label . ' · ' . $this->range($r),
				$subtitle,
				$base . '#/requests/' . $r->getId(),
				$appIcon,
				'own-' . $r->getId(),
			);
		}

		// 3. Manager: team requests awaiting their decision.
		if ($isManager) {
			foreach ($this->requestMapper->findPendingForEmployees($reports) as $r) {
				if (!$this->permission->canDecide($userId, $r)) {
					continue;
				}
				$items[] = new WidgetItem(
					$this->displayName($r->getEmployeeUid()) . ' · ' . $this->typeLabel($r, $types, $hrOnlyIds),
					$this->l->t('Awaiting your approval · %s', [$this->range($r)]),
					$base . '#/requests/' . $r->getId(),
					$appIcon,
					'approve-' . $r->getId(),
				);
			}
		}

		// 4. HR: escalated queue across the company.
		if ($isHr) {
			foreach ($this->requestMapper->findEscalated() as $r) {
				if (!$this->permission->canDecide($userId, $r)) {
					continue;
				}
				$items[] = new WidgetItem(
					$this->displayName($r->getEmployeeUid()) . ' · ' . $this->typeLabel($r, $types, $hrOnlyIds),
					$this->l->t('Escalated, needs HR · %s', [$this->range($r)]),
					$base . '#/requests/' . $r->getId(),
					$appIcon,
					'hr-' . $r->getId(),
				);
			}
		}

		return array_slice($items, 0, $limit);
	}

	/**
	 * @return array{title:string,subtitle:string}|null
	 */
	private function balanceSummary(string $userId): ?array {
		// Without a year the rows of every year with an entitlement come back, next year's first.
		foreach ($this->balanceService->getBalance($userId, $this->balanceService->currentYear())['balances'] as $row) {
			if ($row['typeKey'] === LeaveType::ANNUAL_KEY && $row['available'] !== null) {
				$available = $this->formatDays((float)$row['available']);
				$pending = (float)$row['pending'];
				$subtitle = $pending > 0
					? $this->l->t('%1$s taken · %2$s pending', [$this->formatDays((float)$row['used']), $this->formatDays($pending)])
					: $this->l->t('%s taken', [$this->formatDays((float)$row['used'])]);
				return [
					'title' => $this->l->n('%s day of annual leave available', '%s days of annual leave available', (int)ceil((float)$row['available']), [$available]),
					'subtitle' => $subtitle,
				];
			}
		}
		return null;
	}

	/**
	 * Non-terminal own requests that have not yet ended, soonest first.
	 *
	 * @return LeaveRequest[]
	 */
	private function ownUpcoming(string $userId): array {
		$today = $this->clock->userToday();
		$requests = array_filter(
			$this->requestMapper->findAllForEmployee($userId),
			static fn (LeaveRequest $r): bool => in_array($r->getStatus(), LeaveRequest::ACTIVE_STATUSES, true) && $r->getEndDate() >= $today,
		);
		usort($requests, static fn (LeaveRequest $a, LeaveRequest $b): int => $a->getStartDate() <=> $b->getStartDate());
		return $requests;
	}

	/**
	 * The countdown line for an approved leave: days until it starts, or where it
	 * stands once it is under way. {@see ownUpcoming()} only ever passes leave that
	 * has not yet ended, so there is no "already over" case to handle.
	 */
	private function countdownLabel(LeaveRequest $r, string $today): string {
		if ($r->getStartDate() > $today) {
			$days = (int)(new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($r->getStartDate()))->days;
			if ($days <= 1) {
				return $this->l->t('Starts tomorrow');
			}
			return $this->l->n('In %n day', 'In %n days', $days);
		}
		if ($r->getEndDate() > $today) {
			return $this->l->t('Off right now 🌴');
		}
		return $this->l->t('Last day today');
	}

	private function range(LeaveRequest $r): string {
		return $r->getStartDate() === $r->getEndDate()
			? $this->formatDate($r->getStartDate())
			: $this->formatDate($r->getStartDate()) . ' – ' . $this->formatDate($r->getEndDate());
	}

	private function formatDate(string $date): string {
		return (string)$this->l->l('date', new \DateTime($date), ['width' => 'medium']);
	}

	private function statusLabel(string $status): string {
		return match ($status) {
			LeaveRequest::STATUS_PENDING => $this->l->t('Pending'),
			LeaveRequest::STATUS_ESCALATED => $this->l->t('With HR'),
			LeaveRequest::STATUS_APPROVED => $this->l->t('Approved'),
			LeaveRequest::STATUS_WITHDRAWAL_PENDING => $this->l->t('Withdrawal pending'),
			LeaveRequest::STATUS_REJECTED => $this->l->t('Declined'),
			LeaveRequest::STATUS_CANCELLED => $this->l->t('Cancelled'),
			default => $status,
		};
	}

	/**
	 * @return array<int,string>
	 */
	private function typeLabels(): array {
		$labels = [];
		foreach ($this->leaveTypeMapper->findAll() as $type) {
			$labels[$type->getId()] = $type->getIcon() . ' ' . $type->getLabel();
		}
		return $labels;
	}

	/**
	 * @param array<int,string> $types from {@see typeLabels()}
	 * @param int[] $hrOnlyIds the types this viewer sees under the neutral label
	 */
	private function typeLabel(LeaveRequest $r, array $types, array $hrOnlyIds): string {
		return in_array($r->getTypeId(), $hrOnlyIds, true)
			? $this->l->t('Absent')
			: ($types[$r->getTypeId()] ?? $this->l->t('Leave'));
	}

	private function displayName(string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $uid;
	}

	private function formatDays(float $v): string {
		return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
	}
}
