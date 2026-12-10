<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\Holiday;
use OCA\Absence\Db\HolidayChange;
use OCA\Absence\Db\HolidayChangeMapper;
use OCA\Absence\Db\HolidayMapper;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * The public holidays HR maintains by hand (§7.2). A region code is a country
 * (`DE`), a subdivision (`DE-BY`) or `*` for days off everywhere; someone in
 * `DE-BY` gets the `DE-BY`, `DE` and `*` days.
 */
class HolidayService {
	use TTransactional;

	public const EVERYWHERE = '*';
	// Must stay within the column lengths in Version1000Date20260710000000.
	private const MAX_LABEL_LENGTH = 128;
	private const IMPORT_LIMIT = 5000;

	/** @var list<string>|null */
	private ?array $regions = null;

	public function __construct(
		private HolidayMapper $mapper,
		private IDBConnection $db,
		private IL10N $l,
		private ConfigService $config,
		private HolidayChangeMapper $history,
		private ClockService $clock,
		private IEventDispatcher $dispatcher,
	) {
	}

	/**
	 * Lets everyone, or HR only, edit the list.
	 */
	public function setEveryoneCanEdit(bool $everyone, string $actor): void {
		$this->config->setAdminValue(ConfigLexicon::KEY_HOLIDAYS_EVERYONE, $everyone);
		$this->record($everyone ? HolidayChange::EVERYONE_EDITS : HolidayChange::HR_EDITS, [], $actor);
	}

	/**
	 * @return list<array{action: string, actorUid: ?string, at: string, detail: array<string, mixed>}> newest first
	 */
	public function history(int $limit = 200): array {
		return array_map(static fn (HolidayChange $c): array => [
			'action' => $c->getAction(),
			'actorUid' => $c->getActorUid(),
			'at' => $c->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'detail' => json_decode($c->getDetail(), true) ?: [],
		], $this->history->findRecent($limit));
	}

	/**
	 * @return list<Holiday> in date order, recurring ones on their date in that year
	 */
	public function listForYear(int $year, ?string $region = null): array {
		$regions = $region === null ? null : [$this->normalizeRegion($region)];
		return $this->expand($this->mapper->findInRange("$year-01-01", "$year-12-31", $regions), "$year-01-01", "$year-12-31");
	}

	/**
	 * The days off that apply to people with these region codes.
	 *
	 * @param list<string> $codes region codes, invalid ones are ignored
	 * @return list<Holiday> in date order
	 */
	public function forRegions(array $codes, string $from, string $to): array {
		$regions = [self::EVERYWHERE];
		foreach ($codes as $code) {
			try {
				$code = $this->normalizeRegion($code);
			} catch (ValidationException) {
				continue;
			}
			$regions[] = $code;
			$regions[] = explode('-', $code)[0];
		}
		return $this->expand($this->mapper->findInRange($from, $to, array_values(array_unique($regions))), $from, $to);
	}

	/**
	 * The days off of each of these people, by the region code they set (§7.2).
	 * Someone without a code gets the days that apply everywhere.
	 *
	 * @param list<string> $uids
	 * @return array<string, list<array{date: string, label: string}>> uid => days in date order, people without any are left out
	 */
	public function forPeople(array $uids, string $from, string $to): array {
		$codes = $this->config->getRegionCodes();
		$byCode = [];
		$days = [];
		foreach ($uids as $uid) {
			$code = $codes[$uid] ?? '';
			$byCode[$code] ??= array_map(
				static fn (Holiday $h): array => ['date' => $h->getDate(), 'label' => $h->getLabel()],
				$this->forRegions($code === '' ? [] : [$code], $from, $to),
			);
			if ($byCode[$code] !== []) {
				$days[$uid] = $byCode[$code];
			}
		}
		return $days;
	}

	/**
	 * @return list<string> the region codes that have holidays, `*` included
	 */
	public function regions(): array {
		return $this->regions ??= $this->mapper->findRegions();
	}

	/**
	 * A region code is incomplete while it names only a country that has
	 * regional holidays in the list: `DE` once there are `DE-BY` days. People
	 * with no code at all count as incomplete too.
	 */
	public function needsRegion(string $code): bool {
		return $code === '' || ($code !== self::EVERYWHERE && !str_contains($code, '-') && $this->exampleRegion($code) !== null);
	}

	/**
	 * One of the country's regions that has holidays, to show as an example.
	 */
	public function exampleRegion(string $country): ?string {
		foreach ($this->regions() as $region) {
			if (str_starts_with($region, $country . '-')) {
				return $region;
			}
		}
		return null;
	}

	/**
	 * @throws ValidationException
	 */
	public function create(string $date, string $region, string $label, bool $recurring = false, ?string $actor = null): Holiday {
		$holiday = new Holiday();
		$this->fill($holiday, $date, $region, $label, $recurring);
		$holiday->setCreatedBy($actor);
		$holiday = $this->mapper->insert($holiday);
		$this->record(HolidayChange::ADDED, $this->describe($holiday), $actor);
		return $holiday;
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function update(int $id, string $date, string $region, string $label, bool $recurring = false, ?string $actor = null): Holiday {
		$holiday = $this->find($id);
		$before = $this->describe($holiday);
		$this->fill($holiday, $date, $region, $label, $recurring);
		$holiday->setUpdatedBy($actor);
		$holiday = $this->mapper->update($holiday);
		$this->record(HolidayChange::CHANGED, ['before' => $before, 'after' => $this->describe($holiday)], $actor);
		return $holiday;
	}

	/**
	 * @throws NotFoundException
	 */
	public function delete(int $id, ?string $actor = null): Holiday {
		$holiday = $this->mapper->delete($this->find($id));
		$this->record(HolidayChange::DELETED, $this->describe($holiday), $actor);
		return $holiday;
	}

	/**
	 * Checks a JSON list of `{date, region, label, recurring?}` without writing.
	 * Days already in the list (same region and date) are skipped.
	 *
	 * @return array{new: list<array{date: string, region: string, label: string, recurring: bool}>, existing: int}
	 * @throws ValidationException naming every invalid entry, nothing is imported then
	 */
	public function plan(string $json): array {
		if (strlen($json) > EmployeeJsonService::SIZE_LIMIT) {
			throw new ValidationException($this->l->t('The list is too large: at most %d MB', [EmployeeJsonService::SIZE_LIMIT / 1024 / 1024]));
		}
		try {
			$entries = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new ValidationException($this->l->t('This is not valid JSON: %s', [$e->getMessage()]));
		}
		if (!is_array($entries) || !array_is_list($entries)) {
			throw new ValidationException($this->l->t('Expected a list of public holidays, like [{"date": "2027-01-01", "region": "DE", "label": "New Year"}]'));
		}
		if (count($entries) > self::IMPORT_LIMIT) {
			throw new ValidationException($this->l->t('At most %d public holidays per import', [self::IMPORT_LIMIT]));
		}

		$new = [];
		$errors = [];
		$existing = 0;
		$seen = [];
		foreach ($entries as $i => $entry) {
			try {
				if (!is_array($entry)) {
					throw new ValidationException($this->l->t('not an object'));
				}
				$holiday = new Holiday();
				$this->fill(
					$holiday,
					is_string($entry['date'] ?? null) ? $entry['date'] : '',
					is_string($entry['region'] ?? null) ? $entry['region'] : '',
					is_string($entry['label'] ?? null) ? $entry['label'] : '',
					($entry['recurring'] ?? false) === true,
					checkDuplicate: false,
				);
			} catch (ValidationException $e) {
				$errors[] = $this->l->t('Entry %1$d: %2$s', [$i + 1, $e->getMessage()]);
				continue;
			}
			$key = $holiday->getRegion() . '/' . $holiday->getDate();
			if (isset($seen[$key]) || $this->mapper->findByRegionAndDate($holiday->getRegion(), $holiday->getDate()) !== []) {
				$existing++;
				continue;
			}
			$seen[$key] = true;
			$new[] = ['date' => $holiday->getDate(), 'region' => $holiday->getRegion(), 'label' => $holiday->getLabel(), 'recurring' => $holiday->getRecurring()];
		}
		if ($errors !== []) {
			throw new ValidationException(implode("\n", array_slice($errors, 0, 20)));
		}
		return ['new' => $new, 'existing' => $existing];
	}

	/**
	 * @return array{new: list<array{date: string, region: string, label: string, recurring: bool}>, existing: int}
	 * @throws ValidationException
	 */
	public function import(string $json, ?string $actor = null): array {
		$plan = $this->plan($json);
		$this->atomic(function () use ($plan, $actor): void {
			foreach ($plan['new'] as $entry) {
				$holiday = new Holiday();
				$holiday->setDate($entry['date']);
				$holiday->setRegion($entry['region']);
				$holiday->setLabel($entry['label']);
				$holiday->setRecurring($entry['recurring']);
				$holiday->setCreatedBy($actor);
				$this->mapper->insert($holiday);
			}
		}, $this->db);
		if ($plan['new'] !== []) {
			$this->record(HolidayChange::IMPORTED, ['count' => count($plan['new'])], $actor);
		}
		return $plan;
	}

	/**
	 * The import format, so a list can move between instances or years.
	 *
	 * @return list<array{date: string, region: string, label: string, recurring: bool}>
	 */
	public function export(?int $year = null, ?string $region = null): array {
		$regions = $region === null ? null : [$this->normalizeRegion($region)];
		$holidays = $year === null
			? $this->mapper->findInRange('0001-01-01', '9999-12-31', $regions)
			: $this->mapper->findInRange("$year-01-01", "$year-12-31", $regions);
		return array_map(static fn (Holiday $h): array => [
			'date' => $h->getDate(),
			'region' => $h->getRegion(),
			'label' => $h->getLabel(),
			'recurring' => $h->getRecurring(),
		], $holidays);
	}

	/**
	 * `de-by` and `DE_BY` become `DE-BY`.
	 *
	 * @throws ValidationException
	 */
	public function normalizeRegion(string $region): string {
		$region = str_replace('_', '-', strtoupper(trim($region)));
		if ($region !== self::EVERYWHERE && preg_match('/^[A-Z]{2}(-[A-Z0-9]{1,3})?$/', $region) !== 1) {
			throw new ValidationException($this->l->t('"%s" is not a region code: use a country like DE, a region like DE-BY, or * for everywhere', [$region]));
		}
		return $region;
	}

	/**
	 * @return array{label: string, date: string, region: string, recurring: bool}
	 */
	private function describe(Holiday $holiday): array {
		return ['label' => $holiday->getLabel(), 'date' => $holiday->getDate(), 'region' => $holiday->getRegion(), 'recurring' => $holiday->getRecurring()];
	}

	/**
	 * Keeps the history of the list, and tells the admin audit log when it is
	 * enabled. Changes from occ have no actor.
	 *
	 * @param array<string, mixed> $detail
	 */
	private function record(string $action, array $detail, ?string $actor): void {
		$this->regions = null;
		$change = new HolidayChange();
		$change->setAction($action);
		$change->setActorUid($actor);
		$change->setDetail(json_encode($detail, JSON_THROW_ON_ERROR));
		$change->setCreatedAt($this->clock->now());
		$this->history->insert($change);

		$by = $actor ?? 'occ';
		[$operation, $message, $parameters] = match ($action) {
			HolidayChange::ADDED => [Operation::HolidayAdded, 'Public holiday "%s" added for %s on %s by %s', ['label' => (string)$detail['label'], 'region' => (string)$detail['region'], 'date' => (string)$detail['date'], 'actor' => $by]],
			HolidayChange::CHANGED => [Operation::HolidayUpdated, 'Public holiday "%s" for %s on %s changed to "%s" for %s on %s by %s', [
				'oldLabel' => (string)$detail['before']['label'], 'oldRegion' => (string)$detail['before']['region'], 'oldDate' => (string)$detail['before']['date'],
				'label' => (string)$detail['after']['label'], 'region' => (string)$detail['after']['region'], 'date' => (string)$detail['after']['date'], 'actor' => $by,
			]],
			HolidayChange::DELETED => [Operation::HolidayDeleted, 'Public holiday "%s" for %s on %s deleted by %s', ['label' => (string)$detail['label'], 'region' => (string)$detail['region'], 'date' => (string)$detail['date'], 'actor' => $by]],
			HolidayChange::IMPORTED => [Operation::HolidaysImported, '%s public holidays imported by %s', ['count' => (int)$detail['count'], 'actor' => $by]],
			HolidayChange::EVERYONE_EDITS => [Operation::HolidayEditorsUpdated, 'Everyone may edit public holidays, set by %s', ['actor' => $by]],
			default => [Operation::HolidayEditorsUpdated, 'Only HR may edit public holidays, set by %s', ['actor' => $by]],
		};
		$this->dispatcher->dispatchTyped($operation->event($message, $parameters));
	}

	/**
	 * @throws NotFoundException
	 */
	private function find(int $id): Holiday {
		try {
			return $this->mapper->find($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException($this->l->t('Public holiday not found'));
		}
	}

	/**
	 * @throws ValidationException
	 */
	private function fill(Holiday $holiday, string $date, string $region, string $label, bool $recurring, bool $checkDuplicate = true): void {
		$parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
		if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
			throw new ValidationException($this->l->t('"%s" is not a date like 2027-01-01', [$date]));
		}
		$label = trim($label);
		if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
			throw new ValidationException($this->l->t('The name must have between 1 and %d characters', [self::MAX_LABEL_LENGTH]));
		}
		$region = $this->normalizeRegion($region);
		if ($checkDuplicate) {
			foreach ($this->mapper->findByRegionAndDate($region, $date) as $other) {
				if ($other->getId() !== $holiday->getId()) {
					throw new ValidationException($this->l->t('%1$s already has a public holiday on %2$s', [$region, $date]));
				}
			}
		}
		$holiday->setDate($date);
		$holiday->setRegion($region);
		$holiday->setLabel($label);
		$holiday->setRecurring($recurring);
	}

	/**
	 * Recurring holidays land on their day and month in every year of the range,
	 * from their own year on. 29 February only exists in leap years.
	 *
	 * @param list<Holiday> $holidays
	 * @return list<Holiday>
	 */
	private function expand(array $holidays, string $from, string $to): array {
		$days = [];
		foreach ($holidays as $holiday) {
			if (!$holiday->getRecurring()) {
				$days[] = $holiday;
				continue;
			}
			$monthDay = substr($holiday->getDate(), 5);
			$first = max((int)substr($holiday->getDate(), 0, 4), (int)substr($from, 0, 4));
			for ($year = $first; $year <= (int)substr($to, 0, 4); $year++) {
				$date = sprintf('%04d-%s', $year, $monthDay);
				if (!checkdate((int)substr($monthDay, 0, 2), (int)substr($monthDay, 3, 2), $year) || $date < $from || $date > $to) {
					continue;
				}
				$occurrence = clone $holiday;
				$occurrence->setDate($date);
				$days[] = $occurrence;
			}
		}
		usort($days, static fn (Holiday $a, Holiday $b): int => [$a->getDate(), $a->getRegion()] <=> [$b->getDate(), $b->getRegion()]);
		return $days;
	}
}
