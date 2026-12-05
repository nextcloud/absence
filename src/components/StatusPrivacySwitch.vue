<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Whether colleagues and other apps see the person's sick leave as "Sick" or "Absent" (§8).
-->
<template>
	<NcCheckboxRadioSwitch
		type="switch"
		:modelValue="on"
		:loading="saving"
		:disabled="saving"
		@update:modelValue="store">
		{{ t('absence', 'Hide my sick leave from colleagues') }}
		<span class="status-privacy__muted">{{ t('absence', '(they see "Absent" instead of "Sick" in my status, my out-of-office, the team timeline and the team calendar)') }}</span>
	</NcCheckboxRadioSwitch>
</template>

<script setup lang="ts">
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { ref, watch } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import api from '../services/api.ts'
import { serverMessage } from '../utils/errors.ts'

const props = defineProps<{
	/** The saved choice */
	saved: boolean
}>()

const on = ref(props.saved)
const saving = ref(false)

watch(() => props.saved, (saved) => {
	on.value = saved
})

/**
 * Saves the choice, and goes back to the saved one when that fails.
 *
 * @param value the new choice
 */
async function store(value: boolean) {
	on.value = value
	saving.value = true
	try {
		const updated = await api.updatePersonalConfig({ sick_as_out_of_office: value })
		on.value = updated.sickAsOutOfOffice
		showSuccess(t('absence', 'Sick leave privacy saved'))
	} catch (e) {
		on.value = props.saved
		showError(serverMessage(e) || t('absence', 'Could not save the sick leave privacy'))
	} finally {
		saving.value = false
	}
}
</script>

<style scoped lang="scss">
.status-privacy__muted {
	color: var(--color-text-maxcontrast);
}
</style>
