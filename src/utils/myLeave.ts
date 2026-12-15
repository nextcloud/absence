/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow } from '../types/balances.ts'
import type { LeaveRequestRecord } from '../types/requests.ts'

import { WAITING } from './decision.ts'

/** The balance cards of one year on My leave */
export interface BalanceYear {
	year: number
	rows: BalanceRow[]
}

/** December, as Date.getMonth() counts it: from then on next year is shown anyway */
export const NEXT_YEAR_FROM_MONTH = 11

/**
 * My requests in two parts: what is still ahead or waits for a decision, the
 * soonest first, and what is done with, in the order given.
 *
 * @param requests the person's own requests
 * @param today 'YYYY-MM-DD'
 */
export function splitRequests<T extends Pick<LeaveRequestRecord, 'status' | 'startDate' | 'endDate'>>(requests: T[], today: string): { upcoming: T[], past: T[] } {
	const upcoming: T[] = []
	const past: T[] = []
	for (const r of requests) {
		if (WAITING.includes(r.status) || (r.status === 'APPROVED' && r.endDate >= today)) {
			upcoming.push(r)
		} else {
			past.push(r)
		}
	}
	upcoming.sort((a, b) => a.startDate.localeCompare(b.startDate))
	return { upcoming, past }
}

/**
 * The years whose balance My leave shows: the running one, and the next one
 * once leave is booked or asked for in it, or from December on.
 *
 * @param balances the person's balance rows, any years
 * @param year the running year
 * @param month the running month, 0 for January
 */
export function balanceYears(balances: BalanceRow[], year: number, month: number): BalanceYear[] {
	const counting = (y: number) => balances.filter((b) => b.year === y && b.countsAgainstBalance)
	const current = counting(year)
	const next = counting(year + 1)
	const showNext = month >= NEXT_YEAR_FROM_MONTH || next.some((b) => b.used > 0 || b.pending > 0)
	const years = [{ year, rows: current }]
	if (showNext) {
		years.push({ year: year + 1, rows: next })
	}
	return years.filter((y) => y.rows.length > 0)
}
