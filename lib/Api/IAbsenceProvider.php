<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Api;

/**
 * Lets other apps on the same server ask who is away, e.g. to plan duty rotas.
 *
 * Get it from the server container once the app is enabled:
 *
 *     if ($appManager->isEnabledForAnyone('absence')) {
 *         $absences = \OCP\Server::get(\OCA\Absence\Api\IAbsenceProvider::class);
 *     }
 *
 * Changes are announced with {@see \OCA\Absence\Event\LeaveRequestChangedEvent}.
 *
 * Absences name their type only when the admin shows leave types on the shared
 * calendar, and never a confidential one: see {@see Absence}.
 *
 * @since 1.0.0
 */
interface IAbsenceProvider {
	/**
	 * Absences of these users overlapping [$from, $to] (Y-m-d, both inclusive),
	 * ordered by start date. Rejected and cancelled requests are never returned.
	 *
	 * @param list<string> $userIds
	 * @param bool $includePending also return requests still waiting for a decision
	 * @return list<Absence>
	 * @since 1.0.0
	 * @deprecated 1.0.0 Use {@see getAvailability()}: whether someone works on a day, without the leave or the contract behind it. To be removed before 1.0.0.
	 */
	public function getAbsencesForUsers(array $userIds, string $from, string $to, bool $includePending = false): array;

	/**
	 * Absences of everyone overlapping [$from, $to] (Y-m-d, both inclusive),
	 * ordered by start date, e.g. to show who is away on a shared calendar.
	 *
	 * @param bool $includePending also return requests still waiting for a decision
	 * @return list<Absence>
	 * @since 1.0.0
	 * @deprecated 1.0.0 Use {@see getAvailability()}: whether someone works on a day, without the leave or the contract behind it. To be removed before 1.0.0.
	 */
	public function getAbsencesForEveryone(string $from, string $to, bool $includePending = false): array;

	/**
	 * When the user works and which public holidays apply to them, as this app
	 * uses them for its working-day estimate (§7.1): their Availability weekdays,
	 * overridable in the personal settings, and the holiday region code they set
	 * themselves (§7.2).
	 *
	 * `workWeekdays` are ISO weekdays (Mon=1..Sun=7). The region code `DE-BY` comes as
	 * `holidayCountry` `DE` and `holidayRegion` `BY`; both are null when not set.
	 * Pass the code to getPublicHolidays() for the days themselves.
	 *
	 * @return array{workWeekdays: list<int>, holidayCountry: ?string, holidayRegion: ?string}
	 * @since 1.0.0
	 */
	public function getWorkingDaysSettings(string $userId): array;

	/**
	 * The public holidays HR entered (§7.2) for these region codes, between two
	 * days (Y-m-d, both included). A code is a country (`DE`) or a subdivision
	 * (`DE-BY`); a subdivision also gets its country's days, and days entered
	 * for `*` apply everywhere. Recurring holidays are returned for each year.
	 *
	 * @param list<string> $regionCodes
	 * @return list<array{date: string, region: string, label: string}> in date order
	 * @since 1.0.0
	 */
	public function getPublicHolidays(array $regionCodes, string $from, string $to): array;

	/**
	 * The contract HR keeps for these people (§6.4): their start date, and from
	 * which day on they work which ISO weekdays (Monday = 1) at which percentage.
	 * Every employee may know these. The end date is left out: it can tell that
	 * someone leaves before it is announced.
	 *
	 * @param list<string> $userIds
	 * @return array<string, array{start: ?string, periods: list<array{from: string, weekdays: list<int>, percent: ?int}>}> by user, periods oldest first; null start and no periods while HR has entered none
	 * @since 1.0.0
	 * @deprecated 1.0.0 Use {@see getAvailability()}: whether someone works on a day, without the leave or the contract behind it, and {@see getWorkingTimeShares()} for the percentage. To be removed before 1.0.0.
	 */
	public function getContracts(array $userIds): array;

	/**
	 * For each person and each day of [$from, $to] (Y-m-d, both included): true
	 * when they are expected at work, false when it is not a working day of their
	 * contract, a public holiday of their region (§7.2), or a day of approved leave.
	 *
	 * Nothing about why: no leave type, reason or percentage, and leave still
	 * waiting for a decision does not count. Before the contract starts and after
	 * it ends nobody is expected. People who are no active employees (§2.2) are
	 * left out of the result.
	 *
	 * @param list<string> $userIds
	 * @return array<string, array<string, bool>> by user, then by day
	 * @throws \InvalidArgumentException for a day that is no Y-m-d date, $from after $to, or more than 366 days
	 * @since 1.0.0
	 */
	public function getAvailability(array $userIds, string $from, string $to): array;

	/**
	 * The working time percentage of these people, from each day on, for an app
	 * the admin or HR allowed to read it in the settings (§12, §14b). Nothing
	 * else: no weekdays, no start or end date, nothing about leave. A percentage
	 * HR has not entered is null. The same people as {@see getAvailability()}.
	 *
	 * Every read is written to the admin audit log with the app and the people.
	 * The setting is a choice HR can see and undo, not a lock: apps on the same
	 * server could read the tables themselves.
	 *
	 * @param string $appId the app asking, as listed in the settings
	 * @param list<string> $userIds
	 * @return array<string, array<string, ?int>> by user: the percentage from each day (Y-m-d) on, oldest first; empty when the app is not allowed
	 * @since 1.0.0
	 */
	public function getWorkingTimeShares(string $appId, array $userIds): array;
}
