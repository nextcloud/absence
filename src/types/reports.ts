/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { JsonMap } from './common.ts'

/** Approved days of one leave type in a trends range. */
export interface TrendsByType {
	typeId: number
	/** Falls back to the id as a string when the type no longer exists. */
	typeLabel: string
	typeColor: string
	typeIcon: string
	days: number
}

/** GET /ocs/v2.php/apps/absence/api/v1/reports/trends (HR only), from ReportService::trends(). */
export interface Trends {
	/** Approved working days per 'YYYY-MM', by start month; months without any are left out. */
	byMonth: JsonMap<number>
	byType: TrendsByType[]
	total: number
}

/** A leave type counted as sickness in the sick-leave report. */
export interface SickLeaveType {
	id: number
	key: string
	label: string
	color: string
	icon: string
}

export interface SickLeaveRow {
	employeeUid: string
	displayName: string
	days: number
	episodes: number
	longestEpisode: number
	/** End date of the latest episode, null without any. */
	lastDate: string | null
}

export interface SickLeaveTotals {
	/** Employees in the report, with or without sick leave. */
	employees: number
	/** Employees with at least one sick day. */
	affected: number
	days: number
	episodes: number
}

/** GET /ocs/v2.php/apps/absence/api/v1/reports/sick-leave (HR only), from ReportService::sickLeaveReport(). */
export interface SickLeaveReport {
	year: number
	/** Empty when no type matches, so there is nothing to report on. */
	types: SickLeaveType[]
	rows: SickLeaveRow[]
	totals: SickLeaveTotals
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/reports/balances and the CSV at GET /ocs/v2.php/apps/absence/api/v1/export/balances. */
export interface BalancesReportParams extends Partial<PeopleFilterValues> {
	year?: number | null
	/** Gid to restrict the report to. */
	group?: string | null
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/reports/trends. Both 'YYYY-MM-DD'. */
export interface TrendsParams extends Partial<PeopleFilterValues> {
	from: string
	to: string
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/reports/sick-leave. */
export interface SickLeaveParams extends Partial<PeopleFilterValues> {
	year?: number | null
	group?: string | null
	/** Count this leave type instead of the one keyed 'sick'. */
	typeId?: number | null
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/reports/insights. */
export interface InsightsParams {
	year?: number | null
}

interface ManagerApprovalStats {
	managerUid: string
	name: string
	decided: number
	escalated: number
	medianHours: number | null
}

export interface ApprovalHealth {
	decided: number
	medianHours: number | null
	p95Hours: number | null
	/** Share of requests that were escalated, 0..1. */
	escalationRate: number
	escalatedCount: number
	needingDecision: number
	/** Slowest median first, top 10. */
	perManager: ManagerApprovalStats[]
}

/** An employee among the most sick days of the Insights tab. */
export interface InsightsSickLeaveRow {
	employeeUid: string
	name: string
	/** Separate sick leave absences in the year. */
	absences: number
	days: number
}

interface UtilizationRate {
	used: number
	entitlement: number
	/** used / entitlement, 0..1 (can exceed 1 when overdrawn). */
	rate: number
}

interface TeamUtilization extends UtilizationRate {
	name: string
}

/** Somebody who has not had a break in a while. */
export interface NeglectedRow {
	employeeUid: string
	name: string
	lastLeaveDate: string | null
	/** Null when there was no break within the last year. */
	daysSince: number | null
}

export interface Utilization {
	company: UtilizationRate
	perTeam: TeamUtilization[]
	neglected: NeglectedRow[]
}

interface TeamLiability {
	name: string
	outstanding: number
	carryOverExposure: number
}

export interface Liability {
	outstanding: number
	carryOverExposure: number
	/** 'YYYY-MM-DD' the carry-over expires, null when it does not. */
	expiryDate: string | null
	perTeam: TeamLiability[]
}

/** GET /ocs/v2.php/apps/absence/api/v1/reports/insights (HR only), from InsightsService::getInsights(). */
export interface Insights {
	year: number
	approval: ApprovalHealth
	/** Most days first, top 10. */
	sickLeave: InsightsSickLeaveRow[]
	utilization: Utilization
	liability: Liability
}

/** Who HR's lists and exports are narrowed to, each optional: see PeopleFilter on the server. */
export interface PeopleFilterValues {
	/** A group id */
	group: string | null
	/** A manager's uid: their direct reports */
	manager: string | null
	/** A region code; a country such as 'DE' keeps its regions */
	region: string | null
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/export/requests besides the range. */
export interface RequestsExportFilter extends Partial<PeopleFilterValues> {
	employeeUid?: string | null
	typeId?: number | null
	/** One status, or several separated by commas */
	status?: string | null
}

/** One person off sick today, from SickLeaveService::offSickToday(): GET /ocs/v2.php/apps/absence/api/v1/sick/today. */
export interface SickToday {
	requestId: number
	employeeUid: string
	employeeName: string
	typeId: number
	startDate: string
	endDate: string
	/** No end date yet: it runs on until somebody says they are back. */
	openEnded: boolean
	/** Whether a doctor's note is attached; null for a manager, documents stay with the person and HR. */
	/** Whether a doctor's note was provided to HR; the file stays with the person and HR */
	hasNote: boolean
}
