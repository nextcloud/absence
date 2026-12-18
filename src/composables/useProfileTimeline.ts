/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Ref } from 'vue'
import type { TimelineEntry } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { ref, watch } from 'vue'
import api from '../services/api.ts'
import { serverMessage } from '../utils/errors.ts'
import { latestOnly } from '../utils/latest.ts'

/**
 * Someone's timeline of a year, loaded again when the year changes. An answer
 * for a year the viewer already left is dropped.
 *
 * @param uid whose timeline
 * @param year the year the events happened in
 */
export function useProfileTimeline(uid: Ref<string>, year: Ref<number>) {
	const entries = ref<TimelineEntry[]>([])
	const loading = ref(true)
	const error = ref<string | null>(null)
	const startLoad = latestOnly()

	/**
	 * Load the timeline of the chosen year
	 */
	async function load(): Promise<void> {
		const isLatest = startLoad()
		loading.value = true
		error.value = null
		try {
			const loaded = await api.getTimeline(uid.value, year.value)
			if (isLatest()) {
				entries.value = loaded
			}
		} catch (e) {
			if (isLatest()) {
				entries.value = []
				error.value = serverMessage(e) || t('absence', 'Could not load the timeline')
			}
		} finally {
			if (isLatest()) {
				loading.value = false
			}
		}
	}

	watch([uid, year], load, { immediate: true })

	return { entries, loading, error }
}
