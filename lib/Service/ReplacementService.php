<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Who covers for an absence (§5.1): one colleague for all of it, or two who
 * hand over on a given day. The first covers from the first day of the leave
 * to the day before the handover, the second from the handover to the end.
 *
 * @psalm-import-type AbsenceReplacement from ResponseDefinitions
 */
class ReplacementService {
	public function __construct(
		private ReplacementMapper $mapper,
		private EmployeeDirectory $employees,
		private IUserManager $userManager,
		private IL10N $l,
	) {
	}

	/**
	 * Who covers the leave and when, checked.
	 *
	 * @param ?string $first who covers from the first day, '' or null for nobody
	 * @param ?string $second who takes over on the handover day, '' or null for nobody
	 * @param ?string $handover 'YYYY-MM-DD', the first day of the second
	 * @param bool $required whether nobody covering is an error for a type that
	 *                       demands a replacement. True on the self-service paths;
	 *                       false when HR records or corrects somebody else's absence.
	 * @return list<Replacement> not saved yet, in the order they cover
	 * @throws ValidationException
	 */
	public function plan(string $employeeUid, LeaveType $type, string $start, string $end, ?string $first, ?string $second = null, ?string $handover = null, bool $required = true): array {
		$first = $this->resolve($employeeUid, $first);
		$second = $this->resolve($employeeUid, $second);
		if ($first === null) {
			if ($second !== null) {
				throw new ValidationException($this->l->t('Choose who covers first before adding a second replacement.'));
			}
			// The mandatory-replacement rule is about somebody applying for their own
			// leave: they know who can cover and are asked to arrange it before going.
			// HR recording or correcting an absence for somebody else is stating a fact,
			// often after the event, and cannot be expected to nominate cover on their
			// behalf, so there the field is offered but never demanded.
			if ($required && $type->getRequiresReplacement()) {
				throw new ValidationException($this->l->t('Please choose a replacement for this leave.'));
			}
			return [];
		}
		if ($second === null) {
			return [Replacement::covering($first, $start, $end)];
		}
		if ($second === $first) {
			throw new ValidationException($this->l->t('Choose two different people to cover.'));
		}
		$handover = trim((string)$handover);
		$day = \DateTimeImmutable::createFromFormat('!Y-m-d', $handover);
		if ($handover === '' || $day === false || $day->format('Y-m-d') !== $handover) {
			throw new ValidationException($this->l->t('Choose the day the second replacement takes over.'));
		}
		if ($handover <= $start || $handover > $end) {
			throw new ValidationException($this->l->t('The second replacement takes over after the first day of the leave and no later than its last day.'));
		}
		return [
			Replacement::covering($first, $start, $day->modify('-1 day')->format('Y-m-d')),
			Replacement::covering($second, $handover, $end),
		];
	}

	/**
	 * Who covers after an edit: what the edit sends, the rest as the request has it.
	 *
	 * @param list<Replacement> $current
	 * @param array<string,mixed> $data
	 * @return array{0: ?string, 1: ?string, 2: ?string} first, second, handover
	 */
	public static function wanted(array $current, array $data): array {
		return [
			isset($data['replacementUid']) ? (string)$data['replacementUid'] : ($current[0] ?? null)?->getReplacementUid(),
			isset($data['secondReplacementUid']) ? (string)$data['secondReplacementUid'] : ($current[1] ?? null)?->getReplacementUid(),
			isset($data['handoverDate']) ? (string)$data['handoverDate'] : ($current[1] ?? null)?->getFirstDay(),
		];
	}

	/**
	 * Whether an edit says who covers.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function inEdit(array $data): bool {
		return isset($data['replacementUid']) || isset($data['secondReplacementUid']) || isset($data['handoverDate']);
	}

	/**
	 * @return list<Replacement> in the order they cover
	 */
	public function forRequest(int $requestId): array {
		return $this->mapper->findForRequests([$requestId])[$requestId] ?? [];
	}

	/**
	 * @param list<int> $requestIds
	 * @return array<int, list<Replacement>> by request id
	 */
	public function forRequests(array $requestIds): array {
		return $requestIds === [] ? [] : $this->mapper->findForRequests($requestIds);
	}

	/**
	 * @param list<Replacement> $replacements from {@see plan()}
	 */
	public function save(int $requestId, array $replacements): void {
		$this->mapper->replaceForRequest($requestId, $replacements);
	}

	/**
	 * The one covering on a day: the first before the leave starts, the last after it.
	 *
	 * @param list<Replacement> $replacements in the order they cover
	 * @param string $day 'YYYY-MM-DD'
	 */
	public static function coveringOn(array $replacements, string $day): ?Replacement {
		foreach ($replacements as $replacement) {
			if ($day <= $replacement->getLastDay()) {
				return $replacement;
			}
		}
		return $replacements === [] ? null : $replacements[array_key_last($replacements)];
	}

	/**
	 * @param list<Replacement> $replacements
	 * @return list<AbsenceReplacement>
	 */
	public function serialize(array $replacements): array {
		return array_map(fn (Replacement $replacement): array => [
			'uid' => $replacement->getReplacementUid(),
			'displayName' => $this->userManager->getDisplayName($replacement->getReplacementUid()) ?? $this->l->t('Deleted account'),
			'firstDay' => $replacement->getFirstDay(),
			'lastDay' => $replacement->getLastDay(),
		], $replacements);
	}

	/**
	 * Validates a colleague named to cover. Returns the canonical uid, or null
	 * when nobody was named.
	 *
	 * @throws ValidationException
	 */
	private function resolve(string $employeeUid, ?string $uid): ?string {
		$uid = $uid !== null ? trim($uid) : '';
		if ($uid === '') {
			return null;
		}
		// Validated whether or not the type demands a replacement. Only the *demand*
		// is conditional; who may be named is not, and skipping these when the type
		// happened not to require one let a guest, or the employee themselves, be
		// recorded as covering.
		$uid = $this->employees->canonicalUid($uid);
		if ($uid === $employeeUid) {
			throw new ValidationException($this->l->t('You cannot be your own replacement.'));
		}
		// Also rejects guests and disabled accounts: cover during an absence is a colleague's duty (§2.2).
		if ($uid === null || !$this->employees->isActive($uid)) {
			throw new ValidationException($this->l->t('The chosen replacement is not a valid user.'));
		}
		return $uid;
	}
}
