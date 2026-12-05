/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Ref } from 'vue'
import type { UserRef } from '../types/index.ts'

import { computed, onBeforeUnmount, ref, watch } from 'vue'
import api from '../services/api.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { latestOnly } from '../utils/latest.ts'
import { replacementSuggestions } from '../utils/people.ts'

/** Who an absence is for and when, as the replacement picker needs it */
interface ReplacementContext {
	/** Whose absence it is: they cannot be their own replacement */
	subjectUid: Ref<string | null>
	isOwnLeave: Ref<boolean>
	needsReplacement: Ref<boolean>
	startIso: Ref<string | null>
	endIso: Ref<string | null>
}

/**
 * The replacement picker of the request form: the colleague picked, what it
 * offers (typed search results, else the colleagues chosen before and the
 * teammates) and whether the one picked is off during the picked dates.
 *
 * @param context who the absence is for and when
 */
export function useReplacementPicker(context: ReplacementContext) {
	const { subjectUid, isOwnLeave, needsReplacement, startIso, endIso } = context
	const requestsStore = useRequestsStore()
	const sessionStore = useSessionStore()

	const selected = ref<UserRef | null>(null)
	// The search results while at least two letters are typed, null otherwise.
	const results = ref<UserRef[] | null>(null)
	const loading = ref(false)
	// The absent person's teammates, offered before anything is typed (§5.1).
	const teammates = ref<UserRef[]>([])
	const startTeammatesLoad = latestOnly()
	// Whether the picked replacement is off during the picked dates, checked as they change.
	const away = ref(false)
	const startAwayLoad = latestOnly()
	let awayTimer: ReturnType<typeof setTimeout> | undefined

	const options = computed<UserRef[]>(() => results.value ?? replacementSuggestions({
		past: isOwnLeave.value ? pastReplacements() : [],
		teammates: teammates.value,
		selected: selected.value,
		subjectUid: subjectUid.value,
	}))

	/**
	 * Distinct colleagues used as replacement in the user's past requests, newest first.
	 *
	 * @return the colleagues, as options of the replacement picker
	 */
	function pastReplacements(): UserRef[] {
		const seen = new Set<string>()
		const list: UserRef[] = []
		const own = requestsStore.requests
			.filter((r) => r.employeeUid === sessionStore.session.uid && r.replacementUid)
			.sort((a, b) => b.id - a.id)
		for (const r of own) {
			const uid = r.replacementUid
			if (uid && !seen.has(uid)) {
				seen.add(uid)
				list.push({ uid, displayName: r.replacementName || uid })
			}
		}
		return list
	}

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
	 * The teammates of the person whose absence this is: mine, or for HR the
	 * employee's. Only the last person picked lands.
	 */
	async function loadTeammates() {
		const isLatest = startTeammatesLoad()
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

	/**
	 * Check whether the picked replacement is off on any of the picked days.
	 */
	async function loadAway() {
		const replacement = selected.value
		const isLatest = startAwayLoad()
		if (!needsReplacement.value || !replacement || !startIso.value || !endIso.value || endIso.value < startIso.value) {
			return
		}
		try {
			const answer = await api.isAway(replacement.uid, startIso.value, endIso.value)
			if (isLatest()) {
				away.value = answer.away === true
			}
		} catch {
			// Advisory only, like the coverage note: a failed check leaves the warning out.
		}
	}

	// Debounced like the coverage note: the dates move a lot while a picker is being dragged.
	watch([selected, startIso, endIso], () => {
		away.value = false
		clearTimeout(awayTimer)
		awayTimer = setTimeout(() => loadAway(), 350)
	})

	onBeforeUnmount(() => clearTimeout(awayTimer))

	return { selected, options, loading, away, onSearch, loadTeammates, pastReplacements }
}
