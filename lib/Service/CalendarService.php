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
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\ReplacementMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use Sabre\VObject\Component\VCalendar;

/**
 * Leave in force in Nextcloud Calendar (spec §10). Nothing is stored: the DAV
 * calendars build their events from the requests on every read, the personal
 * calendar ({@see \OCA\Absence\DAV\PersonalCalendar}) with
 * {@see personalEvents()} and the team calendar each employee and HR member gets
 * in their own calendar home ({@see \OCA\Absence\DAV\TeamCalendar}) with
 * {@see teamEvents()}.
 */
class CalendarService {
	/** The weekdays someone can be marked as not working on: a weekend off is no news */
	private const WORKWEEK = [1, 2, 3, 4, 5];
	private const BYDAY = [1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR'];

	public function __construct(
		private ConfigService $config,
		private LeaveVisibility $visibility,
		private LeaveRequestMapper $requestMapper,
		private LeaveTypeMapper $leaveTypeMapper,
		private IUserManager $userManager,
		private IFactory $l10nFactory,
		private PermissionService $permission,
		private EmployeeDirectory $employees,
		private ClockService $clock,
		private EmployeeService $contracts,
		private ReplacementMapper $replacements,
	) {
	}

	/**
	 * Whether the employee gets a personal Absence calendar: while it is switched
	 * on and they have leave in force.
	 */
	public function hasPersonalCalendar(string $uid): bool {
		return $this->config->isCalDavPersonalEnabled()
			&& $this->requestMapper->findInForceForEmployee($uid, 1) !== [];
	}

	/**
	 * Display name of the personal calendar, in the employee's language.
	 */
	public function personalCalendarName(string $uid): string {
		return $this->personalL10n($uid)->t('My absences');
	}

	/**
	 * The events of the employee's personal calendar, one all-day event per
	 * leave in force, by object name.
	 *
	 * @return array<string, array{ics: string, lastModified: int|null}>
	 */
	public function personalEvents(string $uid): array {
		if (!$this->config->isCalDavPersonalEnabled()) {
			return [];
		}
		$events = [];
		$requests = $this->requestMapper->findInForceForEmployee($uid);
		$replacements = $this->replacements->findForRequests(array_map(static fn (LeaveRequest $request): int => (int)$request->getId(), $requests));
		$l = $this->personalL10n($uid);
		foreach ($requests as $request) {
			$eventUid = 'absence-' . $request->getId();
			$description = $this->describeReplacements($replacements[(int)$request->getId()] ?? [], $l);
			$events[$eventUid . '.ics'] = [
				'ics' => $this->buildIcs($request, $eventUid, $this->personalTitle($request), 'OPAQUE', $description),
				'lastModified' => $request->getUpdatedAt()?->getTimestamp(),
			];
		}
		return $events;
	}

	/**
	 * Whether the account gets the team calendar: employees and HR, while it is
	 * switched on and the app is set up.
	 */
	public function hasTeamCalendar(string $uid): bool {
		return $this->config->isCalDavSharedEnabled()
			&& $this->config->isConfigured()
			&& $this->permission->isEmployeeOrHr($uid);
	}

	/**
	 * Display name of the team calendar, in the viewer's language.
	 */
	public function teamCalendarName(string $uid): string {
		return $this->personalL10n($uid)->t('Team absences');
	}

	/**
	 * The events of the viewer's team calendar, by object name: one all-day
	 * event per leave in force of an employee that overlaps the previous, the
	 * current or the next year, and a weekly one for the weekdays someone does
	 * not work. They are transparent, so they never make the viewer busy.
	 * Leave reads "Name · Vacation", "Name · Sick" or "Name · Absent"
	 * ({@see LeaveVisibility}) for every viewer: the calendar is shared and
	 * synced as a whole.
	 *
	 * @return array<string, array{ics: string, lastModified: int|null}>
	 */
	public function teamEvents(string $uid): array {
		if (!$this->hasTeamCalendar($uid)) {
			return [];
		}
		$year = $this->clock->serverYear();
		$requests = $this->requestMapper->findInForceBetween(($year - 1) . '-01-01', ($year + 1) . '-12-31');
		$names = $this->employees->activeDisplayNames();
		$l = $this->personalL10n($uid);
		$shownAs = $this->visibility->shownAsAll($requests);
		$events = $this->daysOffEvents($names, ($year - 1) . '-01-01', ($year + 1) . '-12-31', $l);
		$replacements = $this->replacements->findForRequests(array_map(static fn (LeaveRequest $request): int => (int)$request->getId(), $requests));
		foreach ($requests as $request) {
			$name = $names[$request->getEmployeeUid()] ?? null;
			if ($name === null) {
				continue;
			}
			$eventUid = 'absence-team-' . $request->getId();
			$description = $this->describeReplacements($replacements[(int)$request->getId()] ?? [], $l);
			$events[$eventUid . '.ics'] = [
				'ics' => $this->buildIcs($request, $eventUid, $name . ' · ' . LeaveVisibility::label($shownAs[(int)$request->getId()], $l), 'TRANSPARENT', $description),
				'lastModified' => $request->getUpdatedAt()?->getTimestamp(),
			];
		}
		return $events;
	}

	/**
	 * "Name · Non-working day" on the weekdays, Monday to Friday, a contract period
	 * leaves out, repeating weekly from the period's first day to the day before
	 * the next one, within the window. Not bounded by the contract end: that date
	 * stays with the person, their manager and HR (§6.4).
	 *
	 * @param array<string, string> $names the active employees, uid => display name
	 * @return array<string, array{ics: string, lastModified: int|null}>
	 */
	private function daysOffEvents(array $names, string $windowStart, string $windowEnd, \OCP\IL10N $l): array {
		$uids = array_map('strval', array_keys($names));
		$this->contracts->preload($uids);
		$events = [];
		foreach ($uids as $uid) {
			$periods = $this->contracts->getContract($uid)['periods'];
			foreach ($periods as $i => $period) {
				$off = array_values(array_diff(self::WORKWEEK, $period['weekdays']));
				$first = max($period['from'], $windowStart);
				$last = isset($periods[$i + 1])
					? min((new \DateTimeImmutable($periods[$i + 1]['from']))->modify('-1 day')->format('Y-m-d'), $windowEnd)
					: $windowEnd;
				if ($off === []) {
					continue;
				}
				$start = new \DateTimeImmutable($first);
				while (!in_array((int)$start->format('N'), $off, true)) {
					$start = $start->modify('+1 day');
				}
				if ($start->format('Y-m-d') > $last) {
					continue;
				}
				$eventUid = 'absence-off-' . md5($uid . '/' . $period['from']);
				$vcalendar = new VCalendar();
				$vevent = $vcalendar->add('VEVENT', [
					'UID' => $eventUid,
					'SUMMARY' => $names[$uid] . ' · ' . $l->t('Non-working day'),
					'TRANSP' => 'TRANSPARENT',
					// Stable, so the ETag only changes with the period
					'DTSTAMP' => new \DateTimeImmutable($period['from'], new \DateTimeZone('UTC')),
				]);
				$vevent->add('DTSTART', $start, ['VALUE' => 'DATE']);
				$vevent->add('DTEND', $start->modify('+1 day'), ['VALUE' => 'DATE']);
				$vevent->add('RRULE', 'FREQ=WEEKLY;BYDAY=' . implode(',', array_map(static fn (int $day): string => self::BYDAY[$day], $off)) . ';UNTIL=' . str_replace('-', '', $last));
				$events[$eventUid . '.ics'] = ['ics' => $vcalendar->serialize(), 'lastModified' => null];
			}
		}
		return $events;
	}

	/**
	 * @param 'OPAQUE'|'TRANSPARENT' $transp whether the event makes its calendar's owner busy
	 */
	/**
	 * Who covers, for the event's description: "Replacement: Kim", or one line
	 * per replacement with the days they cover. Null when nobody does.
	 *
	 * @param list<Replacement> $replacements in the order they cover
	 */
	private function describeReplacements(array $replacements, \OCP\IL10N $l): ?string {
		$name = fn (Replacement $replacement): string => $this->userManager->getDisplayName($replacement->getReplacementUid()) ?? $replacement->getReplacementUid();
		if (count($replacements) === 1) {
			return $l->t('Replacement: %s', [$name($replacements[0])]);
		}
		if ($replacements === []) {
			return null;
		}
		$date = static fn (string $day): string => (string)$l->l('date', new \DateTime($day . ' 12:00:00'), ['width' => 'long']);
		$lines = [$l->t('Replacements:')];
		foreach ($replacements as $replacement) {
			$lines[] = $l->t('%1$s, from %2$s to %3$s', [$name($replacement), $date($replacement->getFirstDay()), $date($replacement->getLastDay())]);
		}
		return implode("\n", $lines);
	}

	private function buildIcs(LeaveRequest $request, string $uid, string $title, string $transp, ?string $description = null): string {
		$vcalendar = new VCalendar();
		// All-day event: DTEND is exclusive, so add one day to the inclusive end date.
		$end = (new \DateTimeImmutable($request->getEndDate()))->modify('+1 day');
		$properties = [
			'UID' => $uid,
			'SUMMARY' => $title,
			'TRANSP' => $transp,
		];
		if ($description !== null) {
			$properties['DESCRIPTION'] = $description;
		}
		// A stable stamp keeps the event, and so its ETag, the same until the leave changes
		if ($request->getUpdatedAt() !== null) {
			$properties['DTSTAMP'] = \DateTimeImmutable::createFromMutable($request->getUpdatedAt())->setTimezone(new \DateTimeZone('UTC'));
		}
		$vevent = $vcalendar->add('VEVENT', $properties);
		$vevent->add('DTSTART', new \DateTimeImmutable($request->getStartDate()), ['VALUE' => 'DATE']);
		$vevent->add('DTEND', $end, ['VALUE' => 'DATE']);
		return $vcalendar->serialize();
	}

	private function personalTitle(LeaveRequest $request): string {
		// The employee's own calendar speaks their language, not the actor's:
		// the event outlives whoever happened to click "approve".
		$l = $this->personalL10n($request->getEmployeeUid());
		// A confidential category (§5.7) never reaches a calendar title — personal
		// calendars get shared, and the category is HR's alone.
		if ($this->isHrOnly($request)) {
			return $l->t('Absence');
		}
		return $this->typeLabel($request, $l) . ' · Absence';
	}

	private function isHrOnly(LeaveRequest $request): bool {
		try {
			return $this->leaveTypeMapper->find($request->getTypeId())->getHrOnly();
		} catch (DoesNotExistException) {
			return false;
		}
	}

	private function personalL10n(string $uid): \OCP\IL10N {
		$user = $this->userManager->get($uid);
		$lang = $user !== null ? $this->l10nFactory->getUserLanguage($user) : null;
		return $this->l10nFactory->get(ConfigService::APP_ID, $lang);
	}

	private function typeLabel(LeaveRequest $request, \OCP\IL10N $l): string {
		try {
			return $this->leaveTypeMapper->find($request->getTypeId())->getLabel();
		} catch (DoesNotExistException) {
			return $l->t('Leave');
		}
	}
}
