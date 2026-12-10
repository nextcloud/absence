/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Small date helpers, including the working-day prefill calculation: count the
 * days in a range that fall on the user's working weekdays and are not public
 * holidays. The count only prefills the request form — it stays editable.
 */
import { locale } from './locale.ts'

/**
 * Format a Date as 'YYYY-MM-DD' in local time.
 *
 * @param date the day to format
 */
export function toIso(date: Date): string {
	const y = date.getFullYear()
	const m = String(date.getMonth() + 1).padStart(2, '0')
	const d = String(date.getDate()).padStart(2, '0')
	return `${y}-${m}-${d}`
}

/**
 * The day before, 'YYYY-MM-DD'.
 *
 * @param iso the day, 'YYYY-MM-DD'
 */
export function dayBefore(iso: string): string {
	const date = new Date(iso + 'T12:00:00')
	date.setDate(date.getDate() - 1)
	return toIso(date)
}

/**
 * Parse a "1,2,3,4,5" weekday string into a Set of ISO weekdays (Mon=1..Sun=7).
 *
 * @param csv the weekdays as stored
 */
export function parseWeekdays(csv: string | null | undefined): Set<number> {
	const set = new Set<number>()
	for (const part of String(csv || '').split(',')) {
		const n = parseInt(part, 10)
		if (n >= 1 && n <= 7) {
			set.add(n)
		}
	}
	return set
}

/**
 * Count working days in the inclusive range [startIso, endIso]: days whose ISO
 * weekday is in `weekdays` and which `isHoliday(iso)` does not flag. Returns 0
 * for an empty/reversed range. Used to prefill the request form (§7 prefill).
 *
 * @param startIso 'YYYY-MM-DD'
 * @param endIso 'YYYY-MM-DD'
 * @param weekdays ISO weekdays that count (Mon=1..Sun=7)
 * @param isHoliday optional public-holiday predicate
 */
export function countWorkingDays(startIso: string, endIso: string, weekdays: Set<number> | null, isHoliday?: ((iso: string) => boolean) | null): number {
	if (!weekdays) {
		return 0
	}
	const end = new Date(endIso + 'T00:00:00')
	let count = 0
	for (const d = new Date(startIso + 'T00:00:00'); d <= end; d.setDate(d.getDate() + 1)) {
		const isoWeekday = d.getDay() === 0 ? 7 : d.getDay()
		if (weekdays.has(isoWeekday) && !(isHoliday && isHoliday(toIso(d)))) {
			count++
		}
	}
	return count
}

/**
 * Localised short date.
 *
 * @param iso 'YYYY-MM-DD'
 */
export function formatDate(iso: string | null | undefined): string {
	if (!iso) {
		return ''
	}
	return new Date(iso + 'T00:00:00').toLocaleDateString(locale(), { year: 'numeric', month: 'short', day: 'numeric' })
}

/**
 * A timestamp as a date and a time in the account locale: "Mar 7, 2026, 2:30 PM".
 *
 * @param iso an ISO 8601 timestamp, null or '' for none
 * @return '' for none
 */
export function formatDateTime(iso: string | null | undefined): string {
	return iso ? new Date(iso).toLocaleString(locale(), { dateStyle: 'medium', timeStyle: 'short' }) : ''
}

/**
 * Human range like "3 – 7 Mar 2026".
 *
 * @param startIso 'YYYY-MM-DD'
 * @param endIso 'YYYY-MM-DD'
 */
export function formatRange(startIso: string | null | undefined, endIso: string | null | undefined): string {
	if (startIso === endIso) {
		return formatDate(startIso)
	}
	return `${formatDate(startIso)} – ${formatDate(endIso)}`
}

/**
 * A short range like "Nov 30 – Dec 4", with the year only when it is not the
 * current one: "Dec 22, 2026 – Jan 5, 2027".
 *
 * @param startIso 'YYYY-MM-DD'
 * @param endIso 'YYYY-MM-DD'
 * @param currentYear the year that goes without saying
 */
export function formatShortRange(startIso: string, endIso: string, currentYear: number): string {
	const start = new Date(startIso + 'T00:00:00')
	const end = new Date(endIso + 'T00:00:00')
	const withYear = start.getFullYear() !== currentYear || end.getFullYear() !== currentYear
	const format = new Intl.DateTimeFormat(locale(), withYear ? { year: 'numeric', month: 'short', day: 'numeric' } : { month: 'short', day: 'numeric' })
	return startIso === endIso ? format.format(start) : format.formatRange(start, end)
}

/**
 * A duration as `H:MM:SS`, for the final stretch before a break starts. Hours are
 * not padded (and run past 24) because "47:59:12" reads as a countdown while
 * "01:23:45" reads as a clock. Never negative: a lapsed deadline shows 0:00:00.
 *
 * @param ms milliseconds remaining
 */
export function formatCountdown(ms: number): string {
	const total = Math.max(0, Math.floor(ms / 1000))
	const minutes = String(Math.floor((total % 3600) / 60)).padStart(2, '0')
	const seconds = String(total % 60).padStart(2, '0')
	return `${Math.floor(total / 3600)}:${minutes}:${seconds}`
}

/**
 * Countries whose seasons run opposite to the northern calendar. Not a complete
 * list of the southern hemisphere — tropical countries that straddle the equator
 * have no meaningful season flip, and guessing one for them would be worse than
 * leaving the illustration on its northern default.
 */
const SOUTHERN_SEASONS = new Set([
	'AR',
	'AU',
	'BO',
	'BR',
	'BW',
	'CL',
	'FJ',
	'LS',
	'MG',
	'MW',
	'MZ',
	'NA',
	'NZ',
	'PY',
	'SZ',
	'UY',
	'ZA',
	'ZM',
	'ZW',
])

export type Season = 'winter' | 'spring' | 'summer' | 'autumn'

const OPPOSITE_SEASON: Record<Season, Season> = { winter: 'summer', spring: 'autumn', summer: 'winter', autumn: 'spring' }

/**
 * The meteorological season for a date, flipped for southern-hemisphere users so
 * the illustration is not showing snow to somebody in a Sydney January. The
 * country is the one already picked for public holidays — no new setting.
 *
 * @param date the day to place in the year
 * @param country ISO 3166-1 alpha-2, e.g. the holiday country
 */
export function seasonOf(date: Date, country?: string | null): Season {
	const month = date.getMonth()
	const northern: Season = (month === 11 || month <= 1)
		? 'winter'
		: month <= 4 ? 'spring' : month <= 7 ? 'summer' : 'autumn'
	if (!SOUTHERN_SEASONS.has(String(country || '').toUpperCase())) {
		return northern
	}
	return OPPOSITE_SEASON[northern]
}

/**
 * Spread a request's manually entered working-day count over the months of
 * `year`, proportionally to the calendar days it covers in each month. Adds
 * the result onto `buckets` (an array of 12 numbers, mutated in place).
 *
 * @param buckets the twelve months, added onto
 * @param startIso 'YYYY-MM-DD'
 * @param endIso 'YYYY-MM-DD'
 * @param workingDays the count entered on the request
 * @param year the year the months belong to
 */
export function addWorkingDaysByMonth(buckets: number[], startIso: string, endIso: string, workingDays: number, year: number): void {
	const dayMs = 86400000
	const start = new Date(startIso + 'T00:00:00')
	const end = new Date(endIso + 'T00:00:00')
	const totalDays = Math.round((end.getTime() - start.getTime()) / dayMs) + 1
	for (let month = 0; month < 12; month++) {
		const monthStart = new Date(year, month, 1)
		const monthEnd = new Date(year, month + 1, 0)
		const overlapStart = start > monthStart ? start : monthStart
		const overlapEnd = end < monthEnd ? end : monthEnd
		const overlap = Math.round((overlapEnd.getTime() - overlapStart.getTime()) / dayMs) + 1
		if (overlap > 0) {
			buckets[month] = (buckets[month] ?? 0) + workingDays * (overlap / totalDays)
		}
	}
}
