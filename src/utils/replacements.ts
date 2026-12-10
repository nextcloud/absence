/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { UserRef } from '../types/index.ts'

import { dayBefore, toIso } from './dates.ts'

/** A row of the replacement list: who, and the day they take over. The first takes over on the first day of the leave. */
export interface ReplacementDraft {
	person: UserRef | null
	/** 'YYYY-MM-DD', null on the first row */
	firstDay: string | null
}

/** The days a replacement covers, 'YYYY-MM-DD' */
export interface CoveredDays {
	first: string
	last: string
}

/**
 * The day after, 'YYYY-MM-DD'.
 *
 * @param iso the day, 'YYYY-MM-DD'
 */
function dayAfter(iso: string): string {
	const date = new Date(iso + 'T12:00:00')
	date.setDate(date.getDate() + 1)
	return toIso(date)
}

/**
 * The days each row covers: from the day it takes over to the day before the
 * next one does, the last one to the end of the leave. Null for a row whose
 * day is missing or out of order, and for the row before it, which then has
 * no last day.
 *
 * @param startIso the first day of the leave
 * @param endIso the last day of the leave
 * @param drafts the rows, in the order they cover
 */
export function coveredDays(startIso: string, endIso: string, drafts: ReplacementDraft[]): (CoveredDays | null)[] {
	const firsts = drafts.map((draft, index) => index === 0 ? startIso : draft.firstDay)
	const fits = firsts.map((first, index) => first !== null && first <= endIso && (index === 0 || (firsts[index - 1] !== null && first > (firsts[index - 1] as string))))
	return firsts.map((first, index) => {
		if (!fits[index]) {
			return null
		}
		if (index === firsts.length - 1) {
			return { first: first as string, last: endIso }
		}
		return fits[index + 1] ? { first: first as string, last: dayBefore(firsts[index + 1] as string) } : null
	})
}

/**
 * Whether the rows make a plan the server takes: a person on each, each day
 * after the one before and within the leave, and two people in a row different.
 *
 * @param startIso the first day of the leave
 * @param endIso the last day of the leave
 * @param drafts the rows, in the order they cover
 */
export function replacementsFit(startIso: string, endIso: string, drafts: ReplacementDraft[]): boolean {
	return coveredDays(startIso, endIso, drafts).every((days) => days !== null)
		&& drafts.every((draft, index) => draft.person !== null && (index === 0 || draft.person.uid !== drafts[index - 1]!.person?.uid))
}

/**
 * The day a new row takes over at first: the day after the last row took
 * over, null when that is past the end of the leave.
 *
 * @param startIso the first day of the leave
 * @param endIso the last day of the leave
 * @param drafts the rows, in the order they cover
 */
export function nextTakeOver(startIso: string, endIso: string, drafts: ReplacementDraft[]): string | null {
	const last = drafts.length > 1 ? drafts.at(-1)!.firstDay : startIso
	if (last === null) {
		return null
	}
	const day = dayAfter(last)
	return day <= endIso ? day : null
}
