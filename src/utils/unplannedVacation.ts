/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { EmployeeBalanceRow } from '../types/index.ts'

/** Somebody with vacation still to take */
export interface VacationRow {
	employeeUid: string
	displayName: string
	available: number
	entitlement: number
	/** More than half of the entitlement is still unplanned */
	significant: boolean
}

/** How many the statistics page shows before "Show all" */
export const UNPLANNED_PREVIEW = 10

/**
 * Who still has vacation to take, most days first: the list HR scans to
 * nudge people before the year ends. "Available" (not merely remaining):
 * days that are neither taken nor booked as pending, i.e. genuinely
 * unplanned. Rows with more than half the entitlement unplanned are
 * flagged as significant.
 *
 * @param rows the balance report
 */
export function unplannedVacation(rows: EmployeeBalanceRow[]): VacationRow[] {
	return rows
		.flatMap((row) => {
			const available = row.available ?? 0
			const entitlement = row.entitlement ?? 0
			if (!row.countsAgainstBalance || !(entitlement > 0) || !(available > 0)) {
				return []
			}
			return [{
				employeeUid: row.employeeUid,
				displayName: row.displayName,
				available,
				entitlement,
				significant: available >= entitlement / 2,
			}]
		})
		.sort((a, b) => b.available - a.available)
}
