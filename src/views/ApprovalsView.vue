<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="page page--narrow page--roomy">
		<header class="page__header">
			<h2 ref="title" class="page__title" tabindex="-1">
				{{ t('absence', 'Approvals') }}
			</h2>
		</header>

		<SkeletonList v-if="loading" :rows="3" />

		<NcEmptyContent
			v-else-if="loadError"
			:name="t('absence', 'Could not load the approvals')"
			:description="t('absence', 'Something went wrong while fetching the requests waiting for you.')">
			<template #icon>
				<AlertCircleOutline :size="20" />
			</template>
			<template #action>
				<NcButton @click="reload">
					{{ t('absence', 'Try again') }}
				</NcButton>
			</template>
		</NcEmptyContent>

		<template v-else>
			<section v-if="teamQueue.length" class="group">
				<h3 class="group__title">
					{{ t('absence', 'Awaiting your approval') }}
				</h3>
				<TransitionGroup tag="ul" name="rli" class="list">
					<RequestListItem
						v-for="r in teamQueue"
						:key="r.id"
						:request="r"
						:showEmployee="true"
						:active="requestsStore.selectedId === r.id"
						@select="requestsStore.select($event)" />
				</TransitionGroup>
			</section>

			<section v-if="escalated.length" class="group">
				<h3 class="group__title">
					{{ t('absence', 'With HR') }}
					<ArrowUpBoldCircleOutline :size="20" />
				</h3>
				<TransitionGroup tag="ul" name="rli" class="list">
					<RequestListItem
						v-for="r in escalated"
						:key="r.id"
						:request="r"
						:showEmployee="true"
						:active="requestsStore.selectedId === r.id"
						@select="requestsStore.select($event)" />
				</TransitionGroup>
			</section>

			<NcEmptyContent
				v-if="!teamQueue.length && !escalated.length"
				:name="t('absence', 'All caught up')"
				:description="t('absence', 'No requests waiting for approval.')">
				<template #icon>
					<CheckAll :size="20" />
				</template>
			</NcEmptyContent>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { LeaveRequest, RequestStatus } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onBeforeUnmount, onMounted, ref, shallowRef, useTemplateRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import ArrowUpBoldCircleOutline from 'vue-material-design-icons/ArrowUpBoldCircleOutline.vue'
import CheckAll from 'vue-material-design-icons/CheckAll.vue'
import RequestListItem from '../components/RequestListItem.vue'
import SkeletonList from '../components/SkeletonList.vue'
import api from '../services/api.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { nextInQueue } from '../utils/decision.ts'
import { latestOnly } from '../utils/latest.ts'

const requestsStore = useRequestsStore()
const sessionStore = useSessionStore()

const ACTIONABLE: RequestStatus[] = ['PENDING', 'ESCALATED', 'WITHDRAWAL_PENDING']

// The skeleton is for the first load only: a refresh after a decision keeps
// the list in place, so the row decided leaves it and nothing else moves.
const loading = ref(true)
let loaded = false
const loadError = ref(false)
const teamQueue = shallowRef<LeaveRequest[]>([])
const escalated = shallowRef<LeaveRequest[]>([])
const title = useTemplateRef<HTMLHeadingElement>('title')
const startLoad = latestOnly()

onMounted(() => {
	reload()
	window.addEventListener('absence:refresh', reload)
	window.addEventListener('absence:decided', onDecided)
})

onBeforeUnmount(() => {
	window.removeEventListener('absence:refresh', reload)
	window.removeEventListener('absence:decided', onDecided)
})

/**
 * A request of the list was decided in the sidebar: it opens the next one
 * waiting, with the focus on its heading, so a queue is decided one after the
 * other without going back to the list. With none left the sidebar closes and
 * the focus goes to the page title, above the empty state.
 *
 * @param event the request decided
 */
function onDecided(event: WindowEventMap['absence:decided']): void {
	const queue = [...teamQueue.value, ...escalated.value].map((r) => r.id)
	if (!queue.includes(event.detail)) {
		return
	}
	event.preventDefault()
	const next = nextInQueue(queue, event.detail)
	requestsStore.select(next, true)
	if (next === null) {
		title.value?.focus()
	}
}

/**
 * The leave that starts first is the decision that cannot wait
 *
 * @param requests a queue
 */
function soonestFirst(requests: LeaveRequest[]): LeaveRequest[] {
	return [...requests].sort((a, b) => a.startDate.localeCompare(b.startDate) || a.id - b.id)
}

/**
 * Load the requests waiting for the viewer, and for HR the escalated ones
 */
async function reload(): Promise<void> {
	const isLatest = startLoad()
	// "Try again" after a failure shows it too, so the click is seen to do something
	loading.value = !loaded || loadError.value
	try {
		const [team, hr] = await Promise.all([
			api.listRequests({ scope: 'reports', status: ACTIONABLE.join(','), decision: true }),
			// Empty for anyone else, so the list of someone who stopped being HR goes away
			sessionStore.session.isHr ? api.listRequests({ scope: 'hr', status: 'ESCALATED', decision: true }) : [],
		])
		if (!isLatest()) {
			return
		}
		teamQueue.value = soonestFirst(team)
		escalated.value = soonestFirst(hr)
		loadError.value = false
		loaded = true
	} catch {
		if (!isLatest()) {
			return
		}
		// Without this a failed load leaves both lists empty and the
		// "All caught up" state renders — a manager with pending requests
		// would think there was nothing to do. Show the failure instead.
		loadError.value = true
		teamQueue.value = []
		escalated.value = []
		showError(t('absence', 'Could not load the approvals'))
	} finally {
		if (isLatest()) {
			loading.value = false
		}
	}
}
</script>

<style scoped lang="scss">

.group__title {
	margin: 0 0 12px;
	font-size: var(--default-font-size);
}

.list {
	display: flex;
	flex-direction: column;
	gap: 2px;
	padding: 0;
	margin: 0;
	list-style: none;
}
</style>
