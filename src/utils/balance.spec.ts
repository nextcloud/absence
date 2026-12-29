/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow } from '../types/index.ts'

import { describe, expect, it } from 'vitest'
import { balanceTone, ringFigures, usedByMonth, usedInYear } from './balance.ts'

type Figures = Pick<BalanceRow, 'entitlement' | 'used' | 'pending' | 'remaining' | 'available'>

/**
 * A balance with its derived figures, as the server computes them.
 *
 * @param entitlement the days of the year
 * @param used approved days
 * @param pending days awaiting a decision
 */
function balance(entitlement: number, used: number, pending: number): Figures {
	return { entitlement, used, pending, remaining: entitlement - used, available: entitlement - used - pending }
}

describe('ringFigures', () => {
	it('shows the days still free to book, as a share of the entitlement', () => {
		expect(ringFigures(balance(28, 15, 4))).toEqual({ value: 9, fraction: 9 / 28 })
	})

	it('draws a full ring for a year with nothing taken', () => {
		expect(ringFigures(balance(33, 0, 0))).toEqual({ value: 33, fraction: 1 })
	})

	it('draws no arc once the balance is overdrawn', () => {
		expect(ringFigures(balance(20, 18, 5))).toEqual({ value: -3, fraction: 0 })
	})

	it('draws no arc without an entitlement', () => {
		expect(ringFigures(balance(0, 2, 0))).toEqual({ value: -2, fraction: 0 })
		expect(ringFigures(balance(0, 0, 0))).toEqual({ value: 0, fraction: 0 })
		// A negative manual adjustment can take the entitlement below zero
		expect(ringFigures({ entitlement: -5, available: -3 })).toEqual({ value: -3, fraction: 0 })
	})
})

describe('balanceTone', () => {
	it('counts pending days as booked', () => {
		expect(balanceTone(balance(28, 15, 10))).toBe('low')
		expect(balanceTone(balance(28, 26, 3))).toBe('neg')
		expect(balanceTone(balance(28, 15, 0))).toBe('')
	})

	it('calls a balance low below a fifth of the entitlement, and overdrawn below zero', () => {
		expect(balanceTone({ entitlement: 30, available: 6 })).toBe('')
		expect(balanceTone({ entitlement: 30, available: 5.5 })).toBe('low')
		expect(balanceTone({ entitlement: 30, available: 0 })).toBe('low')
		expect(balanceTone({ entitlement: 30, available: -0.5 })).toBe('neg')
	})

	it('says nothing without an entitlement', () => {
		expect(balanceTone(null)).toBe('')
		expect(balanceTone({ entitlement: null, available: null })).toBe('')
		expect(balanceTone({ entitlement: 0, available: -2 })).toBe('')
	})
})

describe('usedByMonth', () => {
	const months = (entries: Record<number, number>): number[] => Array.from({ length: 12 }, (_, month) => entries[month] ?? 0)
	const row = (year: number, typeKey: string, used: number[] | undefined): BalanceRow => ({ year, typeKey, usedByMonth: used } as BalanceRow)

	it('adds up the months of the matching rows of the year', () => {
		const rows = [
			row(2026, 'annual', months({ 0: 2, 7: 4, 8: 1 })),
			row(2026, 'special', months({ 7: 1 })),
			row(2026, 'sick', months({ 2: 3 })),
			row(2025, 'annual', months({ 11: 10 })),
		]

		expect(usedByMonth(rows, 2026, (r) => r.typeKey !== 'sick')).toEqual(months({ 0: 2, 7: 5, 8: 1 }))
	})

	it('counts nothing for rows without months', () => {
		expect(usedByMonth([row(2026, 'annual', undefined)], 2026, () => true)).toEqual(months({}))
	})
})

describe('usedInYear', () => {
	const row = (year: number, typeKey: string, used: number, usedByMonth: number[]): BalanceRow => ({ year, typeKey, used, usedByMonth } as BalanceRow)

	it('counts the used days the balance charges to the year, not the months the leave falls in', () => {
		// Leave from 29 Dec 2025 to 2 Jan 2026 charged to 2025: its January days are in 2026's months, not in its used days
		const rows = [
			row(2026, 'annual', 26, [3, 0, 0, 0, 0, 0, 0, 10, 0, 0, 0, 14]),
			row(2026, 'sick', 4, [4, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]),
			row(2025, 'annual', 30, [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 30]),
		]

		expect(usedInYear(rows, 2026, (r) => r.typeKey !== 'sick')).toBe(26)
		expect(usedByMonth(rows, 2026, (r) => r.typeKey !== 'sick').reduce((sum, days) => sum + days, 0)).toBe(27)
	})
})
