<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR enters someone's start and end date and their working pattern from a date
  - on (§6.4). A change of pattern is a new row with its own date, so the past
  - keeps the pattern it had.
-->
<template>
	<form ref="formEl" class="contract-editor" @submit.prevent>
		<div class="contract-editor__dates">
			<NcDateTimePickerNative
				:modelValue="toDate(start)"
				type="date"
				:label="t('absence', 'Start date')"
				@update:modelValue="(v) => start = fromDate(v)" />
			<NcDateTimePickerNative
				:modelValue="toDate(end)"
				type="date"
				:label="t('absence', 'End date (optional)')"
				@update:modelValue="(v) => end = fromDate(v)" />
		</div>

		<table class="contract-editor__periods">
			<thead>
				<tr>
					<th>{{ t('absence', 'From') }}</th>
					<th>{{ t('absence', 'Working days') }}</th>
					<th>{{ t('absence', 'Contract') }}</th>
					<th><span class="hidden-visually">{{ t('absence', 'Actions') }}</span></th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="(period, index) in periods" :key="period.key">
					<td>
						<NcDateTimePickerNative
							:modelValue="toDate(period.from)"
							type="date"
							:label="t('absence', 'From')"
							@update:modelValue="(v) => period.from = fromDate(v)" />
					</td>
					<td>
						<div class="contract-editor__days" role="group" :aria-label="t('absence', 'Working days')">
							<NcButton
								v-for="day in weekdays"
								:key="day.iso"
								variant="tertiary"
								:pressed="period.weekdays.includes(day.iso)"
								:aria-label="day.label"
								size="small"
								@update:pressed="(on) => toggle(period, day.iso, on)">
								{{ day.short }}
							</NcButton>
						</div>
					</td>
					<td>
						<NcTextField
							v-model="period.percent"
							class="contract-editor__percent"
							type="number"
							min="1"
							max="100"
							:label="t('absence', 'Percent')" />
					</td>
					<td>
						<NcButton variant="tertiary" :disabled="periods.length === 1" @click="periods.splice(index, 1)">
							{{ t('absence', 'Delete') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>
		<p v-if="problem" class="contract-editor__hint" role="alert">
			{{ problem }}
		</p>

		<div class="contract-editor__actions">
			<NcButton @click="addPeriod">
				<template #icon>
					<Plus :size="20" />
				</template>
				{{ t('absence', 'Add a change') }}
			</NcButton>
		</div>
	</form>
</template>

<script setup lang="ts">
import type { Contract } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref, useTemplateRef, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Plus from 'vue-material-design-icons/Plus.vue'
import api from '../services/api.ts'
import { continuityError, followStartDate } from '../utils/contract.ts'
import { toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { weekOrder } from '../utils/weekdays.ts'

/** A working pattern while it is edited: its date can be cleared, and the percentage is what the field holds */
interface EditedPeriod {
	from: string | null
	weekdays: number[]
	percent: number | string
	key: number
}

const props = defineProps<{
	uid: string
	contract: Contract
}>()

const emit = defineEmits<{
	/** The contract as edited, for figures that follow it before it is saved */
	'update:draft': [contract: Contract]
}>()

let nextKey = 0

const start = ref(props.contract.start)
const end = ref(props.contract.end)
// Newest first, like the history. Without any, the pattern assumed until now
// (Monday to Friday, full time) is there to change, from the start date.
const periods = ref<EditedPeriod[]>(props.contract.periods.length
	? props.contract.periods
			.map((period) => ({ ...period, weekdays: [...period.weekdays], percent: period.percent ?? '', key: nextKey++ }))
			.reverse()
	: [{ from: start.value, weekdays: [1, 2, 3, 4, 5], percent: 100, key: nextKey++ }])

// The pattern that starts on the start date moves along with it
watch(start, (after, before) => {
	for (const period of periods.value) {
		period.from = followStartDate(period.from, before, after)
	}
})

const problem = computed(() => continuityError(start.value, end.value, periods.value.map((period) => period.from)))

// What saving sends, oldest pattern first like the stored contract
const draft = computed<Contract>(() => ({
	start: start.value,
	end: end.value,
	periods: periods.value.map((period) => ({
		from: period.from ?? '',
		weekdays: period.weekdays,
		percent: period.percent === '' ? null : Number(period.percent),
	})).reverse(),
}))
const saved = ref(JSON.stringify(draft.value))
const dirty = computed(() => JSON.stringify(draft.value) !== saved.value)

watch(draft, (contract) => emit('update:draft', contract))

const order = weekOrder()
// In the order of the user's week
const weekdays = [
	{ iso: 1, short: t('absence', 'Mon'), label: t('absence', 'Monday') },
	{ iso: 2, short: t('absence', 'Tue'), label: t('absence', 'Tuesday') },
	{ iso: 3, short: t('absence', 'Wed'), label: t('absence', 'Wednesday') },
	{ iso: 4, short: t('absence', 'Thu'), label: t('absence', 'Thursday') },
	{ iso: 5, short: t('absence', 'Fri'), label: t('absence', 'Friday') },
	{ iso: 6, short: t('absence', 'Sat'), label: t('absence', 'Saturday') },
	{ iso: 7, short: t('absence', 'Sun'), label: t('absence', 'Sunday') },
].sort((a, b) => order.indexOf(a.iso) - order.indexOf(b.iso))

/**
 * @param iso 'YYYY-MM-DD', or null for no date
 */
function toDate(iso: string | null): Date | null {
	return iso ? new Date(iso + 'T00:00:00') : null
}

/**
 * @param date what the date picker holds, null when cleared
 */
function fromDate(date: Date | null): string | null {
	return date ? toIso(date) : null
}

/**
 * @param period the pattern to change
 * @param iso the ISO weekday, Mon=1
 * @param on whether the person works on that day
 */
function toggle(period: EditedPeriod, iso: number, on: boolean) {
	period.weekdays = on
		? [...period.weekdays, iso].sort()
		: period.weekdays.filter((day) => day !== iso)
}

/**
 * Adds a pattern that starts today, as a copy of the newest one.
 */
function addPeriod() {
	const latest = periods.value[0]
	periods.value.unshift({
		from: toIso(new Date()),
		weekdays: latest ? [...latest.weekdays] : [1, 2, 3, 4, 5],
		percent: latest ? latest.percent : 100,
		key: nextKey++,
	})
}

/**
 * Saves the dates and the patterns, which replace the stored contract. The
 * dialog's Save calls it when the contract changed.
 *
 * @throws {Error} when it could not be saved, after saying why
 */
async function save(): Promise<Contract> {
	try {
		const contract = await api.updateContract(props.uid, draft.value)
		saved.value = JSON.stringify(draft.value)
		return contract
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not save the contract'))
		throw e
	}
}

const formEl = useTemplateRef<HTMLFormElement>('formEl')

/**
 * Lets the browser check the fields and point at the first one that is wrong.
 */
function valid(): boolean {
	return formEl.value?.reportValidity() ?? true
}

defineExpose({ dirty, problem, save, valid })
</script>

<style scoped lang="scss">
.contract-editor {
	container-type: inline-size;

	&__dates {
		display: flex;
		flex-wrap: wrap;
		gap: 12px 16px;
		margin-bottom: 12px;
	}

	// Each period is a block on two lines, wherever the editor is shown: the
	// date and the percentage, then the weekdays and Delete. Every field keeps
	// its label, so there is no header row.
	&__periods {
		display: block;
		border-collapse: collapse;

		thead {
			display: none;
		}

		tbody,
		td {
			display: block;
		}

		tr {
			display: grid;
			grid-template-columns: 1fr auto;
			align-items: end;
			gap: 8px;
			padding-block: 8px;
			border-bottom: 1px solid var(--color-border);

			// The server colours every table row on hover: these are fields, not data
			&:hover,
			&:focus,
			&:active {
				background-color: transparent;
			}
		}

		td {
			padding: 0;
		}

		td:nth-child(2) {
			grid-column: 1;
			grid-row: 2;
			align-self: center;
		}

		td:nth-child(3) {
			grid-column: 2;
			grid-row: 1;
		}

		td:nth-child(4) {
			grid-column: 2;
			grid-row: 2;
			justify-self: end;
		}
	}

	&__days {
		display: flex;
		flex-wrap: nowrap;
		gap: 4px;
		// Lines the first day up with the date field above
		padding-inline-start: 2px;

		:deep(.button-vue) {
			min-width: auto;
			padding-inline: 0;
		}
	}

	&__percent {
		max-width: 110px;
	}

	&__hint {
		color: var(--color-text-maxcontrast);
		margin: 8px 0;
	}

	&__actions {
		display: flex;
		justify-content: space-between;
		margin-top: 12px;
	}
}
</style>
