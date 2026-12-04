<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\DAV\CalDAV\Schedule\Plugin;
use OCA\DAV\Db\Property;
use OCA\DAV\Db\PropertyMapper;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Switches the days of someone's working hours (Settings > Availability) on and
 * off to match the weekdays of their contract (§10.1). The times they set stay;
 * a day switched on gets the times of their first working day, and somebody
 * without working hours gets 09:00 to 17:00 in their timezone.
 *
 * The dav app keeps the working hours as a VAVAILABILITY in the calendar-
 * availability property of the person's CalDAV inbox, written by the browser
 * over WebDAV: there is no API to write it. The property row is written through
 * the dav app's PropertyMapper, fetched from the container when needed.
 */
class WorkingHoursSync {
	private const BYDAY = [1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR', 6 => 'SA', 7 => 'SU'];
	private const DEFAULT_START = '090000';
	private const DEFAULT_END = '170000';
	/** CustomPropertiesBackend::PROPERTY_TYPE_STRING */
	private const STRING_VALUE = 1;

	public function __construct(
		private ClockService $clock,
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param ?string $applied the weekdays (CSV) the app last applied
	 * @param ?list<int> $weekdays the ISO weekdays of the contract today, null without one
	 * @return ?string the weekdays applied now
	 */
	public function sync(string $uid, ?string $applied, ?array $weekdays): ?string {
		if ($weekdays === null || $weekdays === []) {
			return $applied;
		}
		$csv = implode(',', $weekdays);
		if ($csv === $applied) {
			return $applied;
		}
		try {
			$mapper = $this->container->get(PropertyMapper::class);
		} catch (\Throwable $e) {
			$this->logger->info('Absence: the dav app is not available, the working hours are left as they are', ['app' => 'absence', 'exception' => $e]);
			return $applied;
		}
		$path = 'calendars/' . $uid . '/inbox';
		$name = '{' . Plugin::NS_CALDAV . '}calendar-availability';
		$property = $mapper->findPropertyByPathAndName($uid, $path, $name)[0] ?? null;
		$days = array_map(static fn (int $day): string => self::BYDAY[$day], $weekdays);
		$value = $property === null
			? $this->create($uid, $days)
			: self::withDays($property->getPropertyvalue(), $days, $this->clock->timeZoneFor($uid)->getName(), $this->clock->todayFor($uid));
		if ($property === null) {
			$property = new Property();
			$property->setUserid($uid);
			$property->setPropertypath($path);
			$property->setPropertyname($name);
			$property->setValuetype(self::STRING_VALUE);
			$property->setPropertyvalue($value);
			$mapper->insert($property);
		} else {
			$property->setPropertyvalue($value);
			$mapper->update($property);
		}
		return $csv;
	}

	/**
	 * @param list<string> $days BYDAY codes
	 */
	private function create(string $uid, array $days): string {
		$zone = $this->clock->timeZoneFor($uid)->getName();
		$calendar = new VCalendar(['PRODID' => '-//Nextcloud//Absence//EN']);
		$calendar->add('VTIMEZONE', ['TZID' => $zone]);
		$availability = $calendar->add('VAVAILABILITY');
		$availability->add(self::available($calendar, $days, $zone, $this->clock->todayFor($uid)));
		return self::serialize($calendar);
	}

	/**
	 * The working hours with only $days switched on. Exposed for its tests.
	 *
	 * @param list<string> $days BYDAY codes
	 */
	public static function withDays(string $value, array $days, string $zone, string $today): string {
		$calendar = Reader::read($value);
		/** @var VCalendar $calendar */
		$availability = $calendar->VAVAILABILITY;
		if ($availability === null) {
			$availability = $calendar->add('VAVAILABILITY');
		}
		$kept = [];
		$present = [];
		foreach ($availability->select('AVAILABLE') as $available) {
			$byDay = self::byDay($available);
			$keep = array_values(array_filter($byDay, static fn (string $token): bool => in_array(self::code($token), $days, true)));
			if ($keep === []) {
				$availability->remove($available);
				continue;
			}
			if ($keep !== $byDay) {
				self::setByDay($available, $keep);
			}
			$kept[] = $available;
			foreach ($keep as $token) {
				$present[self::code($token)] = true;
			}
		}
		$missing = array_values(array_filter($days, static fn (string $day): bool => !isset($present[$day])));
		if ($missing === []) {
			return self::serialize($calendar);
		}
		if ($kept === []) {
			$zone = (string)($calendar->VTIMEZONE?->TZID ?? $zone);
			$availability->add(self::available($calendar, $missing, $zone, $today));
			return self::serialize($calendar);
		}
		// The times of their first working day
		$first = array_values(array_filter($days, static fn (string $day): bool => isset($present[$day])))[0];
		foreach ($kept as $available) {
			$byDay = self::byDay($available);
			if (in_array($first, array_map(self::code(...), $byDay), true)) {
				self::setByDay($available, [...$byDay, ...$missing]);
			}
		}
		return self::serialize($calendar);
	}

	/**
	 * As the Availability settings store it: WebDAV's XML turns their CRLF into
	 * LF, and a CR left in the value breaks their parser.
	 */
	private static function serialize(VCalendar $calendar): string {
		return str_replace("\r\n", "\n", (string)$calendar->serialize());
	}

	/**
	 * @param list<string> $days
	 */
	private static function available(VCalendar $calendar, array $days, string $zone, string $today): Component {
		$date = str_replace('-', '', $today);
		return $calendar->createComponent('AVAILABLE', [
			'DTSTART' => $calendar->createProperty('DTSTART', $date . 'T' . self::DEFAULT_START, ['TZID' => $zone]),
			'DTEND' => $calendar->createProperty('DTEND', $date . 'T' . self::DEFAULT_END, ['TZID' => $zone]),
			'UID' => 'absence-' . bin2hex(random_bytes(8)),
			'RRULE' => 'FREQ=WEEKLY;BYDAY=' . implode(',', $days),
		], false);
	}

	/** @return list<string> */
	private static function byDay(Component $available): array {
		if (!isset($available->RRULE)) {
			return [];
		}
		$parts = $available->RRULE->getParts();
		return array_values(array_map(strval(...), (array)($parts['BYDAY'] ?? [])));
	}

	/**
	 * @param list<string> $tokens
	 */
	private static function setByDay(Component $available, array $tokens): void {
		$parts = $available->RRULE->getParts();
		$parts['BYDAY'] = $tokens;
		$available->RRULE->setParts($parts);
	}

	/** The day of a BYDAY token, which may carry an ordinal ("2MO") */
	private static function code(string $token): string {
		return strtoupper(substr(trim($token), -2));
	}
}
