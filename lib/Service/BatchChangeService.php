<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Exception\ValidationException;
use OCP\IL10N;

/**
 * The same changes for many employees at once (§6.5a): the people HR picked or
 * pasted, and the changes to make to each of them. The changes become the
 * employee list entries of these people with the changes written in, and go
 * through {@see EmployeeJsonService}: the same checks, review fingerprint,
 * history and audit log as an edited list.
 *
 * @psalm-import-type Plan from EmployeeJsonService
 * @psalm-import-type Entry from EmployeeJsonService
 * @psalm-type Changes = array{allowance?: array{year: int, days: float}, adjustment?: array{year: int, days: float, note: string, proRata: bool}, region?: string, carryOver?: array{policy: string, cap?: ?float, expiry?: string}}
 * @psalm-type MatchCandidate = array{uid: string, displayName: string, score: float}
 * @psalm-type NameMatch = array{line: string, status: 'exact'|'close'|'ambiguous'|'missing', candidates: list<MatchCandidate>}
 */
class BatchChangeService {
	public const PEOPLE_LIMIT = 1000;
	public const LINES_LIMIT = 2000;
	private const CANDIDATES = 5;
	/** Scores this close to the best are as likely, so HR picks */
	private const TIE = 0.03;

	public function __construct(
		private EmployeeJsonService $json,
		private EmployeeDirectory $directory,
		private EmployeeService $employees,
		private IL10N $l,
	) {
	}

	/**
	 * Who each pasted line names: a user ID, an e-mail address or a name.
	 * Exact for the account itself or the same words as its name in any order;
	 * close when one employee's name fits clearly best ({@see NameMatcher});
	 * ambiguous when several fit about as well, or share the name; missing when
	 * nobody fits. Blank lines are left out.
	 *
	 * @param list<string> $lines
	 * @return list<NameMatch>
	 */
	public function match(array $lines): array {
		if (count($lines) > self::LINES_LIMIT) {
			throw new ValidationException($this->l->t('At most %d names at once', [self::LINES_LIMIT]));
		}
		$names = $this->directory->activeDisplayNames();
		$words = array_map(NameMatcher::words(...), $names);
		$matches = [];
		foreach ($lines as $line) {
			$line = trim($line);
			if ($line === '') {
				continue;
			}
			$uid = $this->directory->resolveUser($line);
			if ($uid !== null && isset($names[$uid])) {
				$matches[] = ['line' => $line, 'status' => 'exact', 'candidates' => [['uid' => $uid, 'displayName' => $names[$uid], 'score' => 1.0]]];
				continue;
			}
			$matches[] = ['line' => $line, ...$this->matchName(NameMatcher::words($line), $names, $words)];
		}
		return $matches;
	}

	/**
	 * @param list<string> $line the words of the line
	 * @param array<string, string> $names display names by uid
	 * @param array<string, list<string>> $words their words by uid
	 * @return array{status: 'exact'|'close'|'ambiguous'|'missing', candidates: list<MatchCandidate>}
	 */
	private function matchName(array $line, array $names, array $words): array {
		$exact = [];
		$scores = [];
		foreach ($words as $uid => $nameWords) {
			$uid = (string)$uid;
			if (NameMatcher::isExact($line, $nameWords)) {
				$exact[] = $uid;
			}
			$score = NameMatcher::score($line, $nameWords);
			if ($score !== null) {
				$scores[$uid] = $score;
			}
		}
		// how well the line fits each person, from 0 to 1: 1 for the same words
		$person = static fn (string $uid): array => ['uid' => $uid, 'displayName' => $names[$uid], 'score' => round($scores[$uid] ?? 1.0, 2)];
		if ($exact !== []) {
			usort($exact, static fn (string $a, string $b): int => strcasecmp($names[$a], $names[$b]));
			return ['status' => count($exact) === 1 ? 'exact' : 'ambiguous', 'candidates' => array_map($person, array_slice($exact, 0, self::CANDIDATES))];
		}
		if ($scores === []) {
			return ['status' => 'missing', 'candidates' => []];
		}
		arsort($scores);
		$best = reset($scores);
		$contenders = array_keys(array_filter($scores, static fn (float $score): bool => $score >= $best - self::TIE));
		return [
			'status' => count($contenders) === 1 ? 'close' : 'ambiguous',
			'candidates' => array_map($person, array_slice(array_map('strval', $contenders), 0, self::CANDIDATES)),
		];
	}

	/**
	 * What the changes would do to each of these people, without writing anything.
	 *
	 * @param list<string> $uids
	 * @param array<array-key, mixed> $changes
	 * @return Plan
	 */
	public function plan(array $uids, array $changes, ?string $actor): array {
		return $this->json->plan($this->entries($uids, $changes), $actor);
	}

	/**
	 * Makes the changes, all of them or none, as long as nothing changed for
	 * these people since the review.
	 *
	 * @param list<string> $uids
	 * @param array<array-key, mixed> $changes
	 * @param string $reviewed the fingerprint of the review, from {@see plan()}
	 * @return Plan
	 */
	public function apply(array $uids, array $changes, ?string $actor, string $reviewed): array {
		return $this->json->import($this->entries($uids, $changes), $actor, $reviewed);
	}

	/**
	 * The employee list of these people with the changes written in.
	 *
	 * @param list<string> $uids
	 * @param array<array-key, mixed> $changes
	 */
	private function entries(array $uids, array $changes): string {
		$uids = array_values(array_unique($uids));
		if ($uids === []) {
			throw new ValidationException($this->l->t('Pick at least one person'));
		}
		if (count($uids) > self::PEOPLE_LIMIT) {
			throw new ValidationException($this->l->t('At most %d people at once', [self::PEOPLE_LIMIT]));
		}
		$changes = $this->readChanges($changes);
		$current = [];
		foreach ($this->json->export() as $entry) {
			$current[$entry['user']] = $entry;
		}
		$entries = [];
		foreach ($uids as $uid) {
			$entry = $current[$uid] ?? null;
			if ($entry === null) {
				throw new ValidationException($this->l->t('%s is not an employee', [$uid]));
			}
			$entries[] = $this->applyTo($entry, $changes);
		}
		return json_encode($entries, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param Entry $entry
	 * @param Changes $changes
	 * @return array<string, mixed>
	 */
	private function applyTo(array $entry, array $changes): array {
		if (isset($changes['region'])) {
			$entry['region'] = $changes['region'];
		}
		if (array_key_exists('carryOver', $changes)) {
			$entry['carryOver'] = $changes['carryOver']['policy'] === 'company' ? null : $changes['carryOver'];
		}
		// Years the changes leave alone are left out of the entry, and so kept as they are
		$entry['vacation'] = isset($changes['allowance']) ? [$changes['allowance']['year'] => $changes['allowance']['days']] : [];
		$adjustment = [];
		if (isset($changes['adjustment'])) {
			['year' => $year, 'days' => $days, 'note' => $note, 'proRata' => $proRata] = $changes['adjustment'];
			if ($proRata) {
				$days = self::proRataDays($days, ProRataService::share($year, $this->employees->getContract($entry['user'])));
			}
			// Nothing to add for somebody not employed that year
			if ($days !== 0.0) {
				$adjustment[$year] = ['days' => ($entry['adjustment'][$year]['days'] ?? 0.0) + $days, 'note' => $note];
			}
		}
		$entry['adjustment'] = $adjustment;
		if (!array_key_exists('carryOver', $changes)) {
			unset($entry['carryOver']);
		}
		return $entry;
	}

	/**
	 * $days times someone's share of the year ({@see ProRataService::share()}),
	 * rounded up to a whole day like a pro-rata allowance (§6.6), towards zero
	 * for a cut.
	 */
	public static function proRataDays(float $days, float $share): float {
		// rounded first, so that 1 does not become 2 over a float's last digit
		$exact = round($days * $share, 6);
		return $exact < 0 ? -floor(-$exact) : ceil($exact) + 0.0;
	}

	/**
	 * @param array<array-key, mixed> $changes
	 * @return Changes
	 * @throws ValidationException
	 */
	private function readChanges(array $changes): array {
		$read = [];
		if (isset($changes['allowance'])) {
			$allowance = $changes['allowance'];
			if (!is_array($allowance) || !is_int($allowance['year'] ?? null) || !is_numeric($allowance['days'] ?? null)) {
				throw new ValidationException($this->l->t('The yearly allowance needs a year and days'));
			}
			$read['allowance'] = ['year' => $allowance['year'], 'days' => (float)$allowance['days']];
		}
		if (isset($changes['adjustment'])) {
			$adjustment = $changes['adjustment'];
			if (!is_array($adjustment) || !is_int($adjustment['year'] ?? null) || !is_numeric($adjustment['days'] ?? null)) {
				throw new ValidationException($this->l->t('The adjustment needs a year and days'));
			}
			$note = $adjustment['note'] ?? '';
			if (!is_string($note) || trim($note) === '') {
				throw new ValidationException($this->l->t('The adjustment needs a note saying why'));
			}
			if ((float)$adjustment['days'] === 0.0) {
				throw new ValidationException($this->l->t('The adjustment needs days to add or remove'));
			}
			$read['adjustment'] = ['year' => $adjustment['year'], 'days' => (float)$adjustment['days'], 'note' => trim($note), 'proRata' => ($adjustment['proRata'] ?? false) === true];
		}
		if (isset($changes['region'])) {
			if (!is_string($changes['region']) || trim($changes['region']) === '') {
				throw new ValidationException($this->l->t('Pick a region'));
			}
			$read['region'] = trim($changes['region']);
		}
		if (isset($changes['carryOver'])) {
			$rule = $changes['carryOver'];
			if (!is_array($rule) || !is_string($rule['policy'] ?? null)) {
				throw new ValidationException($this->l->t('Pick a carry-over rule'));
			}
			/** @var array{policy: string, cap?: ?float, expiry?: string} $rule */
			$read['carryOver'] = $rule;
		}
		if ($read === []) {
			throw new ValidationException($this->l->t('Pick at least one change'));
		}
		return $read;
	}
}
