/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { PeriodPattern } from './contract.ts'

import { getFirstDay } from '@nextcloud/l10n'
import { weekdaysOn } from './contract.ts'
import { toIso } from './dates.ts'

/** A stretch of leave on the calendar: its first and last day, inclusive. */
interface CalendarLeave {
	id: number
	startDate: string
	endDate: string
}

/** One day of the month grid. */
interface CalendarDay<T extends CalendarLeave> {
	iso: string
	day: number
	inMonth: boolean
	weekend: boolean
	/** A weekday the contract in force leaves out. */
	nonWorking: boolean
	/** Label of the public holiday on that day. */
	holiday: string | null
	/** The leave covering a working day, never on weekends, non-working days or public holidays. */
	leave: T[]
	/** Whether a leave starts here or its row does, so its label shows once per week. */
	labelled: Set<number>
}

/**
 * The weeks of a month (0-based), from the first day of the user's week, with
 * the leave on each working day. Days outside the month fill the first and last week.
 *
 * @param year the year
 * @param month the month, 0 for January
 * @param leave the leave to place
 * @param holidays public holiday labels by Y-m-d day
 * @param periods the contract periods, for the non-working days
 */
export function monthGrid<T extends CalendarLeave>(year: number, month: number, leave: T[], holidays: Map<string, string>, periods: Pick<PeriodPattern, 'from' | 'weekdays'>[]): CalendarDay<T>[][] {
	const first = new Date(year, month, 1)
	const start = new Date(year, month, 1 - ((first.getDay() - getFirstDay() + 7) % 7))
	const last = new Date(year, month + 1, 0)
	const weeks: CalendarDay<T>[][] = []
	for (let date = start; date <= last || weeks.at(-1)?.length !== 7; date = new Date(date.getFullYear(), date.getMonth(), date.getDate() + 1)) {
		if (weeks.length === 0 || weeks.at(-1)!.length === 7) {
			weeks.push([])
		}
		const iso = toIso(date)
		const weekday = ((date.getDay() + 6) % 7) + 1
		const works = weekdaysOn(periods, iso)
		const weekend = weekday >= 6
		const nonWorking = !weekend && works !== null && !works.has(weekday)
		const holiday = holidays.get(iso) ?? null
		const covering = weekend || nonWorking || holiday !== null
			? []
			: leave.filter((item) => item.startDate.slice(0, 10) <= iso && item.endDate.slice(0, 10) >= iso)
		const row = weeks.at(-1)!
		row.push({
			iso,
			day: date.getDate(),
			inMonth: date.getMonth() === month,
			weekend,
			nonWorking,
			holiday,
			leave: covering,
			// Labelled where it starts, and again on the first day it shows in a week
			labelled: new Set(covering.filter((item) => item.startDate.slice(0, 10) === iso || !row.some((day) => day.leave.includes(item))).map((item) => item.id)),
		})
	}
	return weeks
}

/**
 * The months the calendar may show going back: the current one and the 12
 * before it; going forward is open.
 *
 * @param year the shown year
 * @param month the shown month, 0 for January
 * @param today the current day
 */
export function canGoBack(year: number, month: number, today: Date): boolean {
	return (today.getFullYear() - year) * 12 + today.getMonth() - month < 12
}

/**
 * The periods on a day, each with whether to name it there: where it starts,
 * and again at the start of each week it runs into.
 *
 * @param periods the periods, 'YYYY-MM-DD' first and last days
 * @param iso the day
 * @param weekStart whether the day opens a row of the calendar
 */
export function periodsOn<T extends { firstDay: string, lastDay: string }>(periods: T[], iso: string, weekStart: boolean): { period: T, named: boolean }[] {
	return periods
		.filter((period) => period.firstDay <= iso && period.lastDay >= iso)
		.map((period) => ({ period, named: weekStart || period.firstDay === iso }))
}
