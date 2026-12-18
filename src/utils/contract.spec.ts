/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { continuityError, contractDiff, describePeriod, followStartDate, patternSince, weekdaysOn } from './contract.ts'

const fullTime = { from: '2024-03-01', weekdays: [1, 2, 3, 4, 5], percent: 100 }
const fourDays = { from: '2026-07-01', weekdays: [1, 2, 3, 4], percent: 80 }
const backToFull = { from: '2027-01-01', weekdays: [1, 2, 3, 4, 5], percent: 100 }

describe('describePeriod', () => {
	it('names the days and the percentage when there is one', () => {
		expect(describePeriod(fourDays)).toBe('Mon–Thu, 80%')
		expect(describePeriod({ ...fourDays, percent: null })).toBe('Mon–Thu')
	})
})

describe('weekdaysOn', () => {
	it('takes the period in force on that day', () => {
		expect(weekdaysOn([fullTime, fourDays], '2026-06-30')).toEqual(new Set([1, 2, 3, 4, 5]))
		expect(weekdaysOn([fullTime, fourDays], '2026-07-01')).toEqual(new Set([1, 2, 3, 4]))
	})

	it('knows nothing before the first period, or without a contract', () => {
		expect(weekdaysOn([fullTime], '2024-02-29')).toBeNull()
		expect(weekdaysOn([], '2026-07-01')).toBeNull()
		expect(weekdaysOn(null, '2026-07-01')).toBeNull()
	})
})

describe('contractDiff', () => {
	it('shows the period an added one follows', () => {
		expect(contractDiff([fullTime, fourDays], [fullTime, fourDays, backToFull])).toEqual({ removed: [], added: [backToFull], kept: [fourDays] })
	})

	it('lists what a replaced period was', () => {
		const changed = { ...fourDays, percent: 60 }
		expect(contractDiff([fullTime, fourDays], [fullTime, changed])).toEqual({ removed: [fourDays], added: [changed], kept: [] })
	})

	it('has nothing to show for a first contract', () => {
		expect(contractDiff([], [fullTime])).toEqual({ removed: [], added: [fullTime], kept: [] })
	})
})

describe('patternSince', () => {
	it('dates a pattern that began after the start or without one, not on the start date', () => {
		expect(patternSince(fourDays.from, fullTime.from)).toBe('2026-07-01')
		expect(patternSince(fullTime.from, null)).toBe('2024-03-01')
		expect(patternSince(fullTime.from, '2024-03-01')).toBeNull()
	})
})

describe('followStartDate', () => {
	it('moves the oldest pattern along while it starts on the start date', () => {
		expect(followStartDate('2026-03-02', '2026-03-02', '2026-04-01')).toBe('2026-04-01')
	})

	it('dates a pattern that has no date yet', () => {
		expect(followStartDate(null, null, '2026-03-02')).toBe('2026-03-02')
	})

	it('keeps a pattern HR dated on its own', () => {
		expect(followStartDate('2026-05-01', '2026-03-02', '2026-04-01')).toBe('2026-05-01')
	})
})

describe('continuityError', () => {
	it('accepts patterns following on from the start date, in any order', () => {
		expect(continuityError('2026-03-02', '2026-12-31', ['2026-07-01', '2026-03-02'])).toBeNull()
	})

	it('wants the first pattern on the start date', () => {
		expect(continuityError('2026-03-02', null, ['2026-03-09'])).toBe('The first working pattern starts on the start date, 2026-03-02')
	})

	it('refuses two patterns on the same day', () => {
		expect(continuityError('2026-03-02', null, ['2026-03-02', '2026-07-01', '2026-07-01'])).toBe('Two working patterns start on 2026-07-01')
	})

	it('refuses a pattern after the end date', () => {
		expect(continuityError('2026-03-02', '2026-09-30', ['2026-03-02', '2026-10-01'])).toBe('A working pattern starts after the end date: 2026-10-01')
	})

	it('needs a start date and a date for every pattern', () => {
		expect(continuityError(null, null, ['2026-03-02'])).toBe('Set the start date: the first working pattern starts on it')
		expect(continuityError('2026-03-02', null, ['2026-03-02', null])).toBe('Each working pattern needs a date')
	})
})
