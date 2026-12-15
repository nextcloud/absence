/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { canGoBack, monthGrid, periodsOn } from './monthGrid.ts'

const mondayToThursday = [{ from: '2024-03-01', weekdays: [1, 2, 3, 4] }]

describe('monthGrid', () => {
	beforeEach(() => {
		// The first day of the week Nextcloud hands the page, 0 for Sunday
		vi.stubGlobal('firstDay', 1)
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('lays out whole weeks from Monday, the days around the month included', () => {
		const weeks = monthGrid(2026, 11, [], new Map(), [])

		expect(weeks).toHaveLength(5)
		expect(weeks[0]?.[0]).toMatchObject({ iso: '2026-11-30', inMonth: false })
		expect(weeks[4]?.[6]).toMatchObject({ iso: '2027-01-03', inMonth: false })
	})

	it('starts the weeks on Sunday where the user\'s week does', () => {
		vi.stubGlobal('firstDay', 0)
		const weeks = monthGrid(2026, 11, [], new Map(), [])

		expect(weeks).toHaveLength(5)
		expect(weeks[0]?.[0]).toMatchObject({ iso: '2026-11-29', inMonth: false })
		expect(weeks[0]?.[2]).toMatchObject({ iso: '2026-12-01', inMonth: true })
		expect(weeks[4]?.[6]).toMatchObject({ iso: '2027-01-02', inMonth: false })
		// Saturday and Sunday stay the weekend wherever they fall in the row
		expect(weeks[1]?.filter((day) => day.weekend).map((day) => day.iso)).toEqual(['2026-12-06', '2026-12-12'])
	})

	it('starts a month on a Sunday with a row of its own first day', () => {
		vi.stubGlobal('firstDay', 0)
		const weeks = monthGrid(2026, 1, [], new Map(), [])

		expect(weeks[0]?.[0]).toMatchObject({ iso: '2026-02-01', inMonth: true })
		expect(weeks).toHaveLength(4)
	})

	it('marks the weekdays the contract leaves out, and none before a contract', () => {
		const days = monthGrid(2026, 11, [], new Map(), mondayToThursday).flat()

		expect(days.filter((day) => day.inMonth && day.nonWorking).map((day) => day.day)).toEqual([4, 11, 18, 25])
		expect(monthGrid(2026, 11, [], new Map(), []).flat().some((day) => day.nonWorking)).toBe(false)
	})

	it('shows leave on working days only, labelled once per week', () => {
		const leave = { id: 7, startDate: '2026-12-10', endDate: '2026-12-16' }
		const days = monthGrid(2026, 11, [leave], new Map([['2026-12-15', 'Local day']]), mondayToThursday).flat()
		const covered = days.filter((day) => day.leave.length > 0)

		// Friday the 11th is a non-working day, the weekend is off and the 15th is a public holiday
		expect(covered.map((day) => day.day)).toEqual([10, 14, 16])
		expect(covered.filter((day) => day.labelled.has(7)).map((day) => day.day)).toEqual([10, 14])
		expect(days.find((day) => day.iso === '2026-12-15')?.holiday).toBe('Local day')
	})
})

describe('canGoBack', () => {
	const today = new Date(2026, 11, 4)

	it('goes back to the month a year ago and no further', () => {
		expect(canGoBack(2026, 0, today)).toBe(true)
		expect(canGoBack(2025, 11, today)).toBe(false)
		expect(canGoBack(2027, 5, today)).toBe(true)
	})
})

describe('periodsOn', () => {
	const covering = [{ firstDay: '2027-03-03', lastDay: '2027-03-09' }]

	it('names a period where it starts and at the start of each week, not in between', () => {
		expect(periodsOn(covering, '2027-03-03', false)).toEqual([{ period: covering[0], named: true }])
		expect(periodsOn(covering, '2027-03-04', false)).toEqual([{ period: covering[0], named: false }])
		expect(periodsOn(covering, '2027-03-08', true)).toEqual([{ period: covering[0], named: true }])
		expect(periodsOn(covering, '2027-03-10', true)).toEqual([])
	})
})
