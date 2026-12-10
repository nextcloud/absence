/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow, Coverage } from '../types/index.ts'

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
	replacement: unknown
	/** The colleague who takes over, null when the first covers it all */
	secondReplacement: unknown
	/** 'YYYY-MM-DD', the day the second takes over */
	handoverIso: string | null
	reason: string
}

/**
 * Whether the form holds all a request needs: a type, both dates, some working
 * days, the employee when HR records it, a replacement when one is required,
 * a handover day within the leave for a second one, and the note when the
 * type asks for one.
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
	if (form.replacementRequired && !form.replacement) {
		return false
	}
	if (form.secondReplacement && !handoverFits(form.startIso, form.endIso, form.handoverIso)) {
		return false
	}
	return !(form.type.requiresNote && form.reason.trim() === '')
}

/**
 * Whether the second replacement takes over on a day of the leave after its first.
 *
 * @param startIso the first day of the leave
 * @param endIso the last day of the leave
 * @param handoverIso the day the second takes over
 */
export function handoverFits(startIso: string, endIso: string, handoverIso: string | null): boolean {
	return handoverIso !== null && handoverIso > startIso && handoverIso <= endIso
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
