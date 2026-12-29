/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow } from '../types/index.ts'

// Below this share of the entitlement, the available days are nearly spent.
const LOW_BALANCE_RATIO = 0.2

/** The figures of a balance ring */
interface RingFigures {
	/** The number in the centre */
	value: number
	/** The share of the circle the arc covers, 0 to 1 */
	fraction: number
}

/**
 * What the balance ring of a leave type shows: the days still free to book, and
 * the arc as their share of the entitlement.
 *
 * @param row the balance of the type
 */
export function ringFigures(row: Pick<BalanceRow, 'entitlement' | 'available'>): RingFigures {
	const value = row.available ?? 0
	if (!row.entitlement || row.entitlement <= 0) {
		return { value, fraction: 0 }
	}
	return { value, fraction: Math.min(1, Math.max(0, value / row.entitlement)) }
}

/**
 * 'neg' when the available days are overdrawn, 'low' when they are nearly
 * spent, '' otherwise.
 *
 * @param row the balance of the type, null when there is none
 */
export function balanceTone(row: Pick<BalanceRow, 'entitlement' | 'available'> | null): '' | 'low' | 'neg' {
	if (!row || row.entitlement === null || !(row.entitlement > 0)) {
		return ''
	}
	// A missing figure compares like 0
	const available = row.available ?? 0
	if (available < 0) {
		return 'neg'
	}
	return available < row.entitlement * LOW_BALANCE_RATIO ? 'low' : ''
}

/**
 * The used days of the matching balance rows of a year, by month, January
 * first: what the leave charts of one's own balance show.
 *
 * @param rows the balance rows, of every year
 * @param year the year
 * @param matches which rows to count
 */
export function usedByMonth(rows: BalanceRow[], year: number, matches: (row: BalanceRow) => boolean): number[] {
	const months = new Array<number>(12).fill(0)
	for (const row of rows) {
		if (row.year !== year || !matches(row)) {
			continue
		}
		row.usedByMonth?.forEach((days, month) => {
			months[month] = (months[month] ?? 0) + days
		})
	}
	return months
}

/**
 * The used days of the matching balance rows of a year, as the balance rings
 * count them: leave over New Year counts in the year its balance charges, not
 * in the months it falls in like {@link usedByMonth}.
 *
 * @param rows the balance rows, of every year
 * @param year the year
 * @param matches which rows to count
 */
export function usedInYear(rows: BalanceRow[], year: number, matches: (row: BalanceRow) => boolean): number {
	return rows.filter((row) => row.year === year && matches(row)).reduce((sum, row) => sum + row.used, 0)
}
