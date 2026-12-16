<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - The changes of the batch changes page (§6.5a), one card each, switched on
  - as needed.
-->
<template>
	<div class="cards">
		<section class="card" :class="{ 'card--off': !form.adjustment.on }">
			<div class="card__head">
				<CalendarPlusOutline :size="22" class="card__icon" />
				<div class="card__title">
					<strong>{{ t('absence', 'Adjust the allowance') }}</strong>
					<span>{{ t('absence', 'Add or remove days for one year only') }}</span>
				</div>
				<NcCheckboxRadioSwitch v-model="form.adjustment.on" type="switch" :aria-label="t('absence', 'Adjust the allowance')" />
			</div>
			<template v-if="form.adjustment.on">
				<div class="card__fields">
					<NcSelect
						v-model="form.adjustment.year"
						class="card__year"
						:options="years"
						:clearable="false"
						:inputLabel="t('absence', 'Year')" />
					<NcTextField
						v-model="form.adjustment.days"
						class="card__days"
						type="number"
						step="1"
						min="-366"
						max="366"
						:label="t('absence', 'Days')" />
					<NcTextField
						:modelValue="form.adjustment.note"
						class="card__wide"
						:label="t('absence', 'Note')"
						:placeholder="t('absence', 'Why, for each person\'s history')"
						@update:modelValue="form.adjustment.note = String($event)" />
				</div>
				<NcCheckboxRadioSwitch v-model="form.adjustment.proRata">
					{{ t('absence', 'Pro-rata for part-time and for people who start or leave during the year') }}
				</NcCheckboxRadioSwitch>
				<p class="card__hint">
					{{ t('absence', 'Adds to what each person already has, for {year} only: the following years are not affected. A negative number removes days.', { year: form.adjustment.year }) }}
				</p>
			</template>
		</section>

		<section class="card" :class="{ 'card--off': !form.allowance.on }">
			<div class="card__head">
				<CalendarSync :size="22" class="card__icon" />
				<div class="card__title">
					<strong>{{ t('absence', 'Set the yearly allowance') }}</strong>
					<span>{{ t('absence', 'The vacation days of a year, kept for the following years') }}</span>
				</div>
				<NcCheckboxRadioSwitch v-model="form.allowance.on" type="switch" :aria-label="t('absence', 'Set the yearly allowance')" />
			</div>
			<template v-if="form.allowance.on">
				<div class="card__fields">
					<NcSelect
						v-model="form.allowance.year"
						class="card__year"
						:options="years"
						:clearable="false"
						:inputLabel="t('absence', 'From')" />
					<NcTextField
						v-model="form.allowance.days"
						class="card__days"
						type="number"
						step="1"
						min="0"
						max="366"
						:label="t('absence', 'Days')" />
				</div>
				<p class="card__hint">
					{{ t('absence', 'Replaces the vacation days of {year}, and the following years start from them. For a one-time change in {year}, adjust the allowance instead.', { year: form.allowance.year }) }}
				</p>
			</template>
		</section>

		<section class="card" :class="{ 'card--off': !form.region.on }">
			<div class="card__head">
				<MapMarkerOutline :size="22" class="card__icon" />
				<div class="card__title">
					<strong>{{ t('absence', 'Set the region') }}</strong>
					<span>{{ t('absence', 'Decides which public holidays apply') }}</span>
				</div>
				<NcCheckboxRadioSwitch v-model="form.region.on" type="switch" :aria-label="t('absence', 'Set the region')" />
			</div>
			<NcSelect
				v-if="form.region.on"
				:modelValue="regionItem"
				:options="regionItems"
				:filter="filterRegionPickerItems"
				:selectable="(item: RegionPickerItem) => !item.heading"
				:inputLabel="t('absence', 'Country or region')"
				label="label"
				@update:modelValue="pickRegion">
				<template #option="item">
					<strong v-if="item.heading">{{ item.label }}</strong>
					<span v-else>{{ item.flag }} {{ item.label }} <span class="card__code">{{ item.code }}</span></span>
				</template>
				<template #selected-option="item">
					<span>{{ item.flag }} {{ item.label }} <span class="card__code">{{ item.code }}</span></span>
				</template>
			</NcSelect>
		</section>

		<section class="card" :class="{ 'card--off': !form.carryOver.on }">
			<div class="card__head">
				<CalendarArrowRight :size="22" class="card__icon" />
				<div class="card__title">
					<strong>{{ t('absence', 'Set the carry-over rule') }}</strong>
					<span>{{ t('absence', 'What happens to days left at the end of the year') }}</span>
				</div>
				<NcCheckboxRadioSwitch v-model="form.carryOver.on" type="switch" :aria-label="t('absence', 'Set the carry-over rule')" />
			</div>
			<template v-if="form.carryOver.on">
				<NcRadioGroup
					:modelValue="form.carryOver.policy"
					:label="t('absence', 'Carry-over')"
					hideLabel
					@update:modelValue="pickPolicy">
					<NcCheckboxRadioSwitch v-for="option in policies" :key="option.id" :value="option.id">
						{{ option.label }}
					</NcCheckboxRadioSwitch>
				</NcRadioGroup>
				<div v-if="form.carryOver.policy === 'capped' || form.carryOver.policy === 'unlimited'" class="card__fields">
					<NcTextField
						v-if="form.carryOver.policy === 'capped'"
						v-model="form.carryOver.cap"
						class="card__days"
						type="number"
						min="0"
						step="1"
						:label="t('absence', 'Limit (days)')" />
					<CarryOverExpiryField v-model="form.carryOver.expiry" class="card__wide" />
				</div>
				<p class="card__hint">
					{{ t('absence', 'Applies from the next rollover. Days already carried over keep the rule they were carried with.') }}
				</p>
			</template>
		</section>
	</div>
</template>

<script setup lang="ts">
import type { BatchForm } from '../utils/batch.ts'
import type { RegionPickerItem } from '../utils/regions.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CalendarArrowRight from 'vue-material-design-icons/CalendarArrowRight.vue'
import CalendarPlusOutline from 'vue-material-design-icons/CalendarPlusOutline.vue'
import CalendarSync from 'vue-material-design-icons/CalendarSync.vue'
import MapMarkerOutline from 'vue-material-design-icons/MapMarkerOutline.vue'
import CarryOverExpiryField from './CarryOverExpiryField.vue'
import api from '../services/api.ts'
import { serverMessage } from '../utils/errors.ts'
import { filterRegionPickerItems, regionPickerItems } from '../utils/regions.ts'

const form = defineModel<BatchForm>({ required: true })

const props = defineProps<{
	/** The running year */
	year: number
}>()

const years = [props.year - 1, props.year, props.year + 1]
const policies: { id: BatchForm['carryOver']['policy'], label: string }[] = [
	{ id: 'company', label: t('absence', 'Use the company setting') },
	{ id: 'none', label: t('absence', 'No carry-over') },
	{ id: 'capped', label: t('absence', 'Up to a limit') },
	{ id: 'unlimited', label: t('absence', 'Unlimited') },
]

const regionCodes = ref<string[]>([])
const regionItems = computed(() => regionPickerItems(regionCodes.value, ''))
const regionItem = computed(() => regionItems.value.find((item) => item.code !== '' && item.code === form.value.region.code) ?? null)

onMounted(async () => {
	try {
		regionCodes.value = await api.listHolidayRegions()
	} catch (error) {
		showError(serverMessage(error) || t('absence', 'Could not load the regions'))
	}
})

/**
 * @param id the carry-over choice picked
 */
function pickPolicy(id: string): void {
	form.value.carryOver.policy = policies.find((option) => option.id === id)?.id ?? 'company'
}

/**
 * @param item the region picked, null when cleared
 */
function pickRegion(item: RegionPickerItem | null): void {
	form.value.region.code = item?.code ?? ''
}
</script>

<style scoped lang="scss">
.cards {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.card {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);

	&--off {
		background-color: var(--color-background-hover);
	}

	&__head {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 3);
	}

	&__icon {
		flex: none;
		color: var(--color-primary-element);

		.card--off & {
			color: var(--color-text-maxcontrast);
		}
	}

	&__title {
		display: flex;
		flex: 1;
		flex-direction: column;
		min-width: 0;
		line-height: 1.3;

		span {
			color: var(--color-text-maxcontrast);
		}
	}

	&__fields {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__year {
		width: 120px;
	}

	&__days {
		width: 120px;
		flex: none;
	}

	&__wide {
		flex: 1 1 220px;
	}

	&__hint {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__code {
		color: var(--color-text-maxcontrast);
	}
}
</style>
