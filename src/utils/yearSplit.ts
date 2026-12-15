/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Leave across New Year: it takes what is left of the year it starts in, and
 * the rest from the next year (§3.4). A year without days keeps it all.
 */

/** How the days of leave across New Year are shared between both years */
export interface YearShare {
	/** Counted in the year the leave starts in */
	kept: number
	/** Counted in the next year */
	moved: number
}

/**
 * Whether a range runs over New Year.
 *
 * @param startIso 'YYYY-MM-DD'
 * @param endIso 'YYYY-MM-DD'
 */
export function crossesNewYear(startIso: string | null, endIso: string | null): boolean {
	// Also false while the range is incomplete or ends before it starts
	return startIso !== null && endIso !== null && startIso.slice(0, 4) < endIso.slice(0, 4)
}

/**
 * The share the server makes, from the days still available in the first
 * year before this leave.
 *
 * @param available days left in the year the leave starts in
 * @param days working days of the leave
 * @param entitlement days of the year the leave starts in: none keeps it all there
 */
export function shareAcrossNewYear(available: number, days: number, entitlement: number): YearShare {
	if (entitlement <= 0) {
		return { kept: days, moved: 0 }
	}
	const kept = Math.max(0, Math.min(days, available))
	return { kept, moved: days - kept }
}
