<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR overrides the company carry-over setting for one person (§6.2): the
  - policy, and for it the limit and the expiry day, next to the company's. It
  - applies from the next rollover on.
-->
<template>
	<form class="carry-over" @submit.prevent="save">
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
			<NcTextField
				:modelValue="expiry"
				class="carry-over__field"
				placeholder="03-31"
				pattern="(0[13578]|1[02])-(0[1-9]|[12][0-9]|3[01])|(0[469]|11)-(0[1-9]|[12][0-9]|30)|02-(0[1-9]|[12][0-9])"
				:label="t('absence', 'Carried days expire on')"
				:helperText="companyExpiry"
				@update:modelValue="(value) => expiry = String(value)" />
		</div>
		<p class="carry-over__note">
			{{ t('absence', 'Company setting: {rule}', { rule: describeCarryOverRule(carryOver.company) }) }}
		</p>
		<p class="carry-over__note">
			{{ t('absence', 'A change applies from the rollover into {year}. Days already carried over keep the rule they were carried with.', { year: carryOver.nextRollover }) }}
		</p>
		<div class="carry-over__actions">
			<NcButton type="submit" variant="primary" :disabled="saving">
				{{ t('absence', 'Save') }}
			</NcButton>
		</div>
	</form>
</template>

<script setup lang="ts">
import type { CarryOverPolicy, ProfileCarryOver } from '../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcTextField from '@nextcloud/vue/components/NcTextField'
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

const emit = defineEmits<{
	saved: [carryOver: ProfileCarryOver]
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
const saving = ref(false)

const companyCap = computed(() => (company.policy === 'capped'
	? n('absence', 'Company setting: {days} day', 'Company setting: {days} days', company.cap, { days: formatNumber(company.cap) })
	: t('absence', 'Company setting: {rule}', { rule: describeCarryOverRule(company) })))

const companyExpiry = computed(() => {
	if (company.policy === 'none') {
		return t('absence', 'Empty keeps them all year. Company setting: no carry-over')
	}
	return company.expiry
		? t('absence', 'Empty keeps them all year. Company setting: {date}', { date: formatMonthDay(company.expiry) })
		: t('absence', 'Empty keeps them all year. Company setting: kept all year')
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

/**
 * Saves the rule, or puts the person back on the company setting.
 */
async function save() {
	saving.value = true
	try {
		const saved = await api.updateCarryOver(props.uid, choice.value === 'company'
			? { policy: null }
			: {
					policy: choice.value,
					cap: choice.value === 'capped' ? Number(cap.value) : null,
					expiry: choice.value === 'none' ? null : expiry.value,
				})
		emit('saved', saved)
		showSuccess(t('absence', 'Carry-over saved'))
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not save the carry-over'))
	} finally {
		saving.value = false
	}
}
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

	&__actions {
		display: flex;
		justify-content: flex-end;
		margin-top: 12px;
	}
}
</style>
