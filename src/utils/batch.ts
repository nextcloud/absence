/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BatchChanges, CarryOverPolicy, NameMatch, UserRef } from '../types/index.ts'

/** The change cards of the batch changes page, each switched on or off */
export interface BatchForm {
	allowance: { on: boolean, year: number, days: number | string }
	adjustment: { on: boolean, year: number, days: number | string, note: string, proRata: boolean }
	region: { on: boolean, code: string }
	carryOver: { on: boolean, policy: CarryOverPolicy | 'company', cap: number | string, expiry: string }
}

/**
 * The lines of a pasted list: a column copied from a spreadsheet keeps its
 * first cell per row. Blank lines and repeats are left out.
 *
 * @param text the pasted text
 */
export function pastedLines(text: string): string[] {
	const seen = new Set<string>()
	const lines: string[] = []
	for (const row of text.split(/\r?\n/)) {
		const line = row.split('\t')[0]!.trim()
		if (line !== '' && !seen.has(line.toLowerCase())) {
			seen.add(line.toLowerCase())
			lines.push(line)
		}
	}
	return lines
}

/**
 * The people a match found: the exact and close ones, unless HR set a close
 * one aside, and the candidate picked for each line that fits several. Each
 * person once.
 *
 * @param matches what the server matched
 * @param picks by line, the uid picked for an ambiguous one, '' for a close one set aside
 */
export function matchedPeople(matches: NameMatch[], picks: Record<string, string>): UserRef[] {
	const people = new Map<string, UserRef>()
	for (const match of matches) {
		const person = match.status === 'exact' || (match.status === 'close' && picks[match.line] !== '')
			? match.candidates[0]
			: match.candidates.find((candidate) => candidate.uid === picks[match.line])
		if (person) {
			people.set(person.uid, person)
		}
	}
	return [...people.values()]
}

/**
 * The changes the switched on cards make, null while none is or one is not
 * filled in. The server checks them again.
 *
 * @param form the cards
 */
export function batchChanges(form: BatchForm): BatchChanges | null {
	const changes: BatchChanges = {}
	if (form.allowance.on) {
		const days = Number(form.allowance.days)
		if (form.allowance.days === '' || !Number.isInteger(days) || days < 0) {
			return null
		}
		changes.allowance = { year: form.allowance.year, days }
	}
	if (form.adjustment.on) {
		const days = Number(form.adjustment.days)
		if (!Number.isInteger(days) || days === 0 || form.adjustment.note.trim() === '') {
			return null
		}
		changes.adjustment = { year: form.adjustment.year, days, note: form.adjustment.note.trim(), proRata: form.adjustment.proRata }
	}
	if (form.region.on) {
		if (form.region.code === '') {
			return null
		}
		changes.region = form.region.code
	}
	if (form.carryOver.on) {
		const { policy, cap, expiry } = form.carryOver
		if (policy === 'company') {
			changes.carryOver = { policy }
		} else if (policy === 'capped') {
			const limit = Number(cap)
			if (cap === '' || !Number.isInteger(limit) || limit < 0) {
				return null
			}
			changes.carryOver = { policy, cap: limit, expiry }
		} else {
			changes.carryOver = { policy, cap: null, expiry: policy === 'none' ? '' : expiry }
		}
	}
	return Object.keys(changes).length ? changes : null
}

/**
 * How well a pasted line fits the best person found, for the lines that do
 * not fit anyone fully.
 *
 * @param match a matched line
 * @return the percentage, or null when it fits fully or nobody
 */
export function matchFit(match: NameMatch): number | null {
	const best = Math.max(0, ...match.candidates.map((candidate) => candidate.score))
	return best === 0 || best >= 1 ? null : Math.round(best * 100)
}
