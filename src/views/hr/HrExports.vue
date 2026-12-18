<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="page page--narrow page--flat">
		<header class="page__header">
			<h2 class="page__title">
				{{ t('absence', 'Exports') }}
			</h2>
		</header>

		<div class="tiles tiles--wide">
			<div class="surface card">
				<h3>
					<FileDelimitedOutline :size="20" />
					{{ t('absence', 'Requests') }}
				</h3>
				<p>{{ t('absence', 'The leave requests overlapping a month or a date range, as CSV, narrowed to the people, types and statuses you pick.') }}</p>
				<div class="card__row">
					<NcSelect
						v-model="month"
						class="card__group"
						:options="monthOptions"
						:placeholder="t('absence', 'Pick a month')"
						:inputLabel="t('absence', 'Month')" />
				</div>
				<div class="card__row">
					<NcDateTimePickerNative v-model="from" type="date" :label="t('absence', 'From')" />
					<NcDateTimePickerNative v-model="to" type="date" :label="t('absence', 'To')" />
				</div>
				<PeopleFilters v-model="people" />
				<!-- Filters like the people ones above: the placeholders name them -->
				<div class="card__row">
					<NcSelect
						v-model="type"
						class="card__group"
						:options="leaveTypesStore.leaveTypes"
						label="label"
						:placeholder="t('absence', 'All types')"
						labelOutside
						:aria-label-combobox="t('absence', 'Type')" />
					<NcSelect
						v-model="status"
						class="card__group"
						:options="statusOptions"
						:placeholder="t('absence', 'All statuses')"
						labelOutside
						:aria-label-combobox="t('absence', 'Status')" />
				</div>
				<NcButton
					class="dl"
					variant="primary"
					:href="requestsUrl ?? undefined"
					:disabled="!requestsUrl">
					<template #icon>
						<NcIconSvgWrapper :svg="download" :size="20" />
					</template>
					{{ t('absence', 'Download requests CSV') }}
				</NcButton>
			</div>

			<div class="surface card">
				<h3>
					<ScaleBalance :size="20" />
					{{ t('absence', 'Balances') }}
				</h3>
				<p>{{ t('absence', 'Per-employee entitlement, taken and available days and carry-over for a year.') }}</p>
				<div class="card__row">
					<NcSelect
						v-model="year"
						:options="years"
						:clearable="false"
						:inputLabel="t('absence', 'Year')" />
					<NcSelect
						v-model="balancesGroup"
						class="card__group"
						:options="groupOptions"
						:clearable="false"
						label="displayName"
						:inputLabel="t('absence', 'Group')" />
				</div>
				<NcButton class="dl" variant="primary" :href="balancesUrl">
					<template #icon>
						<NcIconSvgWrapper :svg="download" :size="20" />
					</template>
					{{ t('absence', 'Download balances CSV') }}
				</NcButton>
			</div>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { Group, LeaveType, PeopleFilterValues, RequestStatus } from '../../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import FileDelimitedOutline from 'vue-material-design-icons/FileDelimitedOutline.vue'
import ScaleBalance from 'vue-material-design-icons/ScaleBalance.vue'
import PeopleFilters from '../../components/PeopleFilters.vue'
import { download } from '../../icons/materialSymbols.ts'
import api from '../../services/api.ts'
import { useLeaveTypesStore } from '../../stores/leaveTypes.ts'
import { toIso } from '../../utils/dates.ts'
import { locale } from '../../utils/locale.ts'
import { STATUSES, statusMeta } from '../../utils/status.ts'

/** An entry of the status filter */
interface StatusOption {
	value: RequestStatus
	label: string
}

/** An entry of the month picker */
interface MonthOption {
	first: Date
	label: string
}

const leaveTypesStore = useLeaveTypesStore()

const now = new Date()
const everyone = reactive<Group>({ id: '', displayName: t('absence', 'All employees') })

const from = ref<Date | null>(new Date(now.getFullYear(), 0, 1))
const to = ref<Date | null>(new Date(now.getFullYear(), 11, 31))
const year = ref(now.getFullYear())
const years = [now.getFullYear() - 1, now.getFullYear(), now.getFullYear() + 1]
const groups = ref<Group[]>([])
const people = ref<PeopleFilterValues>({ group: null, manager: null, region: null })
const type = ref<LeaveType | null>(null)
const status = ref<StatusOption | null>(null)
const statusOptions = STATUSES.map((value) => ({ value, label: statusMeta(value).label }))
const month = ref<MonthOption | null>(null)
// The months of last year and this one, the latest first
const monthOptions: MonthOption[] = Array.from({ length: 24 }, (_, index) => {
	const first = new Date(now.getFullYear(), 11 - index, 1)
	return { first, label: first.toLocaleDateString(locale(), { month: 'long', year: 'numeric' }) }
})

// A month picked fills the range, which stays editable
watch(month, (picked) => {
	if (picked) {
		from.value = picked.first
		to.value = new Date(picked.first.getFullYear(), picked.first.getMonth() + 1, 0)
	}
})
const balancesGroup = ref<Group | null>(everyone)

const groupOptions = computed<Group[]>(() => [everyone, ...groups.value])

/** Null while a date is cleared: there is no range to export then. */
const requestsUrl = computed<string | null>(() => {
	if (!from.value || !to.value) {
		return null
	}
	return api.exportRequestsUrl(toIso(from.value), toIso(to.value), {
		...people.value,
		typeId: type.value?.id ?? null,
		status: status.value?.value ?? null,
	})
})

const balancesUrl = computed<string>(() => api.exportBalancesUrl(year.value, balancesGroup.value?.id || ''))

onMounted(async () => {
	try {
		groups.value = await api.listGroups()
	} catch {
		// The filter stays at "All employees": the export works without it.
		showError(t('absence', 'Could not load the groups to filter by'))
	}
})
</script>

<style scoped lang="scss">

// Export cards hold a form, so they need more width than a stat tile.
.tiles--wide {
	grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
}

.card {
	display: flex;
	flex-direction: column;
	gap: 12px;

	h3 {
		display: flex;
		align-items: center;
		gap: 8px;
		margin: 0;
	}
	p { margin: 0; color: var(--color-text-maxcontrast); }

	&__row {
		display: flex;
		gap: 12px;
		flex-wrap: wrap;
	}

	&__group {
		min-width: 200px;
		flex: 1 1 200px;
	}
}

.dl {
	align-self: flex-start;
}
</style>
