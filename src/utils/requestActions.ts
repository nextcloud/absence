/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { RequestStatus } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { WAITING } from './decision.ts'

/**
 * Whether a request in this status waits for a decision.
 *
 * @param status the request's status
 */
export function isDecidable(status: RequestStatus): boolean {
	return WAITING.includes(status)
}

/**
 * Whether a request in this status can still be edited or cancelled: not once
 * it was declined or cancelled.
 *
 * @param status the request's status
 */
export function isModifiable(status: RequestStatus): boolean {
	return !['REJECTED', 'CANCELLED'].includes(status)
}

/**
 * Whether a request in this status opens in the edit form: not while its
 * withdrawal waits for a decision.
 *
 * @param status the request's status
 */
export function canEditStatus(status: RequestStatus): boolean {
	return ['PENDING', 'ESCALATED', 'APPROVED'].includes(status)
}

/**
 * Whether the cancel button applies: a withdrawal waiting for a decision is
 * not cancelled by the person again, only HR cancels it outright.
 *
 * @param status the request's status
 * @param hrOverride whether HR cancels outright (§5.6)
 */
export function canCancel(status: RequestStatus, hrOverride: boolean): boolean {
	return isModifiable(status) && (status !== 'WITHDRAWAL_PENDING' || hrOverride)
}

/**
 * HR cancelling somebody else's leave, or their own HR-recorded leave, takes
 * effect immediately, with no withdrawal-approval step (§5.6). Mirrors the
 * same condition in `RequestService::cancel`.
 *
 * @param session who is looking
 * @param session.uid their user id
 * @param session.isHr whether they are HR
 * @param employeeUid whose request it is
 * @param hrRecorded whether HR recorded it, rather than it being requested
 */
export function isHrOverride(session: { uid: string | null, isHr?: boolean }, employeeUid: string, hrRecorded: boolean): boolean {
	return !!session.isHr && (employeeUid !== session.uid || hrRecorded)
}

/**
 * What the cancel button says: approved leave of one's own is withdrawn, which
 * needs an approval; HR cancels outright.
 *
 * @param status the request's status
 * @param hrOverride whether HR cancels it outright
 */
export function cancelLabel(status: RequestStatus, hrOverride: boolean): string {
	if (status === 'APPROVED' && !hrOverride) {
		return t('absence', 'Request withdrawal')
	}
	return hrOverride ? t('absence', 'Cancel absence') : t('absence', 'Cancel request')
}

/**
 * Approved leave of one's own that is already over: taken leave is locked for
 * the employee, only HR changes it. Mirrors `PermissionService::canModify`.
 *
 * @param request the request
 * @param request.status its status
 * @param request.endDate its last day, 'YYYY-MM-DD'
 * @param request.employeeUid whose it is
 * @param uid who is looking
 * @param today today, 'YYYY-MM-DD'
 */
export function isTakenLeaveOfOwn(request: { status: RequestStatus, endDate: string, employeeUid: string }, uid: string | null, today: string): boolean {
	return request.status === 'APPROVED' && request.employeeUid === uid && request.endDate < today
}

/**
 * What the inline confirmation asks before a cancel. Nothing is undone by a
 * second click: a cancelled request has to be asked for again, and a withdrawal
 * waits for a decision.
 *
 * @param status the request's status
 * @param hrOverride whether HR cancels it outright
 * @param employee whose leave it is, by name
 */
export function cancelQuestion(status: RequestStatus, hrOverride: boolean, employee: string): string {
	if (hrOverride) {
		return t('absence', 'Cancel this absence for {employee}? They are notified, and it is removed from the calendars. The record itself is kept, marked cancelled.', { employee }, undefined, { escape: false, sanitize: false })
	}
	if (status === 'APPROVED') {
		return t('absence', 'Withdraw this leave? Your manager is asked to agree, and it stays booked until then.')
	}
	return t('absence', 'Cancel this request? Your manager is told.')
}

/**
 * The quiet line the sidebar shows once a cancel went through, read from the
 * status the request is in now. Empty for any other status.
 *
 * @param status the request's status after the cancel
 * @param hrOverride whether HR cancelled it outright
 * @param employee whose leave it is, by name
 */
export function cancelOutcome(status: RequestStatus, hrOverride: boolean, employee: string): string {
	if (status === 'WITHDRAWAL_PENDING') {
		return t('absence', 'Withdrawal requested. The leave stays booked until it is approved.')
	}
	if (status !== 'CANCELLED') {
		return ''
	}
	return hrOverride
		? t('absence', 'Cancelled. {employee} is notified.', { employee }, undefined, { escape: false, sanitize: false })
		: t('absence', 'Cancelled. Your manager is told.')
}
