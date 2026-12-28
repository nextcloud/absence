/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow, Coverage } from '../types/index.ts'
import type { ReplacementDraft } from './replacements.ts'

import { t } from '@nextcloud/l10n'
import { replacementsFit } from './replacements.ts'
import { isSickLeaveType } from './sickFollowUp.ts'

/**
 * The balance a request draws on: its type in the year the leave starts. The
 * balances run newest year first, so the first row of the type could be next
 * year's. Without a row for that year (booking far ahead) there is no preview
 * rather than a wrong one.
 *
 * @param balances the current user's balances, every year
 * @param typeId the leave type picked
 * @param startIso the first day, 'YYYY-MM-DD'
 */
export function balanceRowFor(balances: BalanceRow[], typeId: number, startIso: string): BalanceRow | null {
	const year = parseInt(startIso.slice(0, 4), 10)
	return balances.find((b) => b.typeId === typeId && b.year === year && b.entitlement !== null) || null
}

/**
 * The days still free to book once the request is counted, to one decimal.
 *
 * @param row the balance the request draws on
 * @param workingDays the days asked for
 */
export function projectedAvailable(row: Pick<BalanceRow, 'available'>, workingDays: number): number {
	return Math.round(((row.available ?? 0) - workingDays) * 10) / 10
}

/**
 * Whether the request takes more days than are free to book. Only for a type
 * that counts against the balance.
 *
 * @param row the balance the request draws on, null without one
 * @param countsAgainstBalance whether the type counts against the balance
 * @param workingDays the days asked for
 */
export function wouldGoNegative(row: Pick<BalanceRow, 'available'> | null, countsAgainstBalance: boolean, workingDays: number): boolean {
	return row !== null && countsAgainstBalance && projectedAvailable(row, workingDays) < 0
}

/**
 * The share of the entitlement still free once the request is counted, 0 to 100.
 *
 * @param row the balance the request draws on
 * @param projected the days free once the request is counted
 */
export function availablePercent(row: Pick<BalanceRow, 'entitlement'>, projected: number): number {
	if (!row.entitlement) {
		return 0
	}
	return Math.max(0, Math.min(100, (projected / row.entitlement) * 100))
}

/** What the request form holds, as far as sending it goes */
interface RequestFormState {
	type: { requiresNote: boolean } | null
	startIso: string | null
	endIso: string | null
	workingDays: number
	/** HR records the absence for somebody, who must be picked */
	hrMode: boolean
	employee: unknown
	replacementRequired: boolean
	/** Who covers, in the order they do */
	replacements: ReplacementDraft[]
	reason: string
}

/**
 * Whether the form holds all a request needs: a type, both dates, some working
 * days, the employee when HR records it, a replacement when one is required,
 * each next one with a person and a day in order, and the note when the type
 * asks for one.
 *
 * @param form the form
 */
export function canSubmitRequest(form: RequestFormState): boolean {
	if (!form.type || !form.startIso || !form.endIso || form.workingDays <= 0) {
		return false
	}
	if (form.hrMode && !form.employee) {
		return false
	}
	if (form.replacementRequired && !form.replacements[0]?.person) {
		return false
	}
	if (form.replacements.length > 1 && !replacementsFit(form.startIso, form.endIso, form.replacements)) {
		return false
	}
	return !(form.type.requiresNote && form.reason.trim() === '')
}

/**
 * The colleagues off during the picked dates, once each: two requests of the
 * same person are still one absence. Neither the requester nor the request
 * being edited count.
 *
 * @param coverage the team's absences in the range, null before it loaded
 * @param uid the requester
 * @param requestId the request being edited, null for a new one
 */
export function colleaguesOff(coverage: Pick<Coverage, 'events'> | null, uid: string | null, requestId: number | null): string[] {
	const others = (coverage?.events ?? []).filter((ev) => ev.employeeUid !== uid && ev.requestId !== requestId)
	return [...new Set(others.map((ev) => ev.displayName))]
}

/**
 * Whether the request form shows who of the team is off. Only for one's own
 * leave: the coverage endpoint answers for the requester's team. Never for
 * sick leave: nobody chooses when to be ill, and a note that the team is thin
 * would only put people off reporting it.
 *
 * @param form what the form is for
 * @param form.hrMode whether HR records it for an employee
 * @param form.subjectUid whose leave it is
 * @param form.uid the requester
 * @param form.type the picked leave type, null before one is picked
 */
export function showsTeamCoverage(form: { hrMode: boolean, subjectUid: string | null, uid: string | null, type: { key?: string, parentKey?: string | null } | null }): boolean {
	return !form.hrMode && form.subjectUid === form.uid && !isSickLeaveType(form.type)
}

/**
 * Whether one more absence reaches the team's limit of concurrent absences,
 * the same arithmetic the manager sees when deciding
 * (CoverageService::getRequestCoverage). Never without a limit.
 *
 * @param coverage the team's absences in the range, null before it loaded
 */
export function coverageTight(coverage: Pick<Coverage, 'maxConcurrent' | 'threshold'> | null): boolean {
	if (!coverage || !coverage.threshold) {
		return false
	}
	return coverage.maxConcurrent + 1 >= coverage.threshold
}

/**
 * The hint in the reason field. Somebody asking for their own leave writes to
 * their manager; HR recording or correcting somebody's leave writes for the record.
 *
 * @param ownRequest whether the person is asking for their own leave
 * @param required whether the leave type requires a reason
 */
export function reasonPlaceholder(ownRequest: boolean, required: boolean): string {
	if (ownRequest) {
		return required ? t('absence', 'A short note for your manager') : t('absence', 'Optional note for your manager')
	}
	return required ? t('absence', 'A short note for the record') : t('absence', 'Optional note for the record')
}
