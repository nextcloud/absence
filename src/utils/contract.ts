/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { formatWeekdays } from './weekdays.ts'

/** What two contract periods are compared by */
export interface PeriodPattern {
	from: string
	weekdays: number[]
	percent: number | null
}

/**
 * A working pattern the short way: "Mon–Thu, 80%".
 *
 * @param period a contract period
 */
export function describePeriod(period: Pick<PeriodPattern, 'weekdays' | 'percent'>): string {
	const days = formatWeekdays(period.weekdays)
	return period.percent === null ? days : t('absence', '{days}, {percent}%', { days, percent: period.percent })
}

/**
 * The weekdays someone works on a day, or null when HR entered none for it.
 *
 * @param periods the contract periods, by date
 * @param iso 'YYYY-MM-DD'
 * @return ISO weekdays, Mon=1
 */
export function weekdaysOn(periods: Pick<PeriodPattern, 'from' | 'weekdays'>[] | null | undefined, iso: string | null): Set<number> | null {
	const period = iso === null ? undefined : [...(periods ?? [])].reverse().find((candidate) => candidate.from <= iso)
	return period ? new Set(period.weekdays) : null
}

/**
 * @param a one period
 * @param b another period
 */
function same(a: PeriodPattern, b: PeriodPattern): boolean {
	return a.from === b.from && a.percent === b.percent && a.weekdays.join() === b.weekdays.join()
}

/**
 * What a new contract changes: the periods it drops and the ones it adds. When
 * it only adds, `kept` is the period in force before them, for context.
 *
 * @param before the stored periods, by date
 * @param after the new periods, by date
 */
export function contractDiff<T extends PeriodPattern>(before: T[], after: T[]): { removed: T[], added: T[], kept: T[] } {
	const removed = before.filter((period) => !after.some((other) => same(period, other)))
	const added = after.filter((period) => !before.some((other) => same(period, other)))
	return { removed, added, kept: removed.length ? [] : before.slice(-1) }
}

/**
 * The date since which today's working pattern runs, for a read-only contract.
 *
 * @param from the start of the period in force today
 * @param start the start date of the contract, null when HR entered none
 * @return null when the pattern began on the start date, which has a line of its own
 */
export function patternSince(from: string, start: string | null): string | null {
	return from === start ? null : from
}

/**
 * Where the oldest working pattern starts once HR changes the start date: it
 * follows the start date while it starts on it, or has no date yet.
 *
 * @param from the start of the oldest pattern, null when it has none
 * @param before the start date before the change
 * @param after the start date after the change
 */
export function followStartDate(from: string | null, before: string | null, after: string | null): string | null {
	return from === null || from === before ? after : from
}

/**
 * Why the working patterns HR entered do not follow on from each other (§6.4),
 * or null when they do: with a start date the first one starts on it, every
 * one has its own date and none starts after the end date.
 *
 * @param start the start date, null when HR entered none
 * @param end the end date, null when HR entered none
 * @param froms the start of each pattern, in any order, null when it has none
 */
export function continuityError(start: string | null, end: string | null, froms: (string | null)[]): string | null {
	if (froms.length === 0) {
		return null
	}
	if (start === null) {
		return t('absence', 'Set the start date: the first working pattern starts on it')
	}
	if (froms.some((from) => from === null)) {
		return t('absence', 'Each working pattern needs a date')
	}
	const sorted = [...froms as string[]].sort()
	if (sorted[0] !== start) {
		return t('absence', 'The first working pattern starts on the start date, {date}', { date: start })
	}
	const twice = sorted.find((from, index) => from === sorted[index - 1])
	if (twice !== undefined) {
		return t('absence', 'Two working patterns start on {date}', { date: twice })
	}
	const last = sorted[sorted.length - 1]!
	if (end !== null && last > end) {
		return t('absence', 'A working pattern starts after the end date: {date}', { date: last })
	}
	return null
}
