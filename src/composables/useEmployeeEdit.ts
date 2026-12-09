/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Ref } from 'vue'
import type { BalanceRow, Profile } from '../types/index.ts'

import { ref } from 'vue'
import api from '../services/api.ts'

/**
 * What HR's employee editor shows of one person: the profile (region code,
 * contract, carry-over rule) and the leave days of the year.
 *
 * @param uid the person
 * @param year the year of the leave days
 */
export function useEmployeeEdit(uid: string, year: number): {
	profile: Ref<Profile | null>
	balances: Ref<BalanceRow[]>
	load: () => Promise<void>
} {
	const profile = ref<Profile | null>(null)
	const balances = ref<BalanceRow[]>([])

	/**
	 * Loads everything again, after any part was saved. Errors go to the caller.
	 */
	async function load(): Promise<void> {
		const [loaded, balance] = await Promise.all([api.getProfile(uid), api.getEmployeeBalance(uid, year)])
		profile.value = loaded
		balances.value = balance.balances.filter((row) => row.countsAgainstBalance)
	}

	return { profile, balances, load }
}
