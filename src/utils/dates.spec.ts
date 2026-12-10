/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ getCanonicalLocale: () => 'en-US' }))

const {
	addWorkingDaysByMonth,
	countWorkingDays,
	dayBefore,
	formatCountdown,
	formatDateTime,
	formatRange,
	formatShortRange,
	parseWeekdays,
	seasonOf,
	toIso,
} = await import('./dates.ts')

describe('parseWeekdays', () => {
	it('parses a CSV of ISO weekday numbers', () => {
		expect(parseWeekdays('1,3,5')).toEqual(new Set([1, 3, 5]))
	})

	it('returns an empty set for empty input', () => {
		expect(parseWeekdays('').size).toBe(0)
	})

	it('drops what is not an ISO weekday', () => {
		expect(parseWeekdays('0,1,7,8,x')).toEqual(new Set([1, 7]))
	})
})

describe('countWorkingDays', () => {
	const monFri = parseWeekdays('1,2,3,4,5')

	it.each([
		['five days in a full Mon-Sun week', '2026-03-02', '2026-03-08', '1,2,3,4,5', 5],
		['nothing on a single weekend day', '2026-03-07', '2026-03-07', '1,2,3,4,5', 0],
		['nothing in a reversed range', '2026-03-08', '2026-03-02', '1,2,3,4,5', 0],
		['the days of a custom pattern', '2026-03-02', '2026-03-08', '1,3,5', 3],
		['nothing when no weekday is a working day', '2026-03-02', '2026-03-08', '', 0],
		// Mon 30 Mar to Fri 3 Apr 2026
		['across a month boundary', '2026-03-30', '2026-04-03', '1,2,3,4,5', 5],
		// 2028 is a leap year: Mon 28 Feb to Wed 1 Mar covers 29 Feb
		['across a leap day', '2028-02-28', '2028-03-01', '1,2,3,4,5', 3],
	])('counts %s', (_case, start, end, weekdays, days) => {
		expect(countWorkingDays(start, end, parseWeekdays(weekdays), null)).toBe(days)
	})

	it('subtracts a public holiday inside the range', () => {
		const isHoliday = (iso: string) => iso === '2026-03-03'
		expect(countWorkingDays('2026-03-02', '2026-03-06', monFri, isHoliday)).toBe(4)
	})
})

describe('dayBefore', () => {
	it('steps back over the end of a month and of a year', () => {
		expect(dayBefore('2027-03-01')).toBe('2027-02-28')
		expect(dayBefore('2027-01-01')).toBe('2026-12-31')
	})
})

describe('toIso', () => {
	it('formats in local time, not UTC, zero-padded', () => {
		// Late-evening local times must not roll over to the next day.
		expect(toIso(new Date(2026, 2, 7, 23, 30))).toBe('2026-03-07')
		expect(toIso(new Date(2026, 0, 5))).toBe('2026-01-05')
	})
})

describe('formatRange', () => {
	it('renders a single day without a separator', () => {
		expect(formatRange('2026-03-02', '2026-03-02')).toBe('Mar 2, 2026')
	})

	it('renders a multi-day range with both ends', () => {
		expect(formatRange('2026-03-02', '2026-03-04')).toBe('Mar 2, 2026 – Mar 4, 2026')
	})
})

describe('formatDateTime', () => {
	it('shows the date and the time, and nothing without a timestamp', () => {
		expect(formatDateTime('2026-03-07T14:30:00').replace(/\s/g, ' ')).toBe('Mar 7, 2026, 2:30 PM')
		expect(formatDateTime(null)).toBe('')
	})
})

describe('formatShortRange', () => {
	// Intl puts thin spaces around the dash, depending on the ICU version
	const shortRange = (start: string, end: string, year: number) => formatShortRange(start, end, year).replace(/\s/g, ' ')

	it('leaves the current year out', () => {
		expect(shortRange('2026-11-30', '2026-12-04', 2026)).toBe('Nov 30 – Dec 4')
		expect(shortRange('2026-11-30', '2026-11-30', 2026)).toBe('Nov 30')
	})

	it('shows the year of a range that leaves the current year', () => {
		expect(shortRange('2026-12-22', '2027-01-05', 2026)).toBe('Dec 22, 2026 – Jan 5, 2027')
		expect(shortRange('2027-03-01', '2027-03-05', 2026)).toBe('Mar 1 – 5, 2027')
	})
})

describe('formatCountdown', () => {
	it('pads minutes and seconds but not hours', () => {
		expect(formatCountdown(((7 * 60) + 5) * 60000 + 3000)).toBe('7:05:03')
	})

	it('keeps counting past a day rather than wrapping to a clock', () => {
		expect(formatCountdown(47 * 3600000)).toBe('47:00:00')
	})

	it('floors to whole seconds', () => {
		expect(formatCountdown(1999)).toBe('0:00:01')
	})

	it('shows zero once the moment has passed', () => {
		// A break that has started must not render as a negative countdown while the
		// hero is between renders.
		expect(formatCountdown(-5000)).toBe('0:00:00')
	})
})

describe('seasonOf', () => {
	it('follows the meteorological seasons in the north', () => {
		expect(seasonOf(new Date(2026, 0, 15), 'DE')).toBe('winter')
		expect(seasonOf(new Date(2026, 3, 15), 'DE')).toBe('spring')
		expect(seasonOf(new Date(2026, 6, 15), 'DE')).toBe('summer')
		expect(seasonOf(new Date(2026, 9, 15), 'DE')).toBe('autumn')
	})

	it('puts December in winter with January, not with November', () => {
		expect(seasonOf(new Date(2026, 11, 20), 'DE')).toBe('winter')
	})

	it.each([
		[1, 'winter'],
		[2, 'spring'],
		[4, 'spring'],
		[5, 'summer'],
		[7, 'summer'],
		[8, 'autumn'],
		[10, 'autumn'],
	])('starts and ends the seasons on the first and last day of their months (month %i)', (month, season) => {
		expect(seasonOf(new Date(2026, month, 1), 'DE')).toBe(season)
		expect(seasonOf(new Date(2026, month + 1, 0), 'DE')).toBe(season)
	})

	it('flips for the southern hemisphere', () => {
		// Snow on the empty state in a Sydney January is the bug this prevents.
		expect(seasonOf(new Date(2026, 0, 15), 'AU')).toBe('summer')
		expect(seasonOf(new Date(2026, 6, 15), 'NZ')).toBe('winter')
	})

	it('is case-insensitive about the country code', () => {
		expect(seasonOf(new Date(2026, 0, 15), 'au')).toBe('summer')
	})

	it('falls back to northern seasons when no country is set', () => {
		expect(seasonOf(new Date(2026, 0, 15), null)).toBe('winter')
		expect(seasonOf(new Date(2026, 0, 15), undefined)).toBe('winter')
	})
})

describe('addWorkingDaysByMonth', () => {
	const empty = () => new Array(12).fill(0)

	it('splits a request across months by the calendar days in each', () => {
		// 30–31 Mar and 1–3 Apr: 5 days total, so 2/5 to March and 3/5 to April.
		const buckets = empty()
		addWorkingDaysByMonth(buckets, '2026-03-30', '2026-04-03', 5, 2026)
		expect(buckets[2]).toBeCloseTo(2)
		expect(buckets[3]).toBeCloseTo(3)
		expect(buckets.reduce((a, b) => a + b, 0)).toBeCloseTo(5)
	})

	it('keeps a single-month request whole', () => {
		const buckets = empty()
		addWorkingDaysByMonth(buckets, '2026-03-02', '2026-03-06', 5, 2026)
		expect(buckets[2]).toBeCloseTo(5)
	})

	it('counts only the days of a request in the reported year', () => {
		// 30-31 Dec 2026 and 1-2 Jan 2027: half of it in 2026
		const buckets = empty()
		addWorkingDaysByMonth(buckets, '2026-12-30', '2027-01-02', 4, 2026)
		expect(buckets).toEqual([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 2])
	})

	it('ignores requests outside the reported year', () => {
		const buckets = empty()
		addWorkingDaysByMonth(buckets, '2025-03-02', '2025-03-06', 5, 2026)
		expect(buckets.reduce((a, b) => a + b, 0)).toBe(0)
	})
})
