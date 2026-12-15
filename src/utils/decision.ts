/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveRequestDetail, RequestStatus } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'

/** The statuses that wait for a decision, the ones the Approvals queues list */
export const WAITING: RequestStatus[] = ['PENDING', 'ESCALATED', 'WITHDRAWAL_PENDING']

/**
 * The request the sidebar moves on to once one of the queue is decided: the one
 * after it in the order listed, else the one before it, else none and the
 * queue is done. Null too for a request the queue does not list.
 *
 * @param queue the ids of the requests listed, in the order shown
 * @param decided the request just decided
 */
export function nextInQueue(queue: number[], decided: number): number | null {
	const at = queue.indexOf(decided)
	if (at === -1) {
		return null
	}
	// A request can be listed twice, in the team queue and among the escalated ones
	const after = queue.slice(at + 1).find((id) => id !== decided)
	if (after !== undefined) {
		return after
	}
	const before = queue.slice(0, at).reverse().find((id) => id !== decided)
	return before ?? null
}

/**
 * How long a request has waited for a decision, in calendar days of the viewer.
 *
 * @param since when it was requested, ISO 8601
 * @param now the current time
 */
export function waitingFor(since: string, now: Date): string {
	const asked = new Date(since)
	const days = Math.round((startOfDay(now) - startOfDay(asked)) / 86400000)
	if (days < 1) {
		return t('absence', 'Requested today')
	}
	return n('absence', 'Waiting %n day', 'Waiting %n days', days)
}

/**
 * @param date a point in time
 */
function startOfDay(date: Date): number {
	return new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime()
}

/** Where a request opened from a link shows, with the request in the sidebar */
export type RequestRoute = { name: 'profile' } | { name: 'profile-of', params: { uid: string } } | { name: 'team' }

/**
 * The page to show behind a request opened from a link: the profile of the
 * person it is for, or the Team view for a viewer who may not see that profile.
 * A profile is open to the person, their manager and HR, like their balance.
 *
 * @param request the request, as its detail is served to the viewer
 * @param session the viewer
 * @param session.uid the viewer's user id
 * @param session.isHr whether the viewer is in HR
 */
export function requestRoute(
	request: Pick<LeaveRequestDetail, 'employeeUid' | 'managerUid'>,
	session: { uid: string | null, isHr?: boolean },
): RequestRoute {
	if (request.employeeUid === session.uid) {
		return { name: 'profile' }
	}
	if (session.isHr || request.managerUid === session.uid) {
		return { name: 'profile-of', params: { uid: request.employeeUid } }
	}
	return { name: 'team' }
}
