/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Ref } from 'vue'
import type { Coverage } from '../types/index.ts'

import { onBeforeUnmount, ref, watch } from 'vue'
import api from '../services/api.ts'
import { latestOnly } from '../utils/latest.ts'

/**
 * Who else on my team is off during the picked dates (§8), fetched as the
 * dates change, debounced: they move a lot while a picker is being dragged.
 * Answers overtaken by a newer range are discarded.
 *
 * @param startIso the first day picked, 'YYYY-MM-DD'
 * @param endIso the last day picked
 * @param applies whether the coverage means anything for this request
 * @return the coverage, null while there is none to show
 */
export function useTeamCoverage(startIso: Ref<string | null>, endIso: Ref<string | null>, applies: Ref<boolean>): Ref<Coverage | null> {
	const coverage = ref<Coverage | null>(null)
	const startLoad = latestOnly()
	let timer: ReturnType<typeof setTimeout> | undefined

	/**
	 * Load who else on my team is off during the picked dates.
	 */
	async function load() {
		if (!applies.value || !startIso.value || !endIso.value || endIso.value < startIso.value) {
			coverage.value = null
			return
		}
		const isLatest = startLoad()
		try {
			const data = await api.getCoverage(startIso.value, endIso.value, 'team')
			if (isLatest()) {
				coverage.value = data
			}
		} catch {
			// Advisory only: a failed lookup must never stand between somebody and
			// their holiday, so it just leaves the hint out.
			if (isLatest()) {
				coverage.value = null
			}
		}
	}

	watch([startIso, endIso], () => {
		clearTimeout(timer)
		timer = setTimeout(() => load(), 350)
	})

	onBeforeUnmount(() => clearTimeout(timer))

	return coverage
}
