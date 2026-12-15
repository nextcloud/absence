<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - The day carried-over days expire (§6.2): a month, or none to keep them all
  - year, and a day of that month.
-->
<template>
	<div class="expiry-field">
		<NcSelect
			class="expiry-field__month"
			:modelValue="monthOption"
			:options="monthOptions"
			:clearable="false"
			:disabled="disabled"
			:inputLabel="t('absence', 'Carried days expire on')"
			:helperText="helperText"
			@update:modelValue="pickMonth" />
		<NcSelect
			v-if="picked"
			class="expiry-field__day"
			:modelValue="dayOption"
			:options="dayOptions"
			:clearable="false"
			:disabled="disabled"
			:inputLabel="t('absence', 'Day')"
			@update:modelValue="pickDay" />
	</div>
</template>

<script setup lang="ts">
import { getMonthNames, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { expiryDaysIn, parseMonthDay, toMonthDay } from '../utils/carryOver.ts'
import { formatNumber } from '../utils/locale.ts'

interface Option {
	/** The month or day, 1 for January; 0 for never */
	id: number
	label: string
}

const props = defineProps<{
	/** 'MM-DD', or '' for never */
	modelValue: string
	disabled?: boolean
	helperText?: string
}>()

const emit = defineEmits<{
	'update:modelValue': [value: string]
}>()

const picked = computed(() => parseMonthDay(props.modelValue))

const monthOptions: Option[] = [
	{ id: 0, label: t('absence', 'Kept all year') },
	...getMonthNames().map((name, index) => ({ id: index + 1, label: name })),
]
const monthOption = computed(() => monthOptions[picked.value?.month ?? 0])

const dayOptions = computed<Option[]>(() => Array.from({ length: picked.value ? expiryDaysIn(picked.value.month) : 0 }, (_, index) => ({ id: index + 1, label: formatNumber(index + 1) })))
const dayOption = computed(() => dayOptions.value[(picked.value?.day ?? 1) - 1])

/**
 * @param option the month picked; the day picked before stays where the month has it, else it is the month's last
 */
function pickMonth(option: Option | null) {
	if (option) {
		emit('update:modelValue', toMonthDay(option.id || null, picked.value?.day ?? null))
	}
}

/**
 * @param option the day picked
 */
function pickDay(option: Option | null) {
	if (option && picked.value) {
		emit('update:modelValue', toMonthDay(picked.value.month, option.id))
	}
}
</script>

<style scoped lang="scss">
.expiry-field {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	column-gap: 8px;

	// Narrower than the 260 px NcSelect takes by default
	.expiry-field__month.select {
		flex: 1 1 180px;
		min-width: 0;
	}

	.expiry-field__day.select {
		flex: 0 0 96px;
		min-width: 0;
	}
}
</style>
