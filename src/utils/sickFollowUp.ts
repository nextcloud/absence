/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveRequest } from '../types/index.ts'

import { SICK_KEY } from './sickReport.ts'

/** What can be done about sick leave once it is reported (§5.6) */
export interface SickFollowUps {
	/** Say the person is back */
	back: boolean
	/** Make it longer, or let it run on */
	extend: boolean
	/** Say open-ended sick leave still goes on */
	confirm: boolean
}

/**
 * Whether a leave type is sick leave or one of its categories.
 *
 * @param type the leave type, null when withheld
 */
export function isSickLeaveType(type: { key?: string, parentKey?: string | null } | null | undefined): boolean {
	return !!type && (type.key === SICK_KEY || type.parentKey === SICK_KEY)
}

/**
 * What the viewer may do about this sick leave. Mirrors SickLeaveService: the
 * person, their manager and HR follow it up, only the manager and HR confirm,
 * and nobody confirms their own.
 *
 * @param request the leave
 * @param type its type, null when withheld
 * @param session who is looking
 * @param session.uid their user id
 * @param session.isHr whether they are HR
 */
export function sickFollowUps(
	request: Pick<LeaveRequest, 'status' | 'employeeUid' | 'managerUid' | 'openEnded'>,
	type: { key?: string, parentKey?: string | null } | null | undefined,
	session: { uid: string | null, isHr?: boolean },
): SickFollowUps {
	const none = { back: false, extend: false, confirm: false }
	if (request.status !== 'APPROVED' || !isSickLeaveType(type) || !session.uid) {
		return none
	}
	const own = request.employeeUid === session.uid
	const manager = request.managerUid === session.uid
	const followsUp = own || manager || !!session.isHr
	return {
		// Only without an end date: dated sick leave ends on its own
		back: followsUp && request.openEnded,
		extend: followsUp,
		confirm: request.openEnded && !own && (manager || !!session.isHr),
	}
}
