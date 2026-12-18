<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR's list of every employee (§13): region code, working days, contract,
  - manager, and the days of the selected year, which HR can also edit as JSON.
  - Managers are kept in Contacts and user management, never here.
-->
<template>
	<div class="page">
		<header class="page__header">
			<div>
				<h2 class="page__title">
					{{ t('absence', 'Employees') }}
				</h2>
				<p class="employees__sub">
					{{ employeesGroupName
						? t('absence', 'Members of the group {group}, {year}', { group: employeesGroupName, year }, undefined, { escape: false, sanitize: false })
						: t('absence', 'Everyone except guest accounts, {year}', { year }) }}
				</p>
			</div>
			<div class="page__tools">
				<NcSelect
					v-model="year"
					:options="years"
					:clearable="false"
					:inputLabel="t('absence', 'Year')" />
				<NcButton v-if="withoutRegion" @click="reminding = true">
					<template #icon>
						<BellRingOutline :size="20" />
					</template>
					{{ n('absence', 'Remind {count} without a complete region code', 'Remind {count} without a complete region code', withoutRegion, { count: withoutRegion }) }}
				</NcButton>
				<NcButton :href="exportUrl">
					<template #icon>
						<NcIconSvgWrapper :svg="download" :size="20" />
					</template>
					{{ t('absence', 'Export') }}
				</NcButton>
				<NcButton @click="editingJson = true">
					<template #icon>
						<CodeBraces :size="20" />
					</template>
					{{ t('absence', 'Edit as JSON') }}
				</NcButton>
				<NcButton v-if="contacts" :href="contactsUrl" target="_blank">
					<template #icon>
						<OpenInNew :size="20" />
					</template>
					{{ t('absence', 'Org chart in Contacts') }}
				</NcButton>
			</div>
		</header>

		<div class="employees__filters">
			<NcTextField
				:modelValue="search"
				:label="t('absence', 'Search')"
				type="search"
				class="page__search"
				@update:modelValue="search = String($event)">
				<template #icon>
					<Magnify :size="20" />
				</template>
			</NcTextField>
			<NcRadioGroup
				class="employees__chips"
				:modelValue="filter"
				:label="t('absence', 'Show')"
				hideLabel
				@update:modelValue="pickFilter">
				<NcRadioGroupButton
					v-for="option in filters"
					:key="option.id"
					:value="option.id"
					:label="`${option.label} · ${formatNumber(option.count)}`">
					<template v-if="option.warning" #icon>
						<AlertOutline :size="20" />
					</template>
				</NcRadioGroupButton>
			</NcRadioGroup>
		</div>

		<SkeletonList v-if="loading" :rows="6" />

		<template v-else>
			<div class="table-wrap">
				<table class="tbl employees__table">
					<thead>
						<tr>
							<th>{{ t('absence', 'Name') }}</th>
							<th>{{ t('absence', 'Region') }}</th>
							<th>{{ t('absence', 'Works') }}</th>
							<th class="num">
								{{ t('absence', 'Contract') }}
							</th>
							<th>{{ t('absence', 'Since') }}</th>
							<th>{{ t('absence', 'Manager') }}</th>
							<th class="num">
								{{ t('absence', 'Days') }}
							</th>
							<th class="num">
								{{ t('absence', 'Taken') }}
							</th>
							<th class="num">
								{{ t('absence', 'Available') }}
							</th>
							<th class="num">
								{{ t('absence', 'Sick') }}
							</th>
							<th>
								<span class="hidden-visually">{{ t('absence', 'Actions') }}</span>
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="row in shown" :key="row.uid" :class="{ 'employees__row--disabled': row.disabled }">
							<td>
								<router-link class="employees__name" :to="{ name: 'profile-of', params: { uid: row.uid } }">
									<NcAvatar
										:user="row.uid"
										:displayName="row.displayName"
										:size="24"
										disableMenu
										hideStatus />
									{{ row.displayName }}
								</router-link>
							</td>
							<td>
								<span v-if="row.regionCode" class="employees__cell">
									<span><span aria-hidden="true">{{ regionFlag(row.regionCode) }}</span> {{ row.regionCode }}</span>
									<NcChip
										v-if="row.regionIncomplete"
										variant="warning"
										noClose
										:text="t('absence', 'Region needed')" />
									<NcChip
										v-if="row.proposedRegion"
										noClose
										:text="t('absence', 'Requested {code}', { code: row.proposedRegion })" />
								</span>
								<NcChip
									v-else-if="!row.disabled"
									variant="warning"
									noClose
									:text="t('absence', 'No region code')" />
							</td>
							<td>
								<template v-if="row.current">
									{{ formatWeekdays(row.current.weekdays) }}
								</template>
								<NcChip
									v-else-if="row.missing.includes('contract')"
									variant="warning"
									noClose
									:text="t('absence', 'No contract data')" />
							</td>
							<td class="num">
								<template v-if="row.current && row.current.percent !== null">
									{{ t('absence', '{percent}%', { percent: row.current.percent }) }}
								</template>
							</td>
							<td>
								<template v-if="row.contract.start">
									{{ formatDate(row.contract.start) }}
								</template>
								<NcChip
									v-else-if="!row.disabled"
									variant="warning"
									noClose
									:text="t('absence', 'No start date')" />
								<span v-if="row.contract.end" class="employees__muted employees__until">
									{{ t('absence', 'until {date}', { date: formatDate(row.contract.end) }) }}
								</span>
							</td>
							<td>
								<template v-if="row.manager">
									{{ row.manager.displayName }}
								</template>
								<span
									v-else
									class="employees__none"
									:title="t('absence', 'No manager, requests go to HR')">
									{{ t('absence', 'No manager') }}
								</span>
							</td>
							<td class="num">
								<NcChip
									v-if="row.missing.includes('vacation')"
									variant="warning"
									noClose
									:title="t('absence', 'Nothing stored for {year}: the balance counts with the default of {days}', { year, days: fmt(row.annual?.entitlement) })"
									:text="t('absence', 'Not set')" />
								<template v-else>
									{{ fmt(row.annual?.entitlement) }}
								</template>
							</td>
							<td class="num">
								{{ fmt(row.annual?.used) }}
							</td>
							<td class="num lead" :class="balanceTone(row.annual)">
								{{ fmt(row.annual?.available) }}
							</td>
							<td class="num">
								{{ fmt(row.sickDays) }}
							</td>
							<td>
								<NcActions :ariaLabel="t('absence', 'Actions for {name}', { name: row.displayName }, undefined, { escape: false, sanitize: false })">
									<NcActionButton @click="editing = row">
										<template #icon>
											<PencilOutline :size="20" />
										</template>
										{{ t('absence', 'Edit') }}
									</NcActionButton>
								</NcActions>
							</td>
						</tr>
					</tbody>
				</table>
				<NcEmptyContent
					v-if="!filtered.length"
					:name="t('absence', 'No matches')"
					:description="t('absence', 'Nobody matches this search and filter.')">
					<template #icon>
						<AccountGroupOutline :size="20" />
					</template>
				</NcEmptyContent>
			</div>
			<NcButton
				v-if="filtered.length > shown.length"
				class="employees__more"
				@click="limit += PAGE">
				{{ t('absence', 'Load more') }}
			</NcButton>
			<p class="employees__note">
				{{ t('absence', 'Days are the base days HR sets for each person, plus carry-over and adjustments. Without a manager, a person\'s requests go straight to HR.') }}
			</p>
		</template>

		<EmployeeEditDialog
			v-if="editing"
			:uid="editing.uid"
			:displayName="editing.displayName"
			:year="year"
			@close="editing = null"
			@changed="reload" />
		<EmployeesJsonDialog
			v-if="editingJson"
			@close="editingJson = false"
			@saved="onSaved" />
		<RegionReminderDialog v-if="reminding" @close="reminding = false" />
	</div>
</template>

<script setup lang="ts">
import type { EmployeeRow } from '../../types/index.ts'
import type { EmployeeFilterId } from '../../utils/employeeFilters.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import BellRingOutline from 'vue-material-design-icons/BellRingOutline.vue'
import CodeBraces from 'vue-material-design-icons/CodeBraces.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import EmployeeEditDialog from '../../components/EmployeeEditDialog.vue'
import EmployeesJsonDialog from '../../components/EmployeesJsonDialog.vue'
import RegionReminderDialog from '../../components/RegionReminderDialog.vue'
import SkeletonList from '../../components/SkeletonList.vue'
import { download } from '../../icons/materialSymbols.ts'
import api from '../../services/api.ts'
import { useSessionStore } from '../../stores/session.ts'
import { balanceTone } from '../../utils/balance.ts'
import { formatDate } from '../../utils/dates.ts'
import { employeeFilters } from '../../utils/employeeFilters.ts'
import { serverMessage } from '../../utils/errors.ts'
import { latestOnly } from '../../utils/latest.ts'
import { formatNumber } from '../../utils/locale.ts'
import { regionFlag } from '../../utils/regions.ts'
import { formatWeekdays } from '../../utils/weekdays.ts'

/** A chip of the filter row */
interface FilterOption {
	id: EmployeeFilterId
	label: string
	count: number
	warning?: boolean
}

/** Rows shown at first: the whole company on most installs */
const FIRST_PAGE = 200
/** Rows "Load more" adds */
const PAGE = 50

const sessionStore = useSessionStore()
const currentYear = new Date().getFullYear()

const loading = ref(true)
const rows = shallowRef<EmployeeRow[]>([])
const employeesGroupName = ref('')
const contacts = ref(false)
const search = ref('')
const filter = ref<EmployeeFilterId>('all')
const limit = ref(FIRST_PAGE)
const year = ref(currentYear)
const years = [currentYear - 1, currentYear, currentYear + 1]
// The employee open in the editor
const editing = ref<EmployeeRow | null>(null)
const editingJson = ref(false)
const reminding = ref(false)

// Changing the year twice quickly: only the year picked last may land.
const startReload = latestOnly()

const withoutRegion = computed(() => rows.value.filter((row) => row.missing.includes('region')).length)

const filters = computed<FilterOption[]>(() => {
	const chip = (id: EmployeeFilterId, label: string, warning = false) => ({ id, label, warning, count: rows.value.filter(employeeFilters[id]).length })
	const disabled = chip('disabled', t('absence', 'Account disabled'))
	return [
		chip('all', t('absence', 'All')),
		chip('missing', t('absence', 'Missing data'), true),
		chip('missingContract', t('absence', 'Missing contract data'), true),
		chip('missingVacation', t('absence', 'Missing vacation days'), true),
		chip('partTime', t('absence', 'Part-time')),
		chip('startsOrLeaves', t('absence', 'Starts or leaves in {year}', { year: year.value })),
		...(disabled.count > 0 ? [disabled] : []),
	]
})

const filtered = computed(() => {
	const q = search.value.trim().toLowerCase()
	return rows.value.filter((row) => employeeFilters[filter.value](row)
		&& (!q || row.displayName.toLowerCase().includes(q) || row.uid.toLowerCase().includes(q)))
})

const shown = computed(() => filtered.value.slice(0, limit.value))

const exportUrl = computed(() => api.exportBalancesUrl(year.value))

const contactsUrl = computed(() => generateUrl('/apps/contacts/'))

watch(year, () => {
	reload()
})

watch(search, () => {
	limit.value = FIRST_PAGE
})

watch(filter, () => {
	limit.value = FIRST_PAGE
})

onMounted(() => {
	reload()
})

/**
 * Formats a number of days, '' when there is none.
 *
 * @param v the number of days
 */
function fmt(v: number | null | undefined): string {
	return v === null || v === undefined ? '' : formatNumber(v)
}

/**
 * Shows the rows of the filter picked in the radio group.
 *
 * @param id the value of the picked radio button
 */
function pickFilter(id: string): void {
	filter.value = filters.value.find((option) => option.id === id)?.id ?? 'all'
}

/**
 * Loads the employees of the selected year.
 */
async function reload(): Promise<void> {
	const isLatest = startReload()
	loading.value = true
	try {
		const list = await api.listEmployees(year.value)
		if (!isLatest()) {
			return
		}
		rows.value = list.rows
		// The navigation warns about this year's missing data: keep it in step after an edit
		if (year.value === currentYear) {
			sessionStore.missingData = list.rows.filter(employeeFilters.missing).length
		}
		employeesGroupName.value = list.employeesGroupName
		contacts.value = list.contacts
	} catch (e) {
		if (isLatest()) {
			showError(serverMessage(e) || t('absence', 'Could not load the employees'))
		}
	} finally {
		if (isLatest()) {
			loading.value = false
		}
	}
}

/**
 * Closes the dialog that saved and reloads the list.
 */
async function onSaved(): Promise<void> {
	editingJson.value = false
	await reload()
}
</script>

<style scoped lang="scss">
.employees {
	&__sub {
		margin: 4px 0 0;
		color: var(--color-text-maxcontrast);
	}

	&__filters {
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 12px;
	}

	// The row of filter buttons wraps instead of squeezing them
	&__chips > :deep(div > div) {
		flex-wrap: wrap;

		// Each filter as wide as its label, not an equal share of the row
		> * {
			flex: 0 0 auto;
		}
	}

	// Eleven columns: tighter than the shared table so they fit the page
	&__table.tbl {
		th, td {
			padding-inline: 8px;
			vertical-align: middle;
		}
	}

	// Compact warning chips: at full size one chip widened its column enough to
	// push the last columns off the page
	&__table.tbl :deep(.nc-chip) {
		--chip-size: 20px;
		font-size: var(--font-size-small);
	}

	// A value and its warning chip side by side, wrapping with space between
	&__cell {
		display: inline-flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 4px 8px;
	}

	&__name {
		display: inline-flex;
		align-items: center;
		gap: 10px;
		vertical-align: middle;
	}

	&__until {
		display: block;
	}

	&__row--disabled {
		color: var(--color-text-maxcontrast);

		:deep(.avatardiv) {
			opacity: .5;
		}
	}

	&__none {
		color: var(--color-text-maxcontrast);
	}

	&__muted,
	&__note {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__note {
		margin: 0;
	}

	&__more {
		align-self: center;
	}
}

// Amber, not red: the available days are nearly spent, which is worth noticing but is
// not yet the error that an overdrawn balance is. Qualified with the element so it
// outranks the global `.tbl .lead` colour on the same cell.
td.low {
	color: var(--color-warning);
}
</style>
