/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveRequest, LeaveType, RequestCreateData, RequestUpdateData } from '../types/index.ts'

/** What the request form holds when it is submitted */
export interface RequestFormValues {
	/** The picked type, or the confidential category picked under sick leave */
	typeId: number
	/** 'YYYY-MM-DD' */
	startDate: string
	/** 'YYYY-MM-DD' */
	endDate: string
	workingDays: number
	reason: string
	/** Left out when the form does not show the flag */
	disability?: boolean
	/** Whether the picked type asks who covers */
	asksReplacement: boolean
	/** Who covers, in the order they do: the first from the first day, each next one from its firstDay */
	replacements: { uid: string, firstDay: string | null }[]
}

/**
 * Who covers, as the API takes it: one person as replacementUid, several as
 * the replacements list. Nobody is '' for an edit, left out of a new request.
 *
 * @param asksReplacement whether the picked type asks who covers
 * @param picked who covers, as the form has them
 */
function coverage(asksReplacement: boolean, picked: RequestFormValues['replacements']): Pick<RequestCreateData, 'replacementUid' | 'replacements'> {
	const replacements = asksReplacement ? picked : []
	if (replacements.length > 1) {
		return { replacements: replacements.map(({ uid, firstDay }, index) => index === 0 || !firstDay ? { uid } : { uid, firstDay }) }
	}
	return { replacementUid: replacements[0]?.uid ?? '' }
}

/**
 * The leave types a picker of the request form offers: the ones given, and the
 * type of the request being edited when it was disabled since.
 *
 * @param offered the enabled types the picker lists
 * @param types every leave type the viewer knows
 * @param request the request being edited, null for a new one
 */
export function offeredLeaveTypes(offered: LeaveType[], types: LeaveType[], request: Pick<LeaveRequest, 'typeId'> | null): LeaveType[] {
	const disabled = request === null ? undefined : types.find((type) => type.id === request.typeId && !type.enabled)
	return disabled ? [...offered, disabled] : offered
}

/**
 * The body that creates a request from the form.
 *
 * @param form what the form holds
 * @param employeeUid whose absence HR records, null for the user's own
 */
export function requestCreation(form: RequestFormValues, employeeUid: string | null): RequestCreateData {
	const { asksReplacement, replacements, ...values } = form
	const creation: RequestCreateData = { ...values, ...coverage(asksReplacement, replacements) }
	if (creation.replacementUid === '') {
		delete creation.replacementUid
	}
	if (employeeUid) {
		creation.employeeUid = employeeUid
	}
	return creation
}

/**
 * The body that saves the form onto the request being edited. The type is only
 * sent when it was changed, and the replacements always are: '' removes the stored one.
 *
 * @param form what the form holds
 * @param request the request being edited
 */
export function requestChanges(form: RequestFormValues, request: Pick<LeaveRequest, 'typeId'>): RequestUpdateData {
	const { typeId, asksReplacement, replacements, ...values } = form
	const changes: RequestUpdateData = { ...values, ...coverage(asksReplacement, replacements) }
	if (typeId !== request.typeId) {
		changes.typeId = typeId
	}
	return changes
}
