/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { EmployeeBalanceRow } from '../types/index.ts'

import { describe, expect, it } from 'vitest'
import { unplannedVacation } from './unplannedVacation.ts'

function row(uid: string, available: number | null, entitlement: number | null, countsAgainstBalance = true): EmployeeBalanceRow {
	return { employeeUid: uid, displayName: uid, available, entitlement, countsAgainstBalance } as EmployeeBalanceRow
}

describe('unplannedVacation', () => {
	it('lists everybody with days left, most days first, and flags who has more than half left', () => {
		const rows = unplannedVacation([row('few', 3, 30), row('many', 20, 30), row('half', 15, 30)])
		expect(rows.map((r) => [r.employeeUid, r.significant])).toEqual([['many', true], ['half', true], ['few', false]])
	})

	it('keeps more than ten: the page shows the first ten until "Show all"', () => {
		const rows = unplannedVacation(Array.from({ length: 14 }, (_, i) => row(`p${i}`, i + 1, 30)))
		expect(rows).toHaveLength(14)
	})

	it('leaves out nothing to take, no entitlement and types that count against nothing', () => {
		expect(unplannedVacation([row('none', 0, 30), row('noEntitlement', 5, 0), row('unpaid', 5, 30, false), row('missing', null, null)])).toEqual([])
	})
})
