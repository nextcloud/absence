/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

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
 * The adjustment that brings a year to what the contract gives (§6.6), so the
 * base stays the yearly default the following years start from. An
 * adjustment already going the same way counts towards it: a joiner's cut is
 * offered once, and one for another reason, like a community day, stays out
 * of it.
 *
 * @param proRataDays what the contract gives for the year
 * @param baseDays the base days
 * @param adjustment the adjustment stored so far
 * @return the days to adjust by, 0 when nothing is left to adjust
 */
export function proRataAdjustment(proRataDays: number, baseDays: number, adjustment: number): number {
	const cut = proRataDays - baseDays
	const sameWay = cut < 0 ? Math.min(adjustment, 0) : Math.max(adjustment, 0)
	return Math.abs(sameWay) >= Math.abs(cut) ? 0 : cut - sameWay
}

/** What the year gives and leaves once the typed change is saved */
export interface EntitlementOutcome {
	entitlement: number
	available: number
}

/**
 * What the year gives and what is left once the typed base days and
 * adjustment are saved. Both add to the figures shown, which already hold the
 * stored base days and adjustments.
 *
 * @param form the fields as typed
 * @param storedBaseDays the base days before the dialog opened
 * @param entitlement what the year gives now, null for types that count against nothing
 * @param available what is left now
 * @return null when nothing that changes the figures is typed in, or it is not a number
 */
export function entitlementOutcome(form: EntitlementForm, storedBaseDays: number, entitlement: number | null, available: number | null): EntitlementOutcome | null {
	if (entitlement === null || available === null) {
		return null
	}
	const baseDays = String(form.baseDays).trim() === '' ? storedBaseDays : Number(form.baseDays)
	const delta = String(form.adjustmentDelta).trim() === '' ? 0 : Number(form.adjustmentDelta)
	const change = (baseDays - storedBaseDays) + delta
	if (!Number.isFinite(change) || change === 0) {
		return null
	}
	return { entitlement: entitlement + change, available: available + change }
}
