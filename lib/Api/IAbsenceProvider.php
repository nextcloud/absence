<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Api;

/**
 * Lets other apps on the same server ask who works on which day, e.g. to plan
 * duty rotas, without learning why someone does not.
 *
 * Get it from the server container once the app is enabled:
 *
 *     if ($appManager->isEnabledForAnyone('absence')) {
 *         $absences = \OCP\Server::get(\OCA\Absence\Api\IAbsenceProvider::class);
 *     }
 *
 * Changes are announced with {@see \OCA\Absence\Event\LeaveRequestChangedEvent}.
 * Its absences name their type only when the admin shows leave types on the
 * shared calendar, and never a confidential one: see {@see Absence}.
 *
 * @since 1.0.0
 */
interface IAbsenceProvider {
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
	 * For each person and each day of [$from, $to] (Y-m-d, both included): true
	 * when they are expected at work, false when it is not a working day of their
	 * contract, a public holiday of their region (§7.2), or a day of approved leave.
	 *
	 * Nothing about why: no leave type, reason or percentage, and leave still
	 * waiting for a decision does not count. Before the contract starts nobody is
	 * expected. A contract end still to come is not told: after it their last
	 * working weekdays go on. Once it has passed, the days after it are not
	 * working days. People who are no active employees (§2.2), such as those who left and
	 * whose account is disabled, are left out of the result.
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
