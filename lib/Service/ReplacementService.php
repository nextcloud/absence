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
 * Who covers for an absence (§5.1): one colleague for all of it, or several
 * who take over from one another on the days given.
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
	 * Who covers the leave and when, checked. Each takes over on their first day,
	 * the first on the first day of the leave, and covers until the next one does.
	 *
	 * @param list<array{uid: string, firstDay: ?string}> $wanted in the order they cover, from {@see wanted()}
	 * @param bool $required whether nobody covering is an error for a type that
	 *                       demands a replacement. True on the self-service paths;
	 *                       false when HR records or corrects somebody else's absence.
	 * @return list<Replacement> not saved yet, in the order they cover
	 * @throws ValidationException
	 */
	public function plan(string $employeeUid, LeaveType $type, string $start, string $end, array $wanted, bool $required = true): array {
		$uids = [];
		foreach ($wanted as $row) {
			$uid = $this->resolve($employeeUid, $row['uid']);
			if ($uid === null && count($wanted) > 1) {
				throw new ValidationException($this->l->t('Choose a person for each replacement.'));
			}
			if ($uid !== null) {
				$uids[] = $uid;
			}
		}
		if ($uids === []) {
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
		$firstDays = [$start];
		foreach (array_slice($wanted, 1) as $index => $row) {
			$day = trim((string)$row['firstDay']);
			$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
			if ($date === false || $date->format('Y-m-d') !== $day) {
				throw new ValidationException($this->l->t('Choose the day each replacement takes over.'));
			}
			if ($day <= $firstDays[$index] || $day > $end) {
				throw new ValidationException($this->l->t('Each replacement takes over after the one before, and no later than the last day of the leave.'));
			}
			if ($uids[$index + 1] === $uids[$index]) {
				throw new ValidationException($this->l->t('Two replacements in a row are two different people.'));
			}
			$firstDays[] = $day;
		}
		$replacements = [];
		foreach ($uids as $index => $uid) {
			$lastDay = isset($firstDays[$index + 1])
				? (new \DateTimeImmutable($firstDays[$index + 1]))->modify('-1 day')->format('Y-m-d')
				: $end;
			$replacements[] = Replacement::covering($uid, $firstDays[$index], $lastDay);
		}
		return $replacements;
	}

	/**
	 * Who covers after a create or an edit: the `replacements` list sent, else
	 * the `replacementUid` sent as the only one ('' for nobody), else who covers
	 * the request now.
	 *
	 * @param list<Replacement> $current
	 * @param array<string,mixed> $data
	 * @return list<array{uid: string, firstDay: ?string}>
	 * @throws ValidationException
	 */
	public function wanted(array $current, array $data): array {
		if (isset($data['replacements'])) {
			if (!is_array($data['replacements'])) {
				throw new ValidationException($this->l->t('Choose a person for each replacement.'));
			}
			$wanted = [];
			foreach (array_values($data['replacements']) as $row) {
				if (!is_array($row) || !is_string($row['uid'] ?? null) || !is_string($row['firstDay'] ?? '')) {
					throw new ValidationException($this->l->t('Choose a person for each replacement.'));
				}
				$wanted[] = ['uid' => $row['uid'], 'firstDay' => $row['firstDay'] ?? null];
			}
			return $wanted;
		}
		if (isset($data['replacementUid'])) {
			$uid = (string)$data['replacementUid'];
			return $uid === '' ? [] : [['uid' => $uid, 'firstDay' => null]];
		}
		return array_map(static fn (Replacement $replacement): array => ['uid' => $replacement->getReplacementUid(), 'firstDay' => $replacement->getFirstDay()], $current);
	}

	/**
	 * Whether an edit says who covers.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function inEdit(array $data): bool {
		return isset($data['replacementUid']) || isset($data['replacements']);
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
	 * The replacements that cover days from $first to $last, trimmed to them: for
	 * what is left of a leave once sick leave took some of its days (§5.6).
	 *
	 * @param list<Replacement> $replacements in the order they cover
	 * @return list<Replacement> new rows, for {@see save()}
	 */
	public static function within(array $replacements, string $first, string $last): array {
		$kept = [];
		foreach ($replacements as $replacement) {
			if ($replacement->getLastDay() >= $first && $replacement->getFirstDay() <= $last) {
				$kept[] = Replacement::covering($replacement->getReplacementUid(), max($replacement->getFirstDay(), $first), min($replacement->getLastDay(), $last));
			}
		}
		return $kept;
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
