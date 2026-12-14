/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Group } from './common.ts'

export type CarryOverPolicy = 'none' | 'capped' | 'unlimited'

/** The app settings by config key, from ConfigService::getAdminConfig(). */
export interface SettingsValues {
	/** Gid of the group whose members have the HR role. */
	hr_group: string
	/** Gid of the group whose members count as employees, '' while none is chosen. */
	employees_group: string
	/** Annual leave of a full-time year, in working days. */
	default_entitlement: number
	/** Days before an unanswered request is escalated to HR. */
	escalation_window_days: number
	/** Days before escalation that the manager is reminded. */
	reminder_lead_days: number
	carryover_policy: CarryOverPolicy
	/** Most days carried over under the 'capped' policy. */
	carryover_cap: number
	/** 'MM-DD' in the new year when carried-over days expire, '' for never. */
	carryover_expiry: string
	/** Concurrent team absences from which a coverage warning shows, 0 to disable. */
	max_concurrent_absences: number
	/** Calendar days of notice expected for a request, 0 to disable the warning. */
	notice_period_days: number
	caldav_personal: boolean
	caldav_shared: boolean
	holidays_everyone_edits: boolean
	/** Whether colleagues and other apps may see sick leave as "Sick", unless the person hides theirs; otherwise "Absent". */
	colleagues_see_sick_leave: boolean
	/** Whether employees may report their own sick leave, booked at once without approval. */
	sick_self_report: boolean
	/** How many days back employees may report their own sick leave. */
	sick_report_days_back: number
	/** Every how many days the manager and HR confirm open-ended sick leave goes on, 0 for never. */
	sick_confirm_days: number
	/** Weeks of sick leave within 12 months after which HR and the manager are told, 0 for never. */
	sick_alert_weeks: number
	/** Whether emails quote reasons and comments; otherwise they say what happened and link to the request. */
	mail_quote_text: boolean
	/** A link starting with http(s):// or /, '' for none. */
	handbook_url: string
	hr_handbook_url: string
	/** Full years after its end that leave is deleted, 0 for never. */
	leave_retention_years: number
	/** Full years after their contract end that a former employee's data is deleted, 0 for never. */
	former_employee_retention_years: number
	/** Comma-separated ids of the apps that may read the working time percentage, sorted; '' for none. */
	working_time_apps: string
	/** Whether people on approved leave get a status and an out-of-office that say so, and their contract days in their working hours. */
	presence_sync: boolean
}

export type SettingsKey = keyof SettingsValues

/**
 * The settings as a form sends them. ConfigService::normalizeAdminValues()
 * reads a number written as text, and refuses what is not valid for the key.
 */
export type SettingsInput = {
	[K in SettingsKey]?: SettingsValues[K] | (SettingsValues[K] extends boolean ? never : string | number)
}

/**
 * GET and PUT /ocs/v2.php/apps/absence/api/v1/settings and POST /ocs/v2.php/apps/absence/api/v1/settings/groups/{kind}, from
 * SettingsService::get(). HR and admins only.
 */
export interface Settings {
	values: SettingsValues
	/** Every group of the instance, by name. */
	groups: Group[]
	/** Null while no employees group is configured. */
	employeesCount: number | null
	/** The enabled apps besides Absence, by name: the choices for working_time_apps. */
	apps: OtherApp[]
}

/** An enabled app of the instance. */
export interface OtherApp {
	id: string
	name: string
}

/**
 * Body of PUT /ocs/v2.php/apps/absence/api/v1/settings: only the keys to change. Only admins may change
 * hr_group. The server takes whole numbers and floats as numeric strings too,
 * but booleans must be booleans.
 */
export interface SettingsUpdateData {
	values: SettingsInput
}

/** The {kind} of POST /ocs/v2.php/apps/absence/api/v1/settings/groups/{kind} (admins only): which group to create and choose. */
export type SettingsGroupKind = 'hr' | 'employees'

/** Query of GET /ocs/v2.php/apps/absence/api/v1/settings/employees-preview. */
export interface EmployeesPreviewParams {
	/** Gid of an existing group; the server answers 422 for '' or an unknown one. */
	group: string
}

export interface EmployeesPreviewSide {
	count: number
	/** Display names of the first three, by uid. */
	names: string[]
}

/** GET /ocs/v2.php/apps/absence/api/v1/settings/employees-preview: who leaves and who joins the employees if the group changed. */
export interface EmployeesPreview {
	leaving: EmployeesPreviewSide
	joining: EmployeesPreviewSide
}

/** A change of the default vacation days typed in the settings, not saved yet. */
export interface DefaultEntitlementChange {
	from: number
	to: number
}

/** One person in GET /ocs/v2.php/apps/absence/api/v1/entitlements/default-preview: somebody the new default would change. */
export interface DefaultPreviewRow {
	uid: string
	displayName: string
	/** Their days for the year as they stand. */
	current: number
	/** The new default for their working days: the base the following years start from (§6.6). */
	proposed: number
	/** Added to their adjustment of the year for the months outside their contract, 0 for none. */
	adjustment: number
	/** Their stored days match neither the old default nor its share for their contract. */
	setByHand: boolean
	/** The average days a week they work in the year. */
	daysPerWeek: number
	/** Contract start, 'YYYY-MM-DD', null for none. */
	start: string | null
	/** Contract end, 'YYYY-MM-DD', null for none. */
	end: string | null
}

/** GET /ocs/v2.php/apps/absence/api/v1/entitlements/default-preview: whose days a new default would change from a year on. */
export interface DefaultPreview {
	year: number
	/** By display name, without the caller. */
	rows: DefaultPreviewRow[]
	/** How many keep their days. */
	unchanged: number
	/** The caller's own days would change: somebody else from HR changes those. */
	ownSkipped: boolean
}

/** Who gets a new default: the people to update from a year on, null for new employees only. */
export type DefaultEntitlementChoice = { year: number, uids: string[] } | null
