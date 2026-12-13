<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Sick leave after it is reported (§5.6): the person is back, or still sick.
-->
<template>
	<NcDialog
		:name="mode === 'back' ? t('absence', 'Back at work') : t('absence', 'Still sick')"
		size="small"
		isForm
		@submit="submit"
		@update:open="(open) => !open && $emit('close')">
		<div class="follow-up">
			<template v-if="mode === 'back'">
				<p class="follow-up__lead">
					{{ own ? t('absence', 'Welcome back! Your sick leave ends the day before.') : t('absence', 'Their sick leave ends the day before. Their manager and HR are told.') }}
				</p>
				<NcDateTimePickerNative
					v-model="date"
					type="date"
					:label="t('absence', 'First day back')"
					:min="dayAfterStart"
					required />
			</template>
			<NcRadioGroup
				v-else
				:modelValue="runsOn ? 'open' : 'date'"
				:label="t('absence', 'Sick leave ends')"
				@update:modelValue="(value) => runsOn = value === 'open'">
				<NcCheckboxRadioSwitch value="date">
					{{ t('absence', 'Until a date') }}
				</NcCheckboxRadioSwitch>
				<div v-if="!runsOn" class="follow-up__date">
					<NcDateTimePickerNative
						v-model="date"
						type="date"
						:label="t('absence', 'Last sick day')"
						:min="startDate"
						required />
				</div>
				<NcCheckboxRadioSwitch value="open">
					{{ t('absence', 'No end date yet') }}
					<template #description>
						{{ t('absence', 'It runs on until somebody says they are back. Their manager and HR are asked every few days.') }}
					</template>
				</NcCheckboxRadioSwitch>
			</NcRadioGroup>
		</div>

		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ t('absence', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" type="submit" :disabled="busy || (!date && !(mode === 'extend' && runsOn))">
				{{ mode === 'back' ? t('absence', 'Back at work') : t('absence', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { LeaveRequest } from '../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import api from '../services/api.ts'
import { useSessionStore } from '../stores/session.ts'
import { toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'

const props = defineProps<{
	request: Pick<LeaveRequest, 'id' | 'employeeUid' | 'startDate' | 'endDate' | 'openEnded'>
	mode: 'back' | 'extend'
}>()
const emit = defineEmits<{
	close: []
	done: []
}>()

const own = computed(() => props.request.employeeUid === useSessionStore().session.uid)
const startDate = new Date(props.request.startDate + 'T00:00:00')
const dayAfterStart = new Date(startDate.getFullYear(), startDate.getMonth(), startDate.getDate() + 1)
const today = new Date()

const date = ref<Date | null>(props.mode === 'back'
	? new Date(today.getFullYear(), today.getMonth(), today.getDate())
	: new Date(props.request.endDate + 'T00:00:00'))
const runsOn = ref(props.mode === 'extend' && props.request.openEnded)
const busy = ref(false)

/**
 * Says they are back, or moves the end.
 */
async function submit(): Promise<void> {
	busy.value = true
	try {
		if (props.mode === 'back') {
			await api.sickBack(props.request.id, toIso(date.value as Date))
			showSuccess(own.value ? t('absence', 'Welcome back!') : t('absence', 'Marked as back'))
		} else {
			await api.sickExtend(props.request.id, runsOn.value ? null : toIso(date.value as Date))
			showSuccess(t('absence', 'Sick leave updated'))
		}
		emit('done')
		emit('close')
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not change the sick leave'))
	} finally {
		busy.value = false
	}
}
</script>

<style scoped lang="scss">
.follow-up {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 4px;

	&__lead {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	// The radio group puts its radios right under each other: space the date
	// out like the rest of the dialog
	&__date {
		margin-block: 12px;
	}
}
</style>
