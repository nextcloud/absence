import type { JsonMap } from './common.ts'
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { PeopleFilterValues } from './reports.ts'
import type { RequestStatus } from './requests.ts'

/** What colleagues see of an absence, whatever its leave type: "Vacation", "Sick" or "Absent". */
export type ShownAs = 'vacation' | 'sick' | 'absent'

/** Whose absences to show: the caller's team, or everyone (HR only). */
export type CoverageScope = 'team' | 'company'

/** One absence in a coverage or calendar range. */
export interface CoverageEvent {
	requestId: number
	employeeUid: string
	displayName: string
	/** Null when the viewer may not see the leave type: anybody's but their own, their reports' or, for HR, everyone's; a confidential type for anyone but HR. */
	typeId: number | null
	/** What colleagues see, for when typeId is null. */
	shownAs: ShownAs
	/** Never REJECTED or CANCELLED. */
	status: RequestStatus
	/** 'YYYY-MM-DD', like end. */
	start: string
	end: string
}

/** GET /ocs/v2.php/apps/absence/api/v1/coverage, from CoverageService::getCoverage(). */
export interface Coverage {
	events: CoverageEvent[]
	/** Approved absences per 'YYYY-MM-DD'; days without any are left out. */
	byDate: JsonMap<number>
	maxConcurrent: number
	/** Configured maximum of concurrent absences, 0 when disabled. */
	threshold: number
	conflict: boolean
}

/** Coverage of the other team members while a request runs, from CoverageService::getRequestCoverage(). */
export interface RequestCoverage extends Coverage {
	/** Peak concurrency if the request were approved. */
	projectedPeak: number
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/coverage and GET /ocs/v2.php/apps/absence/api/v1/calendar. */
export interface CoverageParams extends Partial<PeopleFilterValues> {
	/** 'YYYY-MM-DD'. */
	from: string
	to: string
	/** 'team' by default, and for a non-HR caller asking for 'company'. */
	scope?: CoverageScope
}

/** A public holiday of someone on the timeline. */
export interface PersonHoliday {
	/** 'YYYY-MM-DD'. */
	date: string
	label: string
}

/** GET /ocs/v2.php/apps/absence/api/v1/calendar. */
export interface CalendarResponse {
	events: CoverageEvent[]
	/** The whole team by name, also without an absence; empty for the company scope. */
	people: { uid: string, displayName: string }[]
	/** By uid, for the people shown who have any in the range. */
	holidays: JsonMap<PersonHoliday[]>
}
