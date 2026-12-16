/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { RequestCoverage } from './coverage.ts'

export type RequestStatus = 'PENDING' | 'ESCALATED' | 'APPROVED' | 'REJECTED' | 'CANCELLED' | 'WITHDRAWAL_PENDING'

/** What a status chip shows: the status, or RECORDED for leave HR booked without an approval. */
export type ChipStatus = RequestStatus | 'RECORDED'

/**
 * Whose requests to list: the caller's own, those of the people who report to
 * them ('reports' and 'approvals' are the same list), or everyone (HR only).
 */
export type RequestScope = 'mine' | 'reports' | 'approvals' | 'hr'

/**
 * A request as stored, from LeaveRequest::jsonSerialize(). This is what
 * POST /ocs/v2.php/apps/absence/api/v1/requests answers with: no display names, nothing withheld.
 * Dates are 'YYYY-MM-DD', timestamps ISO 8601.
 */
export interface LeaveRequestRecord {
	id: number
	employeeUid: string
	/** The manager the request was made under, null when there was none: it went straight to HR. */
	managerUid: string | null
	typeId: number
	startDate: string
	endDate: string
	/** Entered by hand, in full days. */
	workingDays: number
	status: RequestStatus
	reason: string | null
	decidedBy: string | null
	decidedAt: string | null
	decisionComment: string | null
	/** Whether the request was ever escalated to HR, also after it was decided. */
	escalated: boolean
	/** HR-only flag for disability-related leave (§5.8). */
	disability: boolean
	/** The approved request this one edits, pending re-approval (§5.3). */
	supersedesId: number | null
	createdAt: string | null
	/** Sent back on approve and reject, so the server can tell the request changed meanwhile. */
	updatedAt: string | null
	/** Sick leave with no known end: it ends today, and moves on each day until the person is back (§5.6). */
	openEnded: boolean
}

/**
 * A request as served to a viewer: the list, update, cancel, approve and reject.
 * For a confidential request (§5.7) seen by anyone but HR the type and the free
 * text about it (reason, decisionComment) are null. The
 * disability flag is null for every non-HR viewer.
 */
export interface LeaveRequest extends Omit<LeaveRequestRecord, 'typeId' | 'disability'> {
	typeId: number | null
	disability: boolean | null
	employeeName: string
	/** Who covers from the first day, null when nobody does */
	replacementUid: string | null
	/** Only present when a replacement is set. */
	replacementName?: string
	/** Everyone who covers, in the order they do: one for the whole leave, or two who hand over */
	replacements: RequestReplacement[]
	/** Only present once somebody decided. */
	decidedByName?: string
	/** Only in a list asked for with `decision`, on the requests the viewer may decide and that wait for it. */
	decision?: RequestDecision
}

/** What a decider sees on a row of their queue. */
export interface RequestDecision {
	/** When the request, or for a withdrawal the withdrawal, was asked for. */
	waitingSince: string | null
	/** The days of the type left once approved; null for a type that counts against nothing. */
	availableAfter: number | null
	/** The display names of the other team members off on at least one of the days. */
	othersOff: string[]
}

/** A comment as stored, from RequestComment::jsonSerialize(): the answer of POST /ocs/v2.php/apps/absence/api/v1/requests/{id}/comments. */
export interface RequestCommentRecord {
	id: number
	requestId: number
	authorUid: string
	body: string
	createdAt: string | null
}

/** A comment in a request detail. */
export interface RequestComment extends RequestCommentRecord {
	authorName: string | null
}

export type RequestEventType = 'request_created'
	| 'request_updated'
	| 'request_edited_superseding'
	| 'request_hr_edited'
	| 'request_sick_rescheduled'
	| 'request_imported'
	| 'request_approved'
	| 'request_rejected'
	| 'request_cancelled'
	| 'request_restored'
	| 'request_escalated'
	| 'withdrawal_requested'
	| 'withdrawal_approved'
	| 'withdrawal_rejected'
	| 'comment_added'
	| 'disability_changed'

/** One entry of a request's history. 'disability_changed' entries are only served to HR. */
export interface RequestEvent {
	id: number
	requestId: number
	/** A uid, 'system' for background jobs, or null for an import run from occ and once the actor's account is deleted. */
	actorUid: string | null
	/** Null for 'system' and for an import run from occ; "Deleted account" once the actor's account is gone. */
	actorName: string | null
	eventType: RequestEventType
	/** English text written by the server, not translated. Reasons, notes and comments are only in HR's copy. */
	detail: string | null
	createdAt: string | null
}

/** From Attachment::jsonSerialize(). The file itself is at GET /ocs/v2.php/apps/absence/api/v1/attachments/{id}. */
export interface Attachment {
	id: number
	requestId: number
	/** Null once the uploader's account is deleted. */
	uploaderUid: string | null
	name: string
	mime: string
	/** In bytes. */
	size: number
	createdAt: string | null
}

/** Answer of DELETE /ocs/v2.php/apps/absence/api/v1/attachments/{id}. */
export interface AttachmentDeleted {
	deleted: true
}

/** The employee's balance for the request's type, in the year the request starts. */
export interface RequestBalance {
	year: number
	entitlement: number
	used: number
	pending: number
	remaining: number
	available: number
	/** Days of a leave over New Year taken from the following year, once the year it starts in is used up. */
	nextYear: number
	/** The following year's balance for a leave over New Year, null for leave within one year. */
	following: RequestYearBalance | null
}

/** The employee's balance for the request's type in one year. */
export interface RequestYearBalance {
	year: number
	used: number
	pending: number
	available: number
}

/** Warning that a request gives less notice than the configured period. */
export interface ShortNotice {
	/** Calendar days until the leave starts, negative once it has started. */
	days: number
	noticePeriod: number
}

/**
 * GET /ocs/v2.php/apps/absence/api/v1/requests/{id}, from RequestService::getDetail(). For a confidential
 * request seen by anyone but HR, comments, history and attachments are empty,
 * the can* flags are false, balance and shortNotice are null and coverage is absent.
 */
export interface LeaveRequestDetail extends Omit<LeaveRequest, 'decision'> {
	comments: RequestComment[]
	history: RequestEvent[]
	canDecide: boolean
	canModify: boolean
	/** Empty for anyone but HR and the employee. */
	attachments: Attachment[]
	canAttach: boolean
	/** Sick leave, for who may not open the doctor's note (the manager): whether it was provided to HR */
	noteProvided: boolean | null
	/** Null when the viewer may not see the employee's balance, or for a type without a ceiling. */
	balance: RequestBalance | null
	/** The working days the dates add up to, null where the count is not typed by hand or not visible. */
	countedDays: number | null
	/** Present when the viewer may decide. */
	coverage?: RequestCoverage
	/** Null when the viewer may not decide, or when there is nothing to warn about. */
	shortNotice: ShortNotice | null
	/** Who decides it and the last day of their leave, while a pending request waits for them. */
	managerAway: { name: string, until: string } | null
}

/** Query of GET /ocs/v2.php/apps/absence/api/v1/requests. */
export interface RequestListParams {
	scope?: RequestScope
	/** One status, or several separated by commas. */
	status?: string | null
	typeId?: number | null
	/** 'YYYY-MM-DD'. */
	from?: string | null
	to?: string | null
	/** Only read with scope 'hr'. */
	employeeUid?: string | null
	/** 1..500, 200 by default. */
	limit?: number
	offset?: number
	/** Add the `decision` of each request the caller may decide. */
	decision?: boolean
}

/** A colleague somebody covers for, and the days they do (§5.1) */
export interface Covering {
	employeeUid: string
	displayName: string
	/** 'YYYY-MM-DD' */
	firstDay: string
	/** 'YYYY-MM-DD' */
	lastDay: string
}

/** A colleague covering for a request, from one day to another */
export interface RequestReplacement {
	uid: string
	displayName: string
	/** 'YYYY-MM-DD' */
	firstDay: string
	/** 'YYYY-MM-DD' */
	lastDay: string
}

/** Body of POST /ocs/v2.php/apps/absence/api/v1/requests. */
export interface RequestCreateData {
	typeId: number
	startDate: string
	endDate: string
	workingDays?: number | null
	reason?: string | null
	/** HR records leave on behalf of this person. */
	employeeUid?: string | null
	replacementUid?: string | null
	/** Who covers when several take over from one another, in the order they do; takes the place of replacementUid */
	replacements?: { uid: string, firstDay?: string }[]
	disability?: boolean | null
	/** Sick leave with no known end, see LeaveRequestRecord.openEnded. */
	openEnded?: boolean | null
}

/**
 * Body of PUT /ocs/v2.php/apps/absence/api/v1/requests/{id}. Omitted or null fields are left unchanged;
 * send '' to clear reason or replacementUid, which also removes every replacement.
 */
export type RequestUpdateData = Partial<Omit<RequestCreateData, 'employeeUid'>>

/** Body of POST /ocs/v2.php/apps/absence/api/v1/requests/{id}/approve. */
export interface RequestApproveData {
	comment?: string | null
	/** The request's updatedAt as the decider saw it, required: the server answers 409 if it changed since. */
	updatedAt: string | null
}

/** Body of POST /ocs/v2.php/apps/absence/api/v1/requests/{id}/reject: the comment is required. */
export interface RequestRejectData {
	comment: string
	updatedAt: string | null
}

/** Body of POST /ocs/v2.php/apps/absence/api/v1/requests/{id}/comments. */
export interface RequestCommentData {
	body: string
}
