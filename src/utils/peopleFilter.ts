/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { UserRef } from '../types/index.ts'

/**
 * The managers to filter by: everybody who manages someone in the list, once, by name.
 *
 * @param rows the employees, with their manager
 */
export function managerOptions(rows: { manager: UserRef | null }[]): UserRef[] {
	const managers = new Map<string, UserRef>()
	for (const { manager } of rows) {
		if (manager && manager.uid !== '') {
			managers.set(manager.uid, manager)
		}
	}
	return [...managers.values()].sort((a, b) => a.displayName.localeCompare(b.displayName))
}

/**
 * The region codes to filter by: each country anybody is in, followed by its
 * regions anybody is in, so DE keeps everyone in Germany and DE-BY only Bavaria.
 *
 * @param rows the employees, with their region code ('' for none)
 */
export function regionOptions(rows: { regionCode: string }[]): string[] {
	const codes = new Set<string>()
	for (const { regionCode } of rows) {
		if (regionCode !== '') {
			codes.add(regionCode.split('-')[0]!)
			codes.add(regionCode)
		}
	}
	return [...codes].sort()
}

/**
 * Query parameters of the values that filter something: empty ones are left out.
 *
 * @param values the parameters, some empty
 */
export function filterQuery(values: Record<string, string | number | null | undefined>): Record<string, string> {
	const query: Record<string, string> = {}
	for (const [key, value] of Object.entries(values)) {
		if (value !== null && value !== undefined && value !== '') {
			query[key] = String(value)
		}
	}
	return query
}
