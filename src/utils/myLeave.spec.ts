/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow } from '../types/balances.ts'
import type { RequestStatus } from '../types/requests.ts'

import { describe, expect, it } from 'vitest'
import { balanceYears, splitRequests } from './myLeave.ts'

/**
 * @param id the request id
 * @param status its status
 * @param startDate first day
 * @param endDate last day
 */
function req(id: number, status: RequestStatus, startDate: string, endDate: string) {
	return { id, status, startDate, endDate }
}

/**
 * @param year the year of the row
 * @param over the fields that differ from a fresh vacation row
 */
function row(year: number, over: Partial<BalanceRow> = {}): BalanceRow {
	return {
		year,
		typeId: 1,
		typeKey: 'annual',
		typeLabel: 'Vacation',
		typeColor: '#2e7d32',
		typeIcon: '🌴',
		sortOrder: 0,
		countsAgainstBalance: true,
		entitlementId: null,
		baseDays: 30,
		carryOverDays: 0,
		manualAdjustment: 0,
		entitlement: 30,
		used: 0,
		pending: 0,
		remaining: 30,
		available: 30,
		carryOverExpiring: 0,
		carryOverExpiryDate: null,
		...over,
	}
}

describe('splitRequests', () => {
	const today = '2026-12-15'

	it('puts leave still to come or under way, soonest first, above the rest', () => {
		const { upcoming, past } = splitRequests([
			req(1, 'PENDING', '2027-01-11', '2027-01-22'),
			req(2, 'APPROVED', '2026-12-21', '2026-12-23'),
			req(3, 'APPROVED', '2026-12-14', today),
			req(4, 'APPROVED', '2026-10-22', '2026-10-23'),
		], today)
		expect(upcoming.map((r) => r.id)).toEqual([3, 2, 1])
		expect(past.map((r) => r.id)).toEqual([4])
	})

	it('keeps whatever waits for a decision upcoming, also when its days have passed', () => {
		const { upcoming, past } = splitRequests([
			req(1, 'PENDING', '2026-11-02', '2026-11-03'),
			req(2, 'ESCALATED', '2026-11-09', '2026-11-09'),
			req(3, 'WITHDRAWAL_PENDING', '2026-10-05', '2026-10-06'),
		], today)
		expect(upcoming.map((r) => r.id)).toEqual([3, 1, 2])
		expect(past).toEqual([])
	})

	it('files declined and cancelled requests as past, whatever their dates', () => {
		const { upcoming, past } = splitRequests([
			req(1, 'REJECTED', '2027-02-01', '2027-02-05'),
			req(2, 'CANCELLED', '2026-12-28', '2026-12-30'),
			req(3, 'APPROVED', '2026-08-24', '2026-09-02'),
		], today)
		expect(upcoming).toEqual([])
		expect(past.map((r) => r.id)).toEqual([1, 2, 3])
	})
})

describe('balanceYears', () => {
	it('shows next year once leave is asked for in it', () => {
		const balances = [row(2027, { pending: 5, available: 25 }), row(2026, { used: 21, available: 9 })]
		expect(balanceYears(balances, 2026, 10).map((y) => y.year)).toEqual([2026, 2027])
	})

	it('shows next year once leave in it is approved', () => {
		const balances = [row(2027, { used: 3 }), row(2026)]
		expect(balanceYears(balances, 2026, 5).map((y) => y.year)).toEqual([2026, 2027])
	})

	it('keeps next year out before December while nothing is booked in it', () => {
		const balances = [row(2027, { entitlementId: 7 }), row(2026)]
		expect(balanceYears(balances, 2026, 10).map((y) => y.year)).toEqual([2026])
	})

	it('shows next year from December on', () => {
		const balances = [row(2027), row(2026)]
		expect(balanceYears(balances, 2026, 11).map((y) => y.year)).toEqual([2026, 2027])
	})

	it('leaves out years without rows, other years, and types that count against nothing', () => {
		const sick = row(2026, { typeId: 2, typeKey: 'sick', countsAgainstBalance: false, entitlement: null, used: 2 })
		const years = balanceYears([row(2025, { used: 30 }), sick, row(2026)], 2026, 11)
		expect(years).toHaveLength(1)
		expect(years[0]?.rows).toEqual([row(2026)])
	})
})
