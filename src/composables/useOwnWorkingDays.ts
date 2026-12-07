/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Ref } from 'vue'
import type { HolidayRecord } from '../types/index.ts'

import { computed, ref, watch } from 'vue'
import api from '../services/api.ts'
import { useSessionStore } from '../stores/session.ts'
import { countWorkingDays, parseWeekdays } from '../utils/dates.ts'
import { formatRegionCode, makeHolidayChecker } from '../utils/holidays.ts'
import { missingYears } from '../utils/holidayYears.ts'

/**
 * The working days of the signed-in person between two dates: their working
 * weekdays without their public holidays. The holidays load in the background,
 * the count works on weekdays alone until they are there.
 *
 * @param startIso the first day
 * @param endIso the last day
 */
export function useOwnWorkingDays(startIso: Ref<string | null>, endIso: Ref<string | null>) {
	const session = useSessionStore().session
	const weekdays = parseWeekdays(session.workWeekdays || '1,2,3,4,5')
	const code = formatRegionCode(session.holidayCountry ?? '', session.holidayRegion ?? '')
	const loadedYears = new Set<number>()
	const holidays = ref<HolidayRecord[]>([])

	const isHoliday = computed(() => makeHolidayChecker(holidays.value))

	const workingDays = computed(() => startIso.value && endIso.value && endIso.value >= startIso.value
		? countWorkingDays(startIso.value, endIso.value, weekdays, isHoliday.value)
		: 0)

	watch([startIso, endIso], async () => {
		const years = missingYears(startIso.value, endIso.value, loadedYears)
		if (years.length === 0) {
			return
		}
		// Marked before the answer, so both dates changing at once ask once
		years.forEach((year) => loadedYears.add(year))
		try {
			holidays.value = [...holidays.value, ...await api.listApplyingHolidays(code, `${Math.min(...years)}-01-01`, `${Math.max(...years)}-12-31`)]
		} catch {
			// Counted on weekdays alone; the next change of dates asks again
			years.forEach((year) => loadedYears.delete(year))
		}
	}, { immediate: true })

	return { workingDays }
}
