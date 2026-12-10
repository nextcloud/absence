/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Ref } from 'vue'
import type { LeaveRequest, UserRef } from '../types/index.ts'

import { computed, onBeforeUnmount, ref, watch } from 'vue'
import api from '../services/api.ts'
import { latestOnly } from '../utils/latest.ts'
import { replacementSuggestions } from '../utils/people.ts'

/**
 * Distinct colleagues used as replacement in someone's past requests, newest first.
 *
 * @param requests the requests to look through
 * @param uid whose requests count
 */
export function pastReplacements(requests: LeaveRequest[], uid: string): UserRef[] {
	const seen = new Set<string>()
	const list: UserRef[] = []
	const own = requests.filter((request) => request.employeeUid === uid).sort((a, b) => b.id - a.id)
	for (const request of own) {
		for (const replacement of request.replacements) {
			if (!seen.has(replacement.uid)) {
				seen.add(replacement.uid)
				list.push({ uid: replacement.uid, displayName: replacement.displayName })
			}
		}
	}
	return list
}

/** Whose absence it is, as the suggestions need it */
interface SuggestionContext {
	/** Whose absence it is: they cannot be their own replacement */
	subjectUid: Ref<string | null>
	isOwnLeave: Ref<boolean>
	/** The colleagues they chose before, offered on their own leave */
	past: Ref<UserRef[]>
}

/**
 * Who the replacement pickers offer before anything is typed: the colleagues
 * chosen before, then the teammates of the person whose absence it is (§5.1).
 *
 * @param context whose absence it is
 */
export function useReplacementSuggestions(context: SuggestionContext) {
	const { subjectUid, isOwnLeave, past } = context
	const teammates = ref<UserRef[]>([])
	const startLoad = latestOnly()

	const suggestions = computed(() => replacementSuggestions({
		past: isOwnLeave.value ? past.value : [],
		teammates: teammates.value,
		selected: null,
		subjectUid: subjectUid.value,
	}))

	/**
	 * The teammates of the person whose absence this is: mine, or for HR the
	 * employee's. Only the last person picked lands.
	 */
	async function loadTeammates() {
		const isLatest = startLoad()
		teammates.value = []
		const uid = subjectUid.value
		if (!uid) {
			return
		}
		try {
			const list = await api.teammates(isOwnLeave.value ? undefined : uid)
			if (isLatest()) {
				teammates.value = list
			}
		} catch {
			// Suggestions only: typing still searches the whole company.
		}
	}

	watch(subjectUid, loadTeammates, { immediate: true })

	return { suggestions }
}

/** One replacement picker: who is picked, and the days they cover */
interface PickerContext {
	selected: Ref<UserRef | null>
	/** Whose absence it is: they cannot be their own replacement */
	subjectUid: Ref<string | null>
	suggestions: Ref<UserRef[]>
	/** The first and last day they cover, 'YYYY-MM-DD' */
	firstIso: Ref<string | null>
	lastIso: Ref<string | null>
}

/**
 * A replacement picker of the request form: what it offers (typed search
 * results, else the suggestions) and whether the one picked is off on the
 * days they cover.
 *
 * @param context who is picked, and when they cover
 */
export function useReplacementPicker(context: PickerContext) {
	const { selected, subjectUid, suggestions, firstIso, lastIso } = context
	// The search results while at least two letters are typed, null otherwise.
	const results = ref<UserRef[] | null>(null)
	const loading = ref(false)
	// Whether the picked replacement is off on the days they cover, checked as they change.
	const away = ref(false)
	const startAwayLoad = latestOnly()
	let awayTimer: ReturnType<typeof setTimeout> | undefined

	const options = computed<UserRef[]>(() => {
		if (results.value) {
			return results.value
		}
		const picked = selected.value
		return picked && !suggestions.value.some((person) => person.uid === picked.uid) ? [picked, ...suggestions.value] : suggestions.value
	})

	/**
	 * Search the colleague who covers the absence.
	 *
	 * @param query what was typed into the picker
	 */
	async function onSearch(query: string) {
		if (!query || query.length < 2) {
			results.value = null
			return
		}
		loading.value = true
		try {
			const users = await api.searchUsers(query)
			// A person can't be their own replacement.
			results.value = users.filter((u) => u.uid !== subjectUid.value)
		} catch {
			results.value = []
		} finally {
			loading.value = false
		}
	}

	/**
	 * Check whether the picked replacement is off on any of the days they cover.
	 */
	async function loadAway() {
		const replacement = selected.value
		const isLatest = startAwayLoad()
		if (!replacement || !firstIso.value || !lastIso.value || lastIso.value < firstIso.value) {
			return
		}
		try {
			const answer = await api.isAway(replacement.uid, firstIso.value, lastIso.value)
			if (isLatest()) {
				away.value = answer.away === true
			}
		} catch {
			// Advisory only, like the coverage note: a failed check leaves the warning out.
		}
	}

	// Debounced like the coverage note: the dates move a lot while a picker is being dragged.
	watch([selected, firstIso, lastIso], () => {
		away.value = false
		clearTimeout(awayTimer)
		awayTimer = setTimeout(() => loadAway(), 350)
	}, { immediate: true })

	onBeforeUnmount(() => clearTimeout(awayTimer))

	return { options, loading, away, onSearch }
}
