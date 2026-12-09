/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { BalanceRow, ProRataSuggestion } from '../types/index.ts'

/** The entitlement dialog's fields as typed */
export interface EntitlementForm {
	baseDays: string | number
	adjustmentDelta: string | number
	adjustmentNote: string
}

/** What saving the entitlement dialog sends */
interface EntitlementPayload {
	adjustmentNote: string
	baseDays?: number
	adjustmentDelta?: number
}

/**
 * What saving the entitlement dialog sends. The base days go along only when
 * they changed, and the adjustment only when one was entered, so saving one
 * never rewrites the other. Both are whole days (§3.3).
 *
 * @param form the fields as typed
 * @param storedBaseDays the base days before the dialog opened
 * @return null when the base days are not a number, or a changed figure is not a whole number
 */
export function entitlementPayload(form: EntitlementForm, storedBaseDays: number): EntitlementPayload | null {
	const baseDays = Number(form.baseDays)
	if (String(form.baseDays).trim() === '' || !Number.isFinite(baseDays)) {
		return null
	}
	const data: EntitlementPayload = { adjustmentNote: form.adjustmentNote }
	if (baseDays !== storedBaseDays) {
		if (!Number.isInteger(baseDays)) {
			return null
		}
		data.baseDays = baseDays
	}
	const delta = Number(form.adjustmentDelta)
	if (form.adjustmentDelta !== '' && !Number.isNaN(delta)) {
		if (!Number.isInteger(delta)) {
			return null
		}
		data.adjustmentDelta = delta
	}
	return data
}

/**
 * The pro rata figure after a contract change, when it differs from the
 * stored base: HR is pointed to it, never has it applied.
 *
 * @param suggestion The pro rata figure for the year, null when there is none
 * @param row The vacation balance row of that year, null when there is none
 */
export function proRataChange(suggestion: ProRataSuggestion | null, row: BalanceRow | null): ProRataSuggestion | null {
	return suggestion && row && suggestion.days !== row.baseDays ? suggestion : null
}
