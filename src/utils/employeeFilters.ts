/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { EmployeeRow } from '../types/employees.ts'

export type EmployeeFilterId = 'all' | 'missing' | 'missingContract' | 'missingVacation' | 'partTime' | 'startsOrLeaves' | 'disabled'

type Row = Pick<EmployeeRow, 'disabled' | 'missing' | 'partTime' | 'startsOrLeaves'>

/** Which rows each chip of HR's employees list keeps. Disabled accounts only show under their own filter: they are former employees, mostly. */
export const employeeFilters: Record<EmployeeFilterId, (row: Row) => boolean> = {
	all: (row) => !row.disabled,
	missing: (row) => !row.disabled && row.missing.length > 0,
	// The contract periods and the start date are both set in the contract editor
	missingContract: (row) => !row.disabled && (row.missing.includes('contract') || row.missing.includes('start')),
	missingVacation: (row) => !row.disabled && row.missing.includes('vacation'),
	partTime: (row) => !row.disabled && row.partTime,
	startsOrLeaves: (row) => !row.disabled && row.startsOrLeaves,
	disabled: (row) => row.disabled,
}
