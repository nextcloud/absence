/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { BalanceRow } from './balances.ts'
import type { UserRef } from './common.ts'
import type { RequestEventType } from './requests.ts'
import type { CarryOverPolicy } from './settings.ts'

/** A working pattern from a date on, from EmployeeService (psalm type Period). */
export interface ContractPeriod {
	/** 'YYYY-MM-DD' the pattern starts to apply. */
	from: string
	/** ISO weekdays (Mon=1..Sun=7), sorted and unique. */
	weekdays: number[]
	/** Contract percentage 1..100, null when HR entered none. */
	percent: number | null
}

/**
 * Someone's contract, from EmployeeService::getContract() (psalm type Contract).
 * Also the answer of PUT /ocs/v2.php/apps/absence/api/v1/profiles/{uid}/contract.
 */
export interface Contract {
	/** First day of employment 'YYYY-MM-DD', null when HR entered none. */
	start: string | null
	/** Last day of employment 'YYYY-MM-DD', null when open-ended or unknown. */
	end: string | null
	/** By start date. Empty while HR entered no working pattern. */
	periods: ContractPeriod[]
}

/** A period as sent: `percent` may be left out, the server stores null. */
export interface ContractPeriodData {
	/** 'YYYY-MM-DD'. A cleared date goes out as null and is refused with the message to show. */
	from: string | null
	weekdays: number[]
	percent?: number | null
}

/** Body of PUT /ocs/v2.php/apps/absence/api/v1/profiles/{uid}/contract (HR only). It replaces the whole contract. */
export interface ContractUpdateData {
	/** 'YYYY-MM-DD'; null or '' clears it. */
	start?: string | null
	end?: string | null
	periods?: ContractPeriodData[]
}

/** A carry-over rule (§6.2) without its start: the company setting, or one HR set for a person. */
export interface CarryOverRuleValues {
	policy: CarryOverPolicy
	/** Most days carried over, for 'capped'. Null in a person's rule that is not capped. */
	cap: number | null
	/** 'MM-DD' in the new year when carried-over days expire, '' for never. */
	expiry: string
}

/** The company carry-over setting (psalm type AbsenceCarryOverRule). */
export interface CarryOverRule extends CarryOverRuleValues {
	cap: number
}

/** The carry-over rule HR set for one person (psalm type AbsenceCarryOverOverride). */
export interface CarryOverOverride extends CarryOverRuleValues {
	/** The first year whose rollover and expiry follow it. */
	from: number
}

/**
 * Someone's carry-over rule next to the company setting (psalm type AbsenceProfileCarryOver).
 * Also the answer of PUT /ocs/v2.php/apps/absence/api/v1/profiles/{uid}/carryover.
 */
export interface ProfileCarryOver {
	/** Null while the person follows the company setting from the next rollover on. */
	override: CarryOverOverride | null
	company: CarryOverRule
	/** The year the next rollover carries days into: a change applies from there. */
	nextRollover: number
}

/** Body of PUT /ocs/v2.php/apps/absence/api/v1/profiles/{uid}/carryover (HR only). */
export interface CarryOverUpdateData {
	/** Null puts the person back on the company setting. */
	policy: CarryOverPolicy | null
	/** Whole days, for 'capped'. */
	cap?: number | null
	/** 'MM-DD' or '' for never, not for 'none'. */
	expiry?: string | null
}

/** A public holiday on a profile: only the day and its name. */
interface ProfileHoliday {
	/** 'YYYY-MM-DD'. */
	date: string
	label: string
}

/** The public holidays of the person's region code in the current year. */
export interface ProfileHolidays {
	year: number
	count: number
	/** The next two, by date. */
	upcoming: ProfileHoliday[]
	/** How many are still to come this year, today included. */
	remaining: number
}

export interface ProfileSickLeave {
	year: number
	days: number
	/** Number of sick leave records that start in the year. */
	times: number
}

/** The next approved leave of a counting type that has not ended yet. */
export interface ProfileNextLeave {
	id: number
	startDate: string
	endDate: string
	workingDays: number
}

interface ProfileChangeBase {
	/** Uid of who made the change, null for a change made from occ or, for a manager, without anyone signed in. */
	actor: string | null
	actorName: string | null
	/** ISO 8601 timestamp. */
	createdAt: string
}

export interface ProfileContractChange extends ProfileChangeBase {
	field: 'contract'
	before: Contract
	after: Contract
}

export interface ProfileRegionChange extends ProfileChangeBase {
	field: 'region'
	/** Region code such as 'DE-BY', '' for none. */
	before: string
	after: string
}

export interface ProfileManagerChange extends ProfileChangeBase {
	field: 'manager'
	/** The configured managers, the first one valid counts; a deleted account has an empty uid. */
	before: UserRef[]
	after: UserRef[]
}

export interface ProfileCarryOverChange extends ProfileChangeBase {
	field: 'carryover'
	/** Null for the company setting. */
	before: CarryOverOverride | null
	after: CarryOverOverride | null
}

/** One figure of someone's vacation days of a year, as a change left it. */
export interface ProfileEntitlementFigure {
	year: number
	typeId: number
	/** '' once the leave type is gone. */
	typeLabel: string
	figure: 'base_days' | 'carry_over_days' | 'manual_adjustment'
	days: number
}

export interface ProfileEntitlementChange extends ProfileChangeBase {
	field: 'entitlement'
	before: ProfileEntitlementFigure
	after: ProfileEntitlementFigure
}

/** One entry of someone's contract, carry-over rule, region code, manager and vacation days history, from ProfileService::history(). */
export type ProfileChange = ProfileContractChange | ProfileRegionChange | ProfileManagerChange | ProfileCarryOverChange | ProfileEntitlementChange

/** GET /ocs/v2.php/apps/absence/api/v1/profiles/{uid}, from ProfileService::get(). Served to the person, their manager and HR. */
export interface Profile {
	uid: string
	displayName: string
	/** Whether the viewer looks at their own profile. */
	self: boolean
	/** True for HR. */
	canEditContract: boolean
	/** The viewer is their manager and may adjust their days for a year (§6.1a). */
	canAdjust: boolean
	manager: UserRef | null
	/** IANA timezone from the person's Nextcloud settings, '' when unset. */
	timezone: string
	/** Whether the Contacts app is enabled for the viewer, so names can link to it. */
	contacts: boolean
	/** Holiday region code such as 'DE' or 'DE-BY', '' when the person set none. */
	regionCode: string
	/** The code they asked for, waiting for HR (§7.2); '' when none, or not for this viewer. */
	proposedRegion: string
	suggestedRegion: RegionSuggestion | null
	/** Whether the person's status shows sick leave as out of office; null unless it is their own profile and statuses are set. */
	sickAsOutOfOffice: boolean | null
	holidays: ProfileHolidays
	contract: Contract
	carryOver: ProfileCarryOver
	/** Null when sick leave is a confidential type and the viewer is not HR. */
	sick: ProfileSickLeave | null
	nextLeave: ProfileNextLeave | null
	/** Null for a manager: only the person and HR see the history. */
	history: ProfileChange[] | null
}

/** A country to offer when the region code is missing or looks wrong, never saved by itself (§7.2). */
export interface RegionSuggestion {
	code: string
	/** What points to it: the locale, the timezone, or both agreeing */
	from: 'locale' | 'timezone' | 'both'
}

/** What HR still has to complete for an employee: a person without a manager lacks nothing, their requests go to HR. */
export type EmployeeMissing = 'region' | 'contract' | 'start' | 'vacation'

/** One row of HR's employees list, from EmployeeListService::rows(). */
export interface EmployeeRow {
	uid: string
	displayName: string
	/** '' when the person set none. */
	regionCode: string
	/** The code they asked for, waiting for HR (§7.2); '' when none. */
	proposedRegion: string
	suggestedRegion: RegionSuggestion | null
	/** A country-only code while that country has regional holidays in the list. */
	regionIncomplete: boolean
	/** The account is disabled: somebody who left, kept for the records */
	disabled: boolean
	contract: Contract
	/** The working pattern in force today, or the first one while none has started; null without any. */
	current: ContractPeriod | null
	manager: UserRef | null
	/** The balance row of the type keyed 'annual' for the year, null when there is none. */
	annual: BalanceRow | null
	/** The year's rows of the types that count against a balance. */
	balances: BalanceRow[]
	/** Approved sick days that start in the year. */
	sickDays: number
	missing: EmployeeMissing[]
	partTime: boolean
	/** The contract starts or ends in the listed year. */
	startsOrLeaves: boolean
}

/** GET /ocs/v2.php/apps/absence/api/v1/employees (HR only), from EmployeeListService::list(). */
export interface EmployeeList {
	year: number
	/** Gid of the employees group, '' when none is configured. */
	employeesGroup: string
	/** Display name of the employees group, '' when none is configured. */
	employeesGroupName: string
	/** Whether the Contacts app is enabled for the viewer. */
	contacts: boolean
	rows: EmployeeRow[]
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/employees. Without a year the server takes the current one. */
export interface EmployeeListParams {
	year?: number | null
}

/** A result of GET /ocs/v2.php/apps/absence/api/v1/employees/search (guests excluded). */
export type EmployeeSearchResult = UserRef

/** Query of GET /ocs/v2.php/apps/absence/api/v1/employees/search. */
export interface EmployeeSearchParams {
	search: string
	/** 1..50, 20 by default. */
	limit?: number
}

/** Somebody without a complete holiday region code, from RegionReminderService (psalm type Person). */
export interface RegionReminderPerson {
	uid: string
	name: string
	/** The incomplete code they have, '' for none. */
	code: string
	/** A region of their country that has holidays, null without a code. */
	example: string | null
	/** ISO 8601 timestamp of the last reminder, null when never reminded. */
	remindedAt: string | null
}

/**
 * POST /ocs/v2.php/apps/absence/api/v1/employees/remind (HR only). With dryRun the plan, without it the
 * same shape for what was just sent.
 */
export interface RegionReminder {
	send: RegionReminderPerson[]
	/** Reminded within the last week, so left alone this time. */
	recent: RegionReminderPerson[]
}

/** Body of POST /ocs/v2.php/apps/absence/api/v1/employees/remind. dryRun is true when left out. */
export interface RegionReminderData {
	dryRun?: boolean
}

/** The fields every entry of a timeline has. */
interface TimelineEntryBase {
	/** ISO 8601 date and time */
	createdAt: string
	/** 'system' for the rollover and the jobs, null for an import. */
	actor: string | null
	actorName: string | null
}

export interface TimelineProfileEntry extends TimelineEntryBase {
	kind: 'profile'
	change: ProfileChange
}

export interface TimelineVacationEntry extends TimelineEntryBase {
	kind: 'vacation'
	/** The vacation year the figure belongs to. */
	year: number
	typeId: number
	typeLabel: string
	figure: ProfileEntitlementFigure['figure']
	oldValue: number
	newValue: number
	/** For HR only. */
	note: string | null
}

export interface TimelineRequestEntry extends TimelineEntryBase {
	kind: 'request'
	requestId: number
	eventType: RequestEventType
	typeLabel: string
	/** Sick leave or one of its categories */
	sickness: boolean
	startDate: string
	endDate: string
	detail: string | null
}

/** One entry of GET /ocs/v2.php/apps/absence/api/v1/profiles/{uid}/timeline, newest first. */
export type TimelineEntry = TimelineProfileEntry | TimelineVacationEntry | TimelineRequestEntry
