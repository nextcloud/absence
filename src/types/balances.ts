/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * One balance row per year and leave type, from BalanceService::buildRow().
 * Rows of confidential types (§5.7) are left out for anyone but HR.
 */
export interface BalanceRow {
	year: number
	typeId: number
	typeKey: string
	typeLabel: string
	typeColor: string
	typeIcon: string
	sortOrder: number
	countsAgainstBalance: boolean
	/** Null when no entitlement is stored yet (the default applies) and for types that count against nothing. */
	entitlementId: number | null
	baseDays: number
	carryOverDays: number
	manualAdjustment: number
	/** Null, like remaining and available, for types that count against nothing. */
	entitlement: number | null
	used: number
	pending: number
	remaining: number | null
	available: number | null
	/** Carried-over days the expiry would remove as things stand (§6.2); 0 when nothing is at risk, and on every year but the running one. */
	carryOverExpiring: number
	/** 'YYYY-MM-DD', null whenever carryOverExpiring is 0. */
	carryOverExpiryDate: string | null
	/** The used days by month, January first, as the balance counts them. Only in one's own balance. */
	usedByMonth?: number[]
}

/** GET /ocs/v2.php/apps/absence/api/v1/balance and GET /ocs/v2.php/apps/absence/api/v1/employees/{uid}/balance. */
export interface EmployeeBalance {
	employeeUid: string
	balances: BalanceRow[]
}

/** A year of GET /ocs/v2.php/apps/absence/api/v1/employees/{uid}/vacation-history, the newest first. */
export interface VacationYear {
	year: number
	baseDays: number
	/** Before what of it expired */
	carriedIn: number
	expired: number
	/** All adjustments of the year together */
	adjustment: number
	/** Each adjustment; the note only for HR, null for anyone else */
	adjustments: { days: number, note: string | null, date: string }[]
	used: number
	pending: number
	left: number | null
}

/** A row of GET /ocs/v2.php/apps/absence/api/v1/team/balances (the caller's direct reports) and GET /ocs/v2.php/apps/absence/api/v1/reports/balances (HR). */
export interface EmployeeBalanceRow extends BalanceRow {
	employeeUid: string
	displayName: string
}

/** A stored entitlement, from Entitlement::jsonSerialize(). */
export interface Entitlement {
	id: number
	employeeUid: string
	year: number
	typeId: number
	baseDays: number
	carryOverDays: number
	manualAdjustment: number
	/** baseDays + carryOverDays + manualAdjustment. */
	entitlement: number
}

export type EntitlementField = 'base_days' | 'carry_over_days' | 'manual_adjustment'

/** One change to an entitlement figure, from EntitlementEvent::jsonSerialize(). */
interface EntitlementEventRecord {
	id: number
	entitlementId: number
	employeeUid: string
	/** A uid, 'system' for the year rollover and the carry-over expiry, or null for a change made from occ and once the actor's account is deleted. */
	actorUid: string | null
	field: EntitlementField
	oldValue: number
	newValue: number
	/** newValue - oldValue, rounded to one decimal. */
	delta: number
	note: string | null
	createdAt: string | null
}

/** One entry of GET /ocs/v2.php/apps/absence/api/v1/entitlements/{id}/history (HR only). */
export interface EntitlementEvent extends EntitlementEventRecord {
	/** Null when actorUid is null or 'system'; "Deleted account" when no account has the uid. */
	actorName: string | null
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/balance, /ocs/v2.php/apps/absence/api/v1/team/balances and /ocs/v2.php/apps/absence/api/v1/employees/{uid}/balance. */
export interface BalanceParams {
	/** Without it: the current year, plus for the single-employee endpoints every year with entitlements or leave. */
	year?: number | null
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/entitlements (HR only). */
export interface EntitlementListParams {
	employeeUid: string
	year?: number | null
}

/** Body of PUT /ocs/v2.php/apps/absence/api/v1/entitlements/{id}. Null or omitted fields are left unchanged; adjustmentDelta adds to the manual adjustment. */
export interface EntitlementUpdateData {
	baseDays?: number | null
	carryOverDays?: number | null
	manualAdjustment?: number | null
	adjustmentDelta?: number | null
	adjustmentNote?: string | null
}

/** Body of POST /ocs/v2.php/apps/absence/api/v1/entitlements. */
export interface EntitlementCreateData extends EntitlementUpdateData {
	employeeUid: string
	year: number
	typeId: number
}

/** Answer of POST /ocs/v2.php/apps/absence/api/v1/entitlements/bulk. */
export interface EntitlementBulkResult {
	/** Number of employees whose entitlement was set. */
	affected: number
	/** The caller's own entitlement was left out: somebody else from HR changes it. */
	ownSkipped: boolean
}

/** GET /ocs/v2.php/apps/absence/api/v1/employees/{uid}/next-year: what the next year would give, if nothing else changes. */
export interface NextYearEstimate {
	year: number
	/** The base the rollover continues */
	baseDays: number
	/** What it would carry over from what is left now, under the rule of the next year */
	carryOverDays: number
	/** Both together */
	days: number
}

/** GET /ocs/v2.php/apps/absence/api/v1/entitlements/pro-rata: what the contract would give for a year. */
export interface ProRataSuggestion {
	/** The suggested base, rounded up to the next whole day. */
	days: number
	/** What a full year at full time gives: the default entitlement. */
	fullDays: number
	/** The months that count, 0 to 12. */
	months: number
	/** The average days a week over those months, 5 at most. */
	daysPerWeek: number
}
