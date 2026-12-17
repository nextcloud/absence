<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="page">
		<header class="page__header">
			<h2 class="page__title">
				{{ t('absence', 'Public holidays') }}
			</h2>
			<div class="page__tools">
				<NcSelect
					v-model="region"
					:options="regionOptions"
					:clearable="false"
					label="label"
					:inputLabel="t('absence', 'Region')" />
				<NcSelect
					v-model="year"
					:options="years"
					:clearable="false"
					:inputLabel="t('absence', 'Year')" />
				<NcButton :disabled="!shown.length" @click="download">
					<template #icon>
						<DownloadOutline :size="20" />
					</template>
					{{ t('absence', 'Download') }}
				</NcButton>
				<NcButton @click="openHistory">
					<template #icon>
						<History :size="20" />
					</template>
					{{ t('absence', 'History') }}
				</NcButton>
				<NcButton v-if="session.isHr" @click="openImport">
					<template #icon>
						<NcIconSvgWrapper :svg="upload" :size="20" />
					</template>
					{{ t('absence', 'Import') }}
				</NcButton>
				<NcButton v-if="canEdit" variant="primary" @click="edit(null)">
					<template #icon>
						<Plus :size="20" />
					</template>
					{{ t('absence', 'Add') }}
				</NcButton>
			</div>
		</header>

		<div class="holidays__intro">
			<p v-if="session.isHr">
				{{ t('absence', 'People get the days of their region code, its country and * (everywhere): DE-BY gets DE-BY, DE and *.') }}
			</p>
			<p v-else-if="ownCode">
				{{ holidaySources(ownCode) }}
			</p>
			<p v-else>
				{{ t('absence', 'You have no region code yet, so only the public holidays for everyone apply.') }}
				<RouterLink :to="{ name: 'profile' }">
					{{ t('absence', 'Set it on your profile') }}
				</RouterLink>
			</p>
			<p v-if="!canEdit">
				{{ t('absence', 'Only HR edits public holidays.') }}
			</p>
		</div>
		<p v-if="session.isHr" class="holidays__who">
			{{ session.holidaysEveryoneEdits ? t('absence', 'Who may edit: everyone.') : t('absence', 'Who may edit: HR only.') }}
			<RouterLink :to="{ name: 'hr-settings' }">
				{{ t('absence', 'Change in Settings') }}
			</RouterLink>
		</p>

		<SkeletonList v-if="loading" :rows="6" />

		<div v-else class="table-wrap">
			<table class="tbl">
				<thead>
					<tr>
						<th>{{ t('absence', 'Date') }}</th>
						<th>{{ t('absence', 'Region') }}</th>
						<th>{{ t('absence', 'Name') }}</th>
						<th v-if="canEdit" />
					</tr>
				</thead>
				<tbody>
					<tr v-for="holiday in shown" :key="holiday.id + '-' + holiday.date" :class="{ holidays__past: holiday.date < today }">
						<td>{{ formatDate(holiday.date) }}</td>
						<td>
							<span class="holidays__region"><span aria-hidden="true">{{ regionFlag(holiday.region) }}</span> {{ regionLabel(holiday.region) }}</span>
						</td>
						<td>
							{{ holiday.label }}
							<span v-if="holiday.recurring" class="holidays__recurring">{{ t('absence', 'every year') }}</span>
							<div v-if="byline(holiday)" class="holidays__byline">
								{{ byline(holiday) }}
							</div>
						</td>
						<td v-if="canEdit" class="holidays__actions">
							<NcButton variant="tertiary" :ariaLabel="t('absence', 'Edit {name}', { name: holiday.label }, undefined, { escape: false, sanitize: false })" @click="edit(holiday)">
								<template #icon>
									<PencilOutline :size="20" />
								</template>
							</NcButton>
							<NcButton variant="tertiary" :ariaLabel="t('absence', 'Delete {name}', { name: holiday.label }, undefined, { escape: false, sanitize: false })" @click="deleting = holiday">
								<template #icon>
									<Delete :size="20" />
								</template>
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
			<NcEmptyContent
				v-if="!shown.length"
				:name="t('absence', 'No public holidays for {year}', { year })"
				:description="canEdit ? t('absence', 'Add them one by one, or import a whole year as JSON.') : ''">
				<template #icon>
					<PartyPopper :size="20" />
				</template>
			</NcEmptyContent>
		</div>

		<HolidayEditDialog
			v-if="editing"
			:holiday="editing.holiday"
			:year="year"
			:region="region.code"
			@close="editing = null"
			@saved="onSaved" />

		<NcDialog
			v-if="deleting"
			:name="t('absence', 'Delete {name}?', { name: deleting.label }, undefined, { escape: false, sanitize: false })"
			:open="true"
			size="small"
			@update:open="(open) => !open && !removing && (deleting = null)">
			<p>
				{{ deleting.recurring
					? t('absence', 'This is a recurring entry: it is deleted from every year, not only from {year}.', { year })
					: t('absence', 'This deletes the entry of {date}. It is not a recurring entry.', { date: formatDate(deleting.date) }) }}
			</p>
			<template #actions>
				<NcButton :disabled="removing" @click="deleting = null">
					{{ t('absence', 'Cancel') }}
				</NcButton>
				<NcButton variant="error" :disabled="removing" @click="remove">
					{{ deleting.recurring ? t('absence', 'Delete from every year') : t('absence', 'Delete') }}
				</NcButton>
			</template>
		</NcDialog>

		<HolidayImportDialog
			v-if="importing"
			v-model:json="json"
			@close="importing = false"
			@imported="onImported" />

		<HolidayHistoryDialog v-if="history" :history="history" @close="history = null" />
	</div>
</template>

<script setup lang="ts">
import type { Holiday, HolidayChange } from '../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import DownloadOutline from 'vue-material-design-icons/DownloadOutline.vue'
import History from 'vue-material-design-icons/History.vue'
import PartyPopper from 'vue-material-design-icons/PartyPopper.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Delete from 'vue-material-design-icons/TrashCanOutline.vue'
import HolidayEditDialog from '../components/HolidayEditDialog.vue'
import HolidayHistoryDialog from '../components/HolidayHistoryDialog.vue'
import HolidayImportDialog from '../components/HolidayImportDialog.vue'
import SkeletonList from '../components/SkeletonList.vue'
import { upload } from '../icons/materialSymbols.ts'
import api from '../services/api.ts'
import { useSessionStore } from '../stores/session.ts'
import { formatDate, toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatRegionCode } from '../utils/holidays.ts'
import { latestOnly } from '../utils/latest.ts'
import { holidayAppliesTo, holidaySources, regionFlag, regionLabel } from '../utils/regions.ts'

const sessionStore = useSessionStore()

/**
 * An entry of the region filter. `code` is a region code, '' for all of them;
 * `mine` shows every day that applies to the viewer's code, not only its own.
 */
interface RegionOption {
	id: string
	label: string
	code: string
	mine: boolean
}

const currentYear = new Date().getFullYear()
const all: RegionOption = { id: '', label: t('absence', 'All regions'), code: '', mine: false }
const today = toIso(new Date())

const loading = ref(true)
const holidays = shallowRef<Holiday[]>([])
const year = ref(currentYear)
const years = [currentYear - 1, currentYear, currentYear + 1, currentYear + 2]
const session = computed(() => sessionStore.session)

/** The viewer's region code such as `DE-BY`, '' when they set none */
const ownCode = computed(() => formatRegionCode(session.value.holidayCountry ?? '', session.value.holidayRegion ?? ''))

const mine = computed<RegionOption | null>(() => (ownCode.value
	? { id: 'mine', label: t('absence', 'Your public holidays ({code})', { code: ownCode.value }), code: ownCode.value, mine: true }
	: null))

// Opens on one's own days when a region is set, HR included: "All regions" is one pick away
const region = shallowRef<RegionOption>(mine.value ?? all)
// The holiday being edited, or null in it to add one
const editing = shallowRef<{ holiday: Holiday | null } | null>(null)
// The holiday whose deletion waits for a confirmation
const deleting = ref<Holiday | null>(null)
const removing = ref(false)
const importing = ref(false)
const json = ref('')
const history = shallowRef<HolidayChange[] | null>(null)

// Changing the year twice quickly: only the year picked last may land.
const startLoad = latestOnly()

const canEdit = computed(() => sessionStore.session.canEditHolidays)

const regionOptions = computed<RegionOption[]>(() => {
	const codes = [...new Set(holidays.value.map((h) => h.region))].sort()
	const own = mine.value ? [mine.value] : []
	return [all, ...own, ...codes.map((code) => ({ id: code, label: `${regionFlag(code)} ${regionLabel(code)}`.trim(), code, mine: false }))]
})

const shown = computed(() => {
	const { code, mine: applying } = region.value
	if (code === '') {
		return holidays.value
	}
	return holidays.value.filter((h) => (applying ? holidayAppliesTo(h.region, code) : h.region === code))
})

watch(year, () => {
	load()
})

onMounted(() => {
	load()
})

/**
 * Loads the holidays of the selected year.
 */
async function load(): Promise<void> {
	const isLatest = startLoad()
	loading.value = true
	try {
		const list = await api.listHolidays(year.value)
		if (isLatest()) {
			holidays.value = list
		}
	} catch {
		if (isLatest()) {
			showError(t('absence', 'Could not load the public holidays'))
		}
	} finally {
		if (isLatest()) {
			loading.value = false
		}
	}
}

/**
 * Opens the form on a holiday, or empty to add one.
 *
 * @param holiday the holiday to edit, null to add one
 */
function edit(holiday: Holiday | null): void {
	editing.value = { holiday }
}

/**
 * Closes the form once its holiday is saved, and shows the list as it is now.
 */
async function onSaved(): Promise<void> {
	editing.value = null
	await load()
}

/**
 * Deletes the holiday that waits for a confirmation.
 */
async function remove(): Promise<void> {
	const holiday = deleting.value
	removing.value = true
	try {
		if (!holiday) {
			throw new Error('No public holiday to delete')
		}
		await api.deleteHoliday(holiday.id)
		showSuccess(holiday.recurring
			? t('absence', '{name} deleted from every year', { name: holiday.label }, undefined, { escape: false, sanitize: false })
			: t('absence', '{name} deleted', { name: holiday.label }, undefined, { escape: false, sanitize: false }))
		deleting.value = null
		await load()
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not delete the public holiday'))
	} finally {
		removing.value = false
	}
}

/**
 * Opens the import dialog.
 */
function openImport(): void {
	importing.value = true
}

/**
 * Closes the import once it went through, and shows the list as it is now.
 */
async function onImported(): Promise<void> {
	importing.value = false
	json.value = ''
	await load()
}

/**
 * Who added and who changed a holiday, '' when nobody is known.
 *
 * @param holiday the holiday of the row
 */
function byline(holiday: Holiday): string {
	if (holiday.createdByName && holiday.updatedByName) {
		return t('absence', 'Added by {added} · changed by {changed}', { added: holiday.createdByName, changed: holiday.updatedByName }, undefined, { escape: false, sanitize: false })
	}
	if (holiday.createdByName) {
		return t('absence', 'Added by {name}', { name: holiday.createdByName }, undefined, { escape: false, sanitize: false })
	}
	return holiday.updatedByName ? t('absence', 'Changed by {name}', { name: holiday.updatedByName }, undefined, { escape: false, sanitize: false }) : ''
}

/**
 * Loads the history and opens its dialog.
 */
async function openHistory(): Promise<void> {
	try {
		history.value = await api.holidayHistory()
	} catch {
		showError(t('absence', 'Could not load the history'))
	}
}

/**
 * Downloads the shown holidays as a JSON file.
 */
function download(): void {
	// The import format, so a year can be edited and imported again
	const list = shown.value.map(({ date, region, label, recurring }) => ({ date, region, label, recurring }))
	const link = document.createElement('a')
	link.href = URL.createObjectURL(new Blob([JSON.stringify(list, null, '\t')], { type: 'application/json' }))
	link.download = `holidays-${year.value}${region.value.code ? '-' + region.value.code : ''}.json`
	link.click()
	URL.revokeObjectURL(link.href)
}
</script>

<style scoped lang="scss">
.holidays {
	&__intro {
		margin-block-end: calc(2 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
	}

	&__region {
		font-variant-numeric: tabular-nums;
		font-weight: 600;
	}

	&__intro a,
	&__who a {
		text-decoration: underline;
	}

	&__who {
		margin-block-end: calc(2 * var(--default-grid-baseline));
	}

	&__past td {
		color: var(--color-text-maxcontrast);
	}

	&__byline {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__recurring {
		margin-inline-start: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
	}

	&__actions {
		display: flex;
		justify-content: flex-end;
	}
}
</style>
