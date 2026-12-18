<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\EmployeeChange;
use OCA\Absence\Db\Entitlement;
use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Db\EntitlementEventMapper;
use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Db\RequestEventMapper;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\ResponseDefinitions;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Everything that happened to someone in a year, newest first (§6.4a): the
 * changes of their profile, of their vacation days, and of their leave.
 * Each part keeps the rules of the place it comes from: the profile history
 * is for the person and HR, the notes of the adjustments and the free text of
 * the requests are for HR, and confidential leave stays with HR.
 *
 * @psalm-import-type AbsenceTimelineEntry from ResponseDefinitions
 */
class TimelineService {
	public function __construct(
		private PermissionService $permission,
		private ProfileService $profiles,
		private EntitlementMapper $entitlements,
		private EntitlementEventMapper $entitlementEvents,
		private LeaveRequestMapper $requests,
		private RequestEventMapper $requestEvents,
		private LeaveTypeMapper $types,
		private IUserManager $userManager,
		private IL10N $l,
	) {
	}

	/**
	 * @return list<AbsenceTimelineEntry>
	 * @throws ForbiddenException|NotFoundException
	 */
	public function forEmployee(string $viewer, string $uid, int $year): array {
		if (!$this->permission->canViewBalanceOf($viewer, $uid)) {
			throw new ForbiddenException($this->l->t('You may not see this profile'));
		}
		if (!$this->userManager->userExists($uid)) {
			throw new NotFoundException($this->l->t('Employee not found'));
		}
		$isHr = $this->permission->isHr($viewer);
		$between = [new \DateTime(sprintf('%04d-01-01 00:00:00', $year)), new \DateTime(sprintf('%04d-01-01 00:00:00', $year + 1))];
		$hrOnly = $this->types->hrOnlyTypeIds();
		$labels = [];
		$sick = [];
		foreach ($this->types->findAll() as $type) {
			$labels[(int)$type->getId()] = $type->getLabel();
			// Sick leave and its categories, for the Sickness filter
			$sick[(int)$type->getId()] = $type->getKey() === LeaveType::SICK_KEY || $type->getParentKey() === LeaveType::SICK_KEY;
		}
		$names = [];
		$name = function (?string $actor) use (&$names): ?string {
			if ($actor === null || $actor === EntitlementEvent::ACTOR_SYSTEM) {
				return null;
			}
			return $names[$actor] ??= ($this->userManager->getDisplayName($actor) ?? $this->l->t('Deleted account'));
		};

		$entries = [];
		// The vacation days have their own entries below, with the note for HR
		if ($isHr || $viewer === $uid) {
			foreach ($this->profiles->history($uid, $between) as $change) {
				if ($change['field'] === EmployeeChange::ENTITLEMENT) {
					continue;
				}
				$entries[] = [
					'kind' => 'profile',
					'createdAt' => $change['createdAt'],
					'actor' => $change['actor'],
					'actorName' => $change['actorName'],
					'change' => $change,
				];
			}
		}

		/** @var array<int, Entitlement> $byId */
		$byId = [];
		foreach ($this->entitlements->findForEmployee($uid) as $entitlement) {
			$byId[(int)$entitlement->getId()] = $entitlement;
		}
		foreach ($this->entitlementEvents->findForEmployeeBetween($uid, ...$between) as $event) {
			$entitlement = $byId[$event->getEntitlementId()] ?? null;
			if ($entitlement === null || (!$isHr && in_array($entitlement->getTypeId(), $hrOnly, true))) {
				continue;
			}
			/** @var 'base_days'|'carry_over_days'|'manual_adjustment' $figure */
			$figure = $event->getField();
			$entries[] = [
				'kind' => 'vacation',
				'createdAt' => $event->getCreatedAt()->format(\DateTimeInterface::ATOM),
				'actor' => $event->getActorUid(),
				'actorName' => $name($event->getActorUid()),
				'year' => $entitlement->getYear(),
				'typeId' => $entitlement->getTypeId(),
				'typeLabel' => $labels[$entitlement->getTypeId()] ?? '',
				'figure' => $figure,
				'oldValue' => round($event->getOldValue(), 1),
				'newValue' => round($event->getNewValue(), 1),
				'note' => $isHr ? $event->getNote() : null,
			];
		}

		/** @var array<int, LeaveRequest> $visible */
		$visible = [];
		foreach ($this->requests->findAllForEmployee($uid) as $request) {
			if ($this->permission->canView($viewer, $request) && ($isHr || !in_array($request->getTypeId(), $hrOnly, true))) {
				$visible[(int)$request->getId()] = $request;
			}
		}
		foreach ($this->requestEvents->findForRequestsBetween(array_keys($visible), ...$between) as $event) {
			// The disability flag and what was written while confidential are for HR alone (§5.7, §5.8)
			if (!$isHr && ($event->getEventType() === RequestService::EVENT_DISABILITY || $event->getConfidential())) {
				continue;
			}
			$request = $visible[$event->getRequestId()];
			$entries[] = [
				'kind' => 'request',
				'createdAt' => $event->getCreatedAt()->format(\DateTimeInterface::ATOM),
				'actor' => $event->getActorUid(),
				'actorName' => $name($event->getActorUid()),
				'requestId' => (int)$request->getId(),
				'eventType' => $event->getEventType(),
				'typeLabel' => $labels[$request->getTypeId()] ?? '',
				'sickness' => $sick[$request->getTypeId()] ?? false,
				'startDate' => substr($request->getStartDate(), 0, 10),
				'endDate' => substr($request->getEndDate(), 0, 10),
				// Reasons, notes and comments are for HR alone (§3.7)
				'detail' => $isHr ? ($event->getHrDetail() ?? $event->getDetail()) : $event->getDetail(),
			];
		}

		usort($entries, static fn (array $a, array $b): int => strcmp($b['createdAt'], $a['createdAt']));
		return $entries;
	}
}
