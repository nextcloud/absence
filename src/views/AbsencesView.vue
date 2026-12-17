<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR's browse-and-correct view (§5.6): every recorded absence, filterable, with
  - the standard request sidebar behind each row. Recording and correcting are the
  - same job at different times, so this sits next to "Record absence" in the nav.
  - With the scope `reports` it is a manager's list of their direct reports' leave,
  - read only (§15.2).
  -
  - There is no delete: correcting a wrong entry cancels it (status CANCELLED), so
  - the row and its history survive for the audit trail (§17).
-->
<template>
	<div class="page page--narrow page--roomy">
		<header class="page__header">
			<h2 class="page__title">
				<template v-if="scope === 'hr'">
					{{ t('absence', 'Absences') }}
				</template>
				<template v-else>
					{{ t('absence', 'Team absences') }}
				</template>
			</h2>
			<div v-if="scope === 'hr'" class="page__tools">
				<NcButton v-if="sessionStore.session.isHr" @click="importing = true">
					<template #icon>
						<NcIconSvgWrapper :svg="upload" :size="20" />
					</template>
					{{ t('absence', 'Import leave') }}
				</NcButton>
				<NcButton :href="exportUrl ?? undefined" :disabled="!exportUrl" :title="exportUrl ? undefined : t('absence', 'Pick a year to export')">
					<template #icon>
						<DownloadOutline :size="20" />
					</template>
					{{ t('absence', 'Export current view') }}
				</NcButton>
				<NcButton class="page__primary" variant="primary" @click="openRecord">
					<template #icon>
						<ClipboardPlusOutline :size="20" />
					</template>
					{{ t('absence', 'Record absence') }}
				</NcButton>
			</div>
		</header>

		<div class="page__tools filters">
			<!-- A compact filter row: the placeholders and the values say what each one narrows -->
			<NcSelectUsers
				:modelValue="employee ? userOption(employee) : undefined"
				class="filters__employee"
				:options="employeeChoices"
				:loading="employeeLoading"
				:filterable="scope === 'reports'"
				:placeholder="t('absence', 'All employees')"
				labelOutside
				:aria-label-combobox="t('absence', 'Employee')"
				@update:modelValue="employee = pickedUser($event)"
				@search="onEmployeeSearch" />

			<NcSelect
				v-model="type"
				class="filters__select"
				:options="typeOptions"
				label="label"
				:placeholder="t('absence', 'All types')"
				labelOutside
				:aria-label-combobox="t('absence', 'Leave type')">
				<template #option="{ icon, label }">
					<span class="opt"><span class="opt__icon">{{ icon }}</span>{{ label }}</span>
				</template>
				<template #selected-option="{ icon, label }">
					<span class="opt"><span class="opt__icon">{{ icon }}</span>{{ label }}</span>
				</template>
			</NcSelect>

			<NcSelect
				v-model="status"
				class="filters__select"
				:options="statusOptions"
				label="label"
				:placeholder="t('absence', 'All statuses')"
				labelOutside
				:aria-label-combobox="t('absence', 'Status')" />

			<NcSelect
				v-model="year"
				class="filters__year"
				:options="yearOptions"
				label="label"
				:clearable="false"
				labelOutside
				:aria-label-combobox="t('absence', 'Year')" />
		</div>

		<SkeletonList v-if="loading" :rows="6" />

		<template v-else-if="rows.length">
			<p class="summary">
				{{ n('absence', '%n absence', '%n absences', rows.length) }}
				<span v-if="hasMore" class="summary__muted">{{ t('absence', '(more available)') }}</span>
			</p>

			<TransitionGroup tag="ul" name="rli" class="list">
				<RequestListItem
					v-for="r in rows"
					:key="r.id"
					:request="r"
					:showEmployee="true"
					:active="requestsStore.selectedId === r.id"
					@select="requestsStore.select($event)" />
			</TransitionGroup>

			<div v-if="hasMore" class="more">
				<NcButton variant="secondary" :disabled="loadingMore" @click="loadMore">
					<template #icon>
						<NcLoadingIcon v-if="loadingMore" :size="20" />
					</template>
					{{ t('absence', 'Load more') }}
				</NcButton>
			</div>
		</template>

		<NcEmptyContent
			v-else
			:name="t('absence', 'No absences found')"
			:description="filtersActive
				? t('absence', 'Nothing matches these filters. Try widening them.')
				: scope === 'hr'
					? t('absence', 'Recorded absences appear here, including the ones employees request themselves.')
					: t('absence', 'The absences of the people who report to you appear here, also the ones HR records.')">
			<template #icon>
				<CalendarSearchOutline :size="20" />
			</template>
			<template #action>
				<NcButton v-if="filtersActive" variant="secondary" @click="clearFilters">
					{{ t('absence', 'Clear filters') }}
				</NcButton>
			</template>
		</NcEmptyContent>

		<LeaveImportDialog v-if="importing" @close="importing = false" @imported="onImported" />
	</div>
</template>

<script setup lang="ts">
import type { LeaveRequest, LeaveType, RequestListParams, RequestStatus, UserRef } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, inject, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import CalendarSearchOutline from 'vue-material-design-icons/CalendarSearchOutline.vue'
import ClipboardPlusOutline from 'vue-material-design-icons/ClipboardPlusOutline.vue'
import DownloadOutline from 'vue-material-design-icons/DownloadOutline.vue'
import LeaveImportDialog from '../components/LeaveImportDialog.vue'
import RequestListItem from '../components/RequestListItem.vue'
import SkeletonList from '../components/SkeletonList.vue'
import { upload } from '../icons/materialSymbols.ts'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { openRecordKey } from '../utils/injectionKeys.ts'
import { latestOnly } from '../utils/latest.ts'
import { yearFromQuery } from '../utils/numbers.ts'
import { pickedUser, userOption } from '../utils/people.ts'
import { STATUSES, statusMeta } from '../utils/status.ts'

const props = defineProps<{
	/** HR's list of everyone, or a manager's of their direct reports */
	scope: 'hr' | 'reports'
}>()

const sessionStore = useSessionStore()
const requestsStore = useRequestsStore()
const leaveTypesStore = useLeaveTypesStore()

/** An entry of the status filter */
interface StatusOption {
	value: RequestStatus
	label: string
}

/** An entry of the year filter: `value` is null for all years */
interface YearOption {
	value: number | null
	label: string
}

const PAGE_SIZE = 100

const openRecordForm = inject(openRecordKey)

// Preset the filters from the URL so other views can deep-link here (e.g. the
// sick-leave report drilling into one employee). Done here rather than in a
// lifecycle hook so the first load already carries them — otherwise the view
// would fetch the unfiltered list first and immediately refetch.
const q = useRoute().query
const thisYear = new Date().getFullYear()
const presetEmployee: UserRef | null = typeof q.employee === 'string' && q.employee
	? { uid: q.employee, displayName: q.employee }
	: null
const presetYear = yearFromQuery(q.year, thisYear)

const loading = ref(true)
const loadingMore = ref(false)
const importing = ref(false)
// A fetch overtaken by a newer reload is discarded.
const startReload = latestOnly()
// Whether the list a page was asked for is still the one on show
let isCurrentList = (): boolean => true
// employeeUid|typeId => available days, for the selected year.
const rows = shallowRef<LeaveRequest[]>([])
const hasMore = ref(false)
const employee = shallowRef<UserRef | null>(presetEmployee)
const employeeOptions = shallowRef<UserRef[]>(presetEmployee ? [presetEmployee] : [])
const employeeChoices = computed(() => employeeOptions.value.map(userOption))
const employeeLoading = ref(false)
const type = ref<LeaveType | null>(q.type ? leaveTypesStore.leaveTypes.find((lt) => lt.id === Number(q.type)) || null : null)
const status = ref<StatusOption | null>(isStatus(q.status) ? { value: q.status, label: statusMeta(q.status).label } : null)
const year = ref<YearOption>({ value: presetYear, label: String(presetYear) })

// Any type may show up in the history, including disabled ones, so filter
// against the full list rather than the enabled subset.
const typeOptions = computed(() => leaveTypesStore.leaveTypes)

const statusOptions = computed<StatusOption[]>(() => STATUSES.map((value) => ({ value, label: statusMeta(value).label })))

const yearOptions = computed<YearOption[]>(() => {
	const years: YearOption[] = []
	for (let y = thisYear + 1; y >= thisYear - 4; y--) {
		years.push({ value: y, label: String(y) })
	}
	return [...years, { value: null, label: t('absence', 'All years') }]
})

const filtersActive = computed(() => employee.value !== null
	|| type.value !== null
	|| status.value !== null
	|| year.value.value !== null)

/** The filter set as API query params (without paging). */
const query = computed<RequestListParams>(() => {
	const params: RequestListParams = { scope: props.scope }
	if (employee.value) {
		params.employeeUid = employee.value.uid
	}
	if (type.value) {
		params.typeId = type.value.id
	}
	if (status.value) {
		params.status = status.value.value
	}
	if (year.value.value !== null) {
		// The API matches on overlap (end >= from, start <= to), so leave
		// spanning New Year shows up in both years.
		params.from = `${year.value.value}-01-01`
		params.to = `${year.value.value}-12-31`
	}
	return params
})

/** The list as it is filtered, as CSV: only with a year, the export needs a range */
const exportUrl = computed<string | null>(() => {
	const { from, to, employeeUid, typeId, status } = query.value
	return from && to ? api.exportRequestsUrl(from, to, { employeeUid, typeId, status }) : null
})

/** Serialised filters — watched so one change means exactly one fetch. */
const queryKey = computed(() => JSON.stringify(query.value))

// Any filter change restarts paging from the top; `immediate` covers the
// initial load, so there is no separate fetch in mounted().
watch(queryKey, () => {
	reload()
}, { immediate: true })

onMounted(() => {
	window.addEventListener('absence:refresh', reload)
	if (props.scope === 'reports') {
		loadReports()
	}
})

onBeforeUnmount(() => {
	window.removeEventListener('absence:refresh', reload)
})

/**
 * Whether a value of the URL names a request status.
 *
 * @param value the query value
 */
function isStatus(value: unknown): value is RequestStatus {
	return STATUSES.some((known) => known === value)
}

/**
 * Empties every filter.
 */
function clearFilters(): void {
	employee.value = null
	type.value = null
	status.value = null
	year.value = { value: null, label: t('absence', 'All years') }
}

/**
 * Opens the form HR records an absence with.
 */
function openRecord(): void {
	openRecordForm?.()
}

/**
 * Closes the import dialog and reloads the list.
 */
function onImported(): void {
	importing.value = false
	reload()
}

/**
 * Searches the employees for the filter.
 *
 * @param search what was typed
 */
async function onEmployeeSearch(search: string): Promise<void> {
	// A manager picks from their few reports, filtered as they type
	if (props.scope === 'reports' || !search || search.length < 2) {
		return
	}
	employeeLoading.value = true
	try {
		employeeOptions.value = await api.searchUsers(search)
	} catch {
		employeeOptions.value = []
	} finally {
		employeeLoading.value = false
	}
}

/**
 * Offers the manager's direct reports in the employee filter.
 */
async function loadReports(): Promise<void> {
	employeeLoading.value = true
	try {
		// One row per report and leave type: the names are all that is used here
		const rows = await api.getTeamBalances(thisYear)
		const reports = new Map(rows.map((row) => [row.employeeUid, { uid: row.employeeUid, displayName: row.displayName }]))
		employeeOptions.value = [...reports.values()]
	} catch {
		showError(t('absence', 'Could not load your team'))
	} finally {
		employeeLoading.value = false
	}
}

/**
 * Loads the first page of the filtered list.
 */
async function reload(): Promise<void> {
	// Guard against overlapping reloads (rapid filter changes): a slow earlier
	// fetch must not overwrite the rows of a newer one that already resolved.
	const isLatest = startReload()
	isCurrentList = isLatest
	loading.value = true
	try {
		const page = await fetchPage(0)
		if (!isLatest()) {
			return
		}
		rows.value = page
		hasMore.value = page.length === PAGE_SIZE
		// A link from the sick leave report carries the uid only: the name
		// comes with the rows.
		const first = page[0]
		if (employee.value && employee.value.displayName === employee.value.uid && first) {
			employee.value = { ...employee.value, displayName: first.employeeName }
		}
	} catch {
		if (!isLatest()) {
			return
		}
		rows.value = []
		hasMore.value = false
		showError(t('absence', 'Could not load the absences'))
	} finally {
		if (isLatest()) {
			loading.value = false
		}
	}
}

/**
 * Appends the next page of the list.
 */
async function loadMore(): Promise<void> {
	// A page asked for before the filters changed belongs to the old list.
	const isSameList = isCurrentList
	loadingMore.value = true
	try {
		const next = await fetchPage(rows.value.length)
		if (!isSameList()) {
			return
		}
		rows.value = [...rows.value, ...next]
		hasMore.value = next.length === PAGE_SIZE
	} catch {
		showError(t('absence', 'Could not load more absences'))
	} finally {
		loadingMore.value = false
	}
}

/**
 * Fetches one page of the filtered list.
 *
 * @param offset how many rows to skip
 */
function fetchPage(offset: number): Promise<LeaveRequest[]> {
	return api.listRequests({ ...query.value, limit: PAGE_SIZE, offset })
}
</script>

<style scoped lang="scss">
.filters {
	&__employee { width: 260px; }
	&__select { width: 200px; }
	&__year { width: 140px; }
}

.summary {
	margin: 0;
	color: var(--color-text-maxcontrast);

	&__muted {
		color: var(--color-text-maxcontrast);
	}
}

.list {
	display: flex;
	flex-direction: column;
	gap: 2px;
	padding: 0;
	margin: 0;
	list-style: none;
}

.more {
	display: flex;
	justify-content: center;
}

.opt {
	display: inline-flex;
	align-items: center;
	gap: 8px;

	&__icon {
		font-size: 1.1em;
	}
}
</style>
