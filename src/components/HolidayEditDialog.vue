<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcModal :name="form.id ? t('absence', 'Edit public holiday') : t('absence', 'Add public holiday')" @close="$emit('close')">
		<form class="holidays__form" @submit.prevent="save">
			<h3>{{ form.id ? t('absence', 'Edit public holiday') : t('absence', 'Add public holiday') }}</h3>
			<NcDateTimePickerNative
				v-model="form.date"
				type="date"
				:label="t('absence', 'Date')"
				required />
			<NcTextField
				:modelValue="form.region"
				:label="t('absence', 'Region code')"
				:helperText="t('absence', 'A country like DE, a region like DE-BY (ISO 3166-2), or * for everywhere')"
				required
				@update:modelValue="form.region = String($event)" />
			<NcTextField
				:modelValue="form.label"
				:label="t('absence', 'Name')"
				required
				@update:modelValue="form.label = String($event)" />
			<NcCheckboxRadioSwitch v-model="form.recurring">
				{{ t('absence', 'Every year on this day') }}
			</NcCheckboxRadioSwitch>
			<div class="holidays__buttons">
				<NcButton variant="tertiary" @click="$emit('close')">
					{{ t('absence', 'Cancel') }}
				</NcButton>
				<NcButton type="submit" variant="primary" :disabled="saving">
					{{ t('absence', 'Save') }}
				</NcButton>
			</div>
		</form>
	</NcModal>
</template>

<script setup lang="ts">
import type { Holiday, HolidayData } from '../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import api from '../services/api.ts'
import { toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'

const props = defineProps<{
	/** The holiday to edit, null to add one */
	holiday: Holiday | null
	/** The year shown: a new holiday starts on its 1 January */
	year: number
	/** The region code shown: a new holiday starts in it, '' for none */
	region: string
}>()

const emit = defineEmits<{
	close: []
	saved: []
}>()

/** The add and edit form: `id` is null for a new holiday */
interface HolidayForm {
	id: number | null
	date: Date | null
	region: string
	label: string
	recurring: boolean
}

const form = ref<HolidayForm>(props.holiday
	? { id: props.holiday.id, date: new Date(props.holiday.date + 'T00:00:00'), region: props.holiday.region, label: props.holiday.label, recurring: props.holiday.recurring }
	: { id: null, date: new Date(`${props.year}-01-01T00:00:00`), region: props.region, label: '', recurring: false })
const saving = ref(false)

/**
 * Saves the holiday of the form.
 */
async function save(): Promise<void> {
	saving.value = true
	try {
		if (!form.value.date) {
			throw new Error('No date to save')
		}
		const data: HolidayData = { date: toIso(form.value.date), region: form.value.region, label: form.value.label, recurring: form.value.recurring }
		await (form.value.id ? api.updateHoliday(form.value.id, data) : api.createHoliday(data))
		showSuccess(t('absence', 'Public holiday saved'))
		emit('saved')
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not save the public holiday'))
	} finally {
		saving.value = false
	}
}
</script>

<style scoped lang="scss">
.holidays {
	&__form {
		display: flex;
		flex-direction: column;
		gap: calc(2 * var(--default-grid-baseline));
		padding: calc(4 * var(--default-grid-baseline));
	}

	&__buttons {
		display: flex;
		justify-content: flex-end;
		gap: var(--default-grid-baseline);
	}
}
</style>
