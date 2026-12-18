<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent appName="absence">
		<NcAppNavigation :ariaLabel="t('absence', 'Absence')">
			<template v-if="!closed">
				<NcAppNavigationNew :text="t('absence', 'New request')" @click="openNewRequest">
					<template #icon>
						<Plus :size="20" />
					</template>
				</NcAppNavigationNew>
				<NcAppNavigationNew
					v-if="session.canReportSick"
					class="navigation__sick"
					variant="secondary"
					:text="t('absence', 'I\'m sick')"
					@click="openSickReport(false)">
					<template #icon>
						<Thermometer :size="20" />
					</template>
				</NcAppNavigationNew>

				<NcAppNavigationList>
					<NcAppNavigationItem :name="t('absence', 'Profile')" :to="{ name: 'profile' }">
						<template #icon="{ active }">
							<AccountCircle v-if="active" :size="20" />
							<AccountCircleOutline v-else :size="20" />
						</template>
					</NcAppNavigationItem>

					<NcAppNavigationItem
						:name="t('absence', 'My leave')"
						:to="{ name: 'my' }">
						<template #icon="{ active }">
							<CalendarAccount v-if="active" :size="20" />
							<CalendarAccountOutline v-else :size="20" />
						</template>
					</NcAppNavigationItem>

					<NcAppNavigationItem
						:name="t('absence', 'Team')"
						:to="{ name: 'team' }">
						<template #icon="{ active }">
							<AccountGroup v-if="active" :size="20" />
							<AccountGroupOutline v-else :size="20" />
						</template>
					</NcAppNavigationItem>

					<NcAppNavigationItem :name="t('absence', 'Public holidays')" :to="{ name: 'holidays' }">
						<template #icon="{ active }">
							<NcIconSvgWrapper :svg="active ? celebration : celebrationOutline" :size="20" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem
						v-if="handbookUrl"
						:name="t('absence', 'Handbook')"
						:href="handbookUrl"
						:ariaDescription="t('absence', 'Opens in a new tab')">
						<template #icon>
							<BookOpenVariantOutline :size="20" />
						</template>
						<template #counter>
							<OpenInNew :size="16" />
						</template>
					</NcAppNavigationItem>
				</NcAppNavigationList>

				<!-- HR has the same list of everyone below -->
				<template v-if="session.isManager && !session.isHr">
					<NcAppNavigationCaption headingId="absence-navigation-manager" isHeading :name="t('absence', 'Manager')" />
					<NcAppNavigationList aria-labelledby="absence-navigation-manager">
						<NavigationApprovals :count="approvalsCount" />
						<NcAppNavigationItem :name="t('absence', 'Absences')" :to="{ name: 'team-absences' }">
							<template #icon="{ active }">
								<CalendarSearch v-if="active" :size="20" />
								<CalendarSearchOutline v-else :size="20" />
							</template>
						</NcAppNavigationItem>
					</NcAppNavigationList>
				</template>

				<template v-if="session.isHr">
					<NcAppNavigationCaption headingId="absence-navigation-hr" isHeading :name="t('absence', 'HR')" />
					<!-- What HR do most, as big as the requests above -->
					<NcAppNavigationNew :text="t('absence', 'Record absence')" @click="openRecord()">
						<template #icon>
							<ClipboardPlusOutline :size="20" />
						</template>
					</NcAppNavigationNew>
					<NcAppNavigationNew
						class="navigation__employees"
						variant="secondary"
						:text="t('absence', 'Employees')"
						:aria-current="route.name === 'hr-employees' ? 'page' : undefined"
						@click="router.push({ name: 'hr-employees' })">
						<template #icon>
							<span v-if="sessionStore.missingData > 0" class="missing-data" :title="missingDataLabel">
								<AlertOutline :size="20" />
								<span class="hidden-visually">{{ missingDataLabel }}</span>
							</span>
							<CardAccountDetailsOutline v-else :size="20" />
						</template>
					</NcAppNavigationNew>
					<NcAppNavigationList aria-labelledby="absence-navigation-hr">
						<NavigationApprovals :count="approvalsCount" />
						<NcAppNavigationItem :name="t('absence', 'Absences')" :to="{ name: 'hr-absences' }">
							<template #icon="{ active }">
								<CalendarSearch v-if="active" :size="20" />
								<CalendarSearchOutline v-else :size="20" />
							</template>
						</NcAppNavigationItem>
						<NcAppNavigationItem :name="t('absence', 'Batch changes')" :to="{ name: 'hr-batch' }">
							<template #icon="{ active }">
								<NcIconSvgWrapper :svg="active ? editNote : editNoteOutline" :size="20" />
							</template>
						</NcAppNavigationItem>
						<NcAppNavigationItem :name="t('absence', 'Statistics')" :to="{ name: 'hr-statistics' }">
							<template #icon="{ active }">
								<ChartBox v-if="active" :size="20" />
								<ChartBoxOutline v-else :size="20" />
							</template>
						</NcAppNavigationItem>
						<NcAppNavigationItem :name="t('absence', 'Insights')" :to="{ name: 'hr-insights' }">
							<template #icon="{ active }">
								<LightbulbOn v-if="active" :size="20" />
								<LightbulbOnOutline v-else :size="20" />
							</template>
						</NcAppNavigationItem>
						<NcAppNavigationItem :name="t('absence', 'Sick leave')" :to="{ name: 'hr-sick-leave' }">
							<template #icon="{ active }">
								<NcIconSvgWrapper :svg="active ? homeHealth : homeHealthOutline" :size="20" />
							</template>
						</NcAppNavigationItem>
						<NcAppNavigationItem :name="t('absence', 'Who\'s off')" :to="{ name: 'hr-whos-off' }">
							<template #icon="{ active }">
								<CalendarMonth v-if="active" :size="20" />
								<CalendarMonthOutline v-else :size="20" />
							</template>
						</NcAppNavigationItem>
						<NcAppNavigationItem
							v-if="hrHandbookUrl"
							:name="t('absence', 'HR handbook')"
							:href="hrHandbookUrl"
							:ariaDescription="t('absence', 'Opens in a new tab')">
							<template #icon>
								<BookOpenPageVariantOutline :size="20" />
							</template>
							<template #counter>
								<OpenInNew :size="16" />
							</template>
						</NcAppNavigationItem>
						<NcAppNavigationItem :name="t('absence', 'Exports')" :to="{ name: 'hr-exports' }">
							<template #icon>
								<NcIconSvgWrapper :svg="download" :size="20" />
							</template>
						</NcAppNavigationItem>
					</NcAppNavigationList>
				</template>
			</template>
			<template v-if="session.isHr || session.isAdmin" #footer>
				<NcAppNavigationList class="app-navigation-entry__settings">
					<NcAppNavigationItem :name="t('absence', 'Settings')" :to="{ name: 'hr-settings' }">
						<template #icon="{ active }">
							<Cog v-if="active" :size="20" />
							<CogOutline v-else :size="20" />
						</template>
					</NcAppNavigationItem>
				</NcAppNavigationList>
			</template>
		</NcAppNavigation>

		<NcAppContent>
			<NcEmptyContent
				v-if="closed && route.name !== 'hr-settings'"
				class="closed"
				:name="closed.name"
				:description="closed.description">
				<template #icon>
					<component :is="closed.icon" :size="20" />
				</template>
				<template v-if="canOpenSettings" #action>
					<NcButton :to="{ name: 'hr-settings' }">
						{{ t('absence', 'Open the settings') }}
					</NcButton>
				</template>
			</NcEmptyContent>
			<router-view v-else />
		</NcAppContent>

		<RequestSidebar
			v-if="requestsStore.selectedId"
			:key="requestsStore.selectedId"
			@close="requestsStore.select(null)"
			@edit="openEditRequest"
			@changed="onChanged"
			@updated="refreshViews"
			@decided="onDecided" />

		<RequestDialog
			v-if="showDialog"
			:request="editRequest"
			:hrMode="recordMode"
			:employee="recordFor"
			@close="closeDialog"
			@saved="onChanged" />

		<SickReportDialog
			v-if="showSickReport"
			:forReport="sickForReport"
			@close="showSickReport = false"
			@saved="onChanged" />

		<ConfettiBurst />
	</NcContent>
</template>

<script setup lang="ts">
import type { Component } from 'vue'
import type { LeaveRequest, UserRef } from './types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, provide, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import AccountCircle from 'vue-material-design-icons/AccountCircle.vue'
import AccountCircleOutline from 'vue-material-design-icons/AccountCircleOutline.vue'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import AccountOffOutline from 'vue-material-design-icons/AccountOffOutline.vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import BookOpenPageVariantOutline from 'vue-material-design-icons/BookOpenPageVariantOutline.vue'
import BookOpenVariantOutline from 'vue-material-design-icons/BookOpenVariantOutline.vue'
import CalendarAccount from 'vue-material-design-icons/CalendarAccount.vue'
import CalendarAccountOutline from 'vue-material-design-icons/CalendarAccountOutline.vue'
import CalendarMonth from 'vue-material-design-icons/CalendarMonth.vue'
import CalendarMonthOutline from 'vue-material-design-icons/CalendarMonthOutline.vue'
import CalendarSearch from 'vue-material-design-icons/CalendarSearch.vue'
import CalendarSearchOutline from 'vue-material-design-icons/CalendarSearchOutline.vue'
import CardAccountDetailsOutline from 'vue-material-design-icons/CardAccountDetailsOutline.vue'
import ChartBox from 'vue-material-design-icons/ChartBox.vue'
import ChartBoxOutline from 'vue-material-design-icons/ChartBoxOutline.vue'
import ClipboardPlusOutline from 'vue-material-design-icons/ClipboardPlusOutline.vue'
import Cog from 'vue-material-design-icons/Cog.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import LightbulbOn from 'vue-material-design-icons/LightbulbOn.vue'
import LightbulbOnOutline from 'vue-material-design-icons/LightbulbOnOutline.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Thermometer from 'vue-material-design-icons/Thermometer.vue'
import ConfettiBurst from './components/ConfettiBurst.vue'
import NavigationApprovals from './components/NavigationApprovals.vue'
import RequestDialog from './components/RequestDialog.vue'
import RequestSidebar from './components/RequestSidebar.vue'
import SickReportDialog from './components/SickReportDialog.vue'
import { celebration, celebrationOutline, download, editNote, editNoteOutline, homeHealth, homeHealthOutline } from './icons/materialSymbols.ts'
import { useRequestsStore } from './stores/requests.ts'
import { useSessionStore } from './stores/session.ts'
import { openNewKey, openRecordKey, openSickRecordKey } from './utils/injectionKeys.ts'
import { newTabUrl } from './utils/links.ts'

const requestsStore = useRequestsStore()
const sessionStore = useSessionStore()

/** What the page shows instead of the views while the app is closed to the user */
interface ClosedState {
	name: string
	description: string | undefined
	icon: Component
}

// Let any descendant view open the create/record dialog.
provide(openNewKey, () => window.dispatchEvent(new CustomEvent('absence:open-new')))
provide(openRecordKey, (employee?: UserRef) => window.dispatchEvent(new CustomEvent('absence:open-record', { detail: employee })))
provide(openSickRecordKey, () => openSickReport(true))

const route = useRoute()
const router = useRouter()

const showDialog = ref(false)
const editRequest = ref<LeaveRequest | null>(null)
const recordMode = ref(false)
const recordFor = ref<UserRef | null>(null)
const showSickReport = ref(false)
// A manager recording the sick leave of a report, rather than reporting their own
const sickForReport = ref(false)

/**
 * Opens the sick leave form
 *
 * @param forReport whether a manager records it for one of their reports
 */
function openSickReport(forReport: boolean): void {
	sickForReport.value = forReport
	showSickReport.value = true
}

const session = computed(() => sessionStore.session)

const canOpenSettings = computed(() => sessionStore.session.isAdmin || sessionStore.session.isHr)

/** Why the app is closed to this user, or null. HR keeps its pages outside the employees group. */
const closed = computed<ClosedState | null>(() => {
	if (!sessionStore.session.configured) {
		return {
			name: t('absence', 'Absence isn\'t set up yet'),
			// Only those who can fix it are told why
			description: canOpenSettings.value ? t('absence', 'Choose the HR and employees groups in the settings.') : undefined,

			icon: CogOutline,
		}
	}
	if (!sessionStore.session.isEmployee && !sessionStore.session.isHr) {
		return {
			name: t('absence', 'You are not in the employees group'),
			description: canOpenSettings.value
				? t('absence', 'Absence is for the members of the employees group. You can choose that group in the settings.')
				: t('absence', 'Absence is for the members of the employees group. Ask HR if you should be in it.'),

			icon: AccountOffOutline,
		}
	}
	return null
})

// Everything the Approvals page lists: the reports' requests, and for HR the
// escalated ones. The two counts never overlap, escalated requests are only in the second.
const approvalsCount = computed(() => (sessionStore.session.pendingApprovals || 0) + (sessionStore.session.escalatedCount ?? 0))

const missingDataLabel = computed(() => n('absence', '{count} employee lacks data, like a contract or vacation days', '{count} employees lack data, like a contract or vacation days', sessionStore.missingData, { count: sessionStore.missingData }))

const handbookUrl = computed(() => newTabUrl(sessionStore.session.handbookUrl ?? '', window.location.origin))

const hrHandbookUrl = computed(() => newTabUrl(sessionStore.session.hrHandbookUrl ?? '', window.location.origin))

onMounted(() => {
	sessionStore.refreshMissingData()
	window.addEventListener('absence:open-new', openNewRequest)
	window.addEventListener('absence:open-record', onOpenRecord)
})

onBeforeUnmount(() => {
	window.removeEventListener('absence:open-new', openNewRequest)
	window.removeEventListener('absence:open-record', onOpenRecord)
})

/**
 * Open the form for a new request
 */
function openNewRequest(): void {
	editRequest.value = null
	recordMode.value = false
	showDialog.value = true
}

/**
 * Open the form HR records an absence with
 *
 * @param employee who it is for, picked already; nobody yet when null
 */
function openRecord(employee: UserRef | null = null): void {
	editRequest.value = null
	recordFor.value = employee
	recordMode.value = true
	showDialog.value = true
}

/**
 * A view asked for the record form, from its profile for that person
 *
 * @param event the request, with the person when there is one
 */
function onOpenRecord(event: WindowEventMap['absence:open-record']): void {
	openRecord(event.detail ?? null)
}

/**
 * Open the form on an existing request
 *
 * @param request the request to edit
 */
function openEditRequest(request: LeaveRequest): void {
	editRequest.value = request
	recordMode.value = false
	showDialog.value = true
	requestsStore.select(null)
}

/**
 * Close the form and forget what it was opened for
 */
function closeDialog(): void {
	showDialog.value = false
	editRequest.value = null
	recordMode.value = false
	recordFor.value = null
}

/**
 * A request was approved or declined in the sidebar. The view listing it may
 * take the sidebar on to its next request; anywhere else it closes as for any
 * other change.
 *
 * @param id the request decided
 */
function onDecided(id: number): void {
	const takenOn = !window.dispatchEvent(new CustomEvent('absence:decided', { detail: id, cancelable: true }))
	if (!takenOn) {
		onChanged()
		return
	}
	refreshViews()
}

/**
 * A request was saved or decided: every open list reloads
 */
function onChanged(): void {
	closeDialog()
	// Close the detail sidebar so it can't show a stale (pre-decision) state.
	requestsStore.select(null)
	refreshViews()
}

/**
 * Every open list and calendar reloads
 */
function refreshViews(): void {
	window.dispatchEvent(new CustomEvent('absence:refresh'))
}
</script>

<style scoped lang="scss">
// Everything else is themed by @nextcloud/vue
.missing-data {
	display: inline-flex;
	align-items: center;
	color: var(--color-warning-text);
}

.closed {
	height: 100%;
}

// The navigation body is as tall as the navigation, so the footer would give up
// a few pixels to it and get a scrollbar of its own for one entry
.app-navigation-entry__settings {
	flex-shrink: 0;
}
</style>

<style lang="scss">
// The page shell and table styles every view builds on. Global on purpose —
// see the file header.
@use './styles/page.scss';
</style>
