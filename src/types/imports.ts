/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { UserRef } from './common.ts'
import type { CarryOverRuleValues, ContractPeriod } from './employees.ts'
import type { HolidayDescription } from './holidays.ts'

/**
 * Body of the three JSON imports: POST /ocs/v2.php/apps/absence/api/v1/holidays/import, /ocs/v2.php/apps/absence/api/v1/import/leave
 * and /ocs/v2.php/apps/absence/api/v1/employees/json. `json` is the list as text, so the server can name
 * the line of a mistake.
 */
export interface JsonImportData {
	json: string
	/**
	 * Only check and say what would change. When left out the holiday and leave
	 * imports write (false) but the employees import does not (true): always send it.
	 */
	dryRun?: boolean
}

/**
 * POST /ocs/v2.php/apps/absence/api/v1/holidays/import (HR only), from HolidayService::plan(): what would
 * be added with dryRun, what was added without. An invalid entry fails the
 * whole import with a 422 that names up to 20 of them, one per line.
 */
export interface HolidayImportResult {
	new: HolidayDescription[]
	/** Entries skipped because the region already has a holiday on that date. */
	existing: number
}

export interface LeaveImportPerson {
	uid: string
	name: string
	/** Entries that are added for this person. */
	entries: number
	days: number
	/** Entries skipped as already in the app or repeated in the list. */
	skipped: number
}

export interface LeaveImportError {
	/** 1-based position in the list. */
	entry: number
	/** The `user` of the entry as written, '' when it has none. */
	user: string
	message: string
}

/**
 * POST /ocs/v2.php/apps/absence/api/v1/import/leave (HR only), from LeaveImportService::preview(). With
 * dryRun `errors` lists every invalid entry; without it the server answers 422
 * while there is one, so `errors` is then always empty.
 */
export interface LeaveImportResult {
	entries: number
	days: number
	skipped: number
	/** By name. Includes people whose entries were all skipped. */
	people: LeaveImportPerson[]
	errors: LeaveImportError[]
}

/** GET /ocs/v2.php/apps/absence/api/v1/employees/json (HR only). */
export interface EmployeesJsonExport {
	/** The employees as formatted JSON text, ready to edit. */
	json: string
	count: number
}

export interface EmployeeJsonRegionChange {
	field: 'region'
	before: string | null
	after: string | null
}

/** The first or last day of employment, 'YYYY-MM-DD'. */
export interface EmployeeJsonDateChange {
	field: 'start' | 'end'
	before: string | null
	after: string | null
}

export interface EmployeeJsonContractChange {
	field: 'contract'
	before: ContractPeriod[]
	after: ContractPeriod[]
}

/** The annual leave base days of one year. */
export interface EmployeeJsonVacationChange {
	field: 'vacation'
	year: number
	/** What the balance counts with, the default when no row is stored */
	before: number
	after: number
	/** Whether a row is stored for that year */
	stored: boolean
}

/** What is added to or taken from the vacation days of one year, with why. */
export interface EmployeeJsonAdjustmentChange {
	field: 'adjustment'
	year: number
	before: number
	after: number
	note: string
}

/** The person's own carry-over rule, null for the company setting. */
export interface EmployeeJsonCarryOverChange {
	field: 'carryOver'
	before: CarryOverRuleValues | null
	after: CarryOverRuleValues | null
}

export type EmployeeJsonFieldChange = EmployeeJsonRegionChange
	| EmployeeJsonDateChange
	| EmployeeJsonContractChange
	| EmployeeJsonVacationChange
	| EmployeeJsonAdjustmentChange
	| EmployeeJsonCarryOverChange

export interface EmployeeJsonChange {
	user: string
	name: string
	/** Line of the entry in the text, null when it could not be located. */
	line: number | null
	fields: EmployeeJsonFieldChange[]
}

export interface EmployeeJsonProblem {
	line: number | null
	/** 1-based position of the entry, null for a problem with the list as a whole. */
	entry: number | null
	message: string
}

/**
 * POST /ocs/v2.php/apps/absence/api/v1/employees/json (HR only), from EmployeeJsonService (psalm type
 * Plan): what would change with dryRun, what changed without. With dryRun a
 * wrong entry empties `changes` and fills `errors`; without it the server
 * answers 422 instead, so `errors` is then always empty.
 */
export interface EmployeesJsonPlan {
	changes: EmployeeJsonChange[]
	/** Employees in the list whose data stays as it is. */
	unchanged: number
	errors: EmployeeJsonProblem[]
	/** What the review compared, to send back on apply: the server answers 409 if it changed since. Null while an entry is wrong. */
	fingerprint: string | null
}

/**
 * POST /ocs/v2.php/apps/absence/api/v1/employees/match (HR only): who one pasted line names. Exact
 * for the account or the same words as its name, close when one name fits
 * clearly best (an initial, a typo), ambiguous when several fit about as well
 * (at most 5 listed to pick one), missing when none does.
 */
export interface NameMatch {
	line: string
	status: 'exact' | 'close' | 'ambiguous' | 'missing'
	candidates: MatchCandidate[]
}

/** Someone a pasted line may name, with how well it fits them from 0 to 1 (1: the same words). */
export interface MatchCandidate extends UserRef {
	score: number
}

/**
 * What POST /ocs/v2.php/apps/absence/api/v1/employees/batch changes for each employee it names (§6.5a).
 * The answer is an {@link EmployeesJsonPlan}, like the employees import.
 */
export interface BatchChanges {
	/** The vacation days of a year, which the following years start from */
	allowance?: { year: number, days: number }
	/** Added to each person's adjustment; with proRata, their share of the year */
	adjustment?: { year: number, days: number, note: string, proRata: boolean }
	region?: string
	carryOver?: { policy: 'company' } | CarryOverRuleValues
}
