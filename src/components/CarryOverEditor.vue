<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR overrides the company carry-over setting for one person (§6.2): the
  - policy, and for it the limit and the expiry day, next to the company's. It
  - applies from the next rollover on.
-->
<template>
	<form ref="formEl" class="carry-over" @submit.prevent>
		<NcRadioGroup :modelValue="choice" :label="t('absence', 'Carry-over')" @update:modelValue="choose">
			<NcCheckboxRadioSwitch v-for="entry in options" :key="entry.id" :value="entry.id">
				{{ entry.label }}
			</NcCheckboxRadioSwitch>
		</NcRadioGroup>
		<div v-if="choice === 'capped' || choice === 'unlimited'" class="carry-over__fields">
			<NcTextField
				v-if="choice === 'capped'"
				v-model="cap"
				class="carry-over__field"
				type="number"
				min="0"
				max="9999"
				step="1"
				required
				:label="t('absence', 'Carry-over limit (days)')"
				:helperText="companyCap" />
			<CarryOverExpiryField
				v-model="expiry"
				class="carry-over__field"
				:helperText="companyExpiry" />
		</div>
		<p class="carry-over__note">
			{{ t('absence', 'Company setting: {rule}', { rule: describeCarryOverRule(carryOver.company) }) }}
		</p>
		<p class="carry-over__note">
			{{ t('absence', 'A change applies from the rollover into {year}. Days already carried over keep the rule they were carried with.', { year: carryOver.nextRollover }) }}
		</p>
	</form>
</template>

<script setup lang="ts">
import type { CarryOverPolicy, ProfileCarryOver } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref, useTemplateRef } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CarryOverExpiryField from './CarryOverExpiryField.vue'
import api from '../services/api.ts'
import { describeCarryOverRule, formatMonthDay } from '../utils/carryOver.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatNumber } from '../utils/locale.ts'

/** The company setting, or a rule of the person's own */
type Choice = 'company' | CarryOverPolicy

interface ChoiceOption {
	id: Choice
	label: string
}

const props = defineProps<{
	uid: string
	carryOver: ProfileCarryOver
}>()

const options: ChoiceOption[] = [
	{ id: 'company', label: t('absence', 'Use the company setting') },
	{ id: 'none', label: t('absence', 'No carry-over') },
	{ id: 'capped', label: t('absence', 'Up to a limit') },
	{ id: 'unlimited', label: t('absence', 'Unlimited') },
]

const own = props.carryOver.override
const company = props.carryOver.company
const choice = ref<Choice>(own?.policy ?? 'company')
// A rule of their own starts from the company's limit and day
const cap = ref<number | string>(own?.cap ?? company.cap)
const expiry = ref(own ? own.expiry : company.expiry)

const companyCap = computed(() => (company.policy === 'capped'
	? n('absence', 'Company setting: {days} day', 'Company setting: {days} days', company.cap, { days: formatNumber(company.cap) })
	: t('absence', 'Company setting: {rule}', { rule: describeCarryOverRule(company) })))

const companyExpiry = computed(() => {
	if (company.policy === 'none') {
		return t('absence', 'Company setting: no carry-over')
	}
	return company.expiry
		? t('absence', 'Company setting: {date}', { date: formatMonthDay(company.expiry) })
		: t('absence', 'Company setting: kept all year')
})

/**
 * @param id the value of the radio button picked
 */
function choose(id: string) {
	const picked = options.find((entry) => entry.id === id)
	if (picked) {
		choice.value = picked.id
	}
}

// What saving sends: policy null puts the person back on the company setting
const rule = computed(() => (choice.value === 'company'
	? { policy: null }
	: {
			policy: choice.value,
			cap: choice.value === 'capped' ? Number(cap.value) : null,
			expiry: choice.value === 'none' ? null : expiry.value,
		}))
const saved = ref(JSON.stringify(rule.value))
const dirty = computed(() => JSON.stringify(rule.value) !== saved.value)

/**
 * Saves the rule, or puts the person back on the company setting. The
 * dialog's Save calls it when the rule changed.
 *
 * @throws {Error} when it could not be saved, after saying why
 */
async function save(): Promise<ProfileCarryOver> {
	try {
		const carryOver = await api.updateCarryOver(props.uid, rule.value)
		saved.value = JSON.stringify(rule.value)
		return carryOver
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not save the carry-over'))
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

defineExpose({ dirty, save, valid })
</script>

<style scoped lang="scss">
.carry-over {
	&__fields {
		display: flex;
		flex-wrap: wrap;
		gap: 12px 16px;
		margin-top: 12px;
	}

	&__field {
		max-width: 320px;
	}

	&__note {
		color: var(--color-text-maxcontrast);
		margin: 8px 0 0;
	}
}
</style>
