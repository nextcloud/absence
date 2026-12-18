<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - "I'm sick": an employee reports their own sick leave (§5.6). Booked at once,
  - their manager and HR are told; nothing to approve.
-->
<template>
	<NcDialog
		:name="forReport ? t('absence', 'Record sick leave') : t('absence', 'Report sick leave')"
		size="normal"
		isForm
		@submit="submit"
		@update:open="(open) => !open && $emit('close')">
		<div class="sick">
			<p class="sick__lead">
				{{ told }}
			</p>

			<NcSelect
				v-if="forReport"
				v-model="report"
				:options="session.sickReports ?? []"
				label="displayName"
				:inputLabel="t('absence', 'Who is sick?')"
				:clearable="false"
				required />

			<NcRadioGroup
				v-if="types.length > 1"
				:modelValue="typeId === null ? '' : String(typeId)"
				:label="t('absence', 'Type')"
				@update:modelValue="(value) => typeId = Number(value)">
				<NcCheckboxRadioSwitch
					v-for="type in types"
					:key="type.id"
					:value="String(type.id)">
					{{ type.icon }} {{ type.label }}
					<template v-if="type.description" #description>
						{{ type.description }}
					</template>
				</NcCheckboxRadioSwitch>
			</NcRadioGroup>
			<p v-else-if="selectedType?.description" class="sick__description">
				{{ selectedType.description }}
			</p>

			<div class="sick__dates">
				<NcDateTimePickerNative
					v-model="startDate"
					type="date"
					:label="t('absence', 'From')"
					:min="forReport ? undefined : earliest"
					required />
				<NcDateTimePickerNative
					v-model="backDate"
					type="date"
					:label="t('absence', 'Back at work on (optional)')"
					:min="dayAfterStart" />
			</div>
			<p class="sick__hint" :class="{ 'sick__hint--error': startIso && endIso && (endIso < startIso || workingDays === 0) }">
				{{ workingDaysText }}
			</p>

			<!-- A doctor's note stays with the person and HR: a manager recording for a report adds none -->
			<fieldset v-if="!forReport" class="sick__field">
				<legend class="sick__label">
					{{ t('absence', 'Doctor\'s note') }}
				</legend>
				<RadioTiles
					v-model="noteChoice"
					name="sick-note"
					:options="noteOptions"
					required />
				<div v-if="noteChoice === 'now'" class="sick__note">
					<NcButton v-if="!note" @click="fileInput?.click()">
						<template #icon>
							<Paperclip :size="20" />
						</template>
						{{ t('absence', 'Add a doctor\'s note') }}
					</NcButton>
					<template v-else>
						<span class="sick__file">{{ note.name }}</span>
						<NcButton variant="tertiary" :aria-label="t('absence', 'Remove the doctor\'s note')" @click="note = null">
							<template #icon>
								<Close :size="20" />
							</template>
						</NcButton>
					</template>
					<input
						ref="fileInput"
						class="hidden-visually"
						type="file"
						:accept="ATTACHMENT_ACCEPT"
						tabindex="-1"
						@change="onFile">
				</div>
				<span v-if="noteChoice === 'later'" class="sick__optional">{{ t('absence', 'A doctor\'s note is still required. Add it to your sick leave as soon as you have it.') }}</span>
				<span class="sick__optional">{{ t('absence', 'Only you and HR see it. Your manager only sees whether it was provided.') }}</span>
			</fieldset>

			<NcTextArea
				v-model="message"
				:label="forReport ? t('absence', 'Message to HR (optional)') : t('absence', 'Message to your manager (optional)')"
				:placeholder="t('absence', 'Who covers what while you are away')"
				maxlength="2000"
				resize="vertical" />

			<NcNoteCard type="info">
				{{ t('absence', 'Please do not share medical details here. Colleagues only ever see "Sick" or "Absent".') }}
			</NcNoteCard>
		</div>

		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ t('absence', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" type="submit" :disabled="!canSubmit || submitting">
				<template #icon>
					<NcLoadingIcon v-if="submitting" :size="20" />
				</template>
				{{ t('absence', 'Report') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { Component } from 'vue'
import type { UserRef } from '../types/index.ts'
import type { NoteChoice } from '../utils/sickReport.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref, useTemplateRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import Close from 'vue-material-design-icons/Close.vue'
import Paperclip from 'vue-material-design-icons/Paperclip.vue'
import Stethoscope from 'vue-material-design-icons/Stethoscope.vue'
import RadioTiles from './RadioTiles.vue'
import { useOwnWorkingDays } from '../composables/useOwnWorkingDays.ts'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { ATTACHMENT_ACCEPT } from '../utils/attachments.ts'
import { toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { earliestSickDay, noteChoiceDone, reportableSickTypes } from '../utils/sickReport.ts'

const props = withDefaults(defineProps<{
	// A manager records the sick leave of one of their reports (§5.6)
	forReport?: boolean
}>(), {
	forReport: false,
})
const emit = defineEmits<{
	close: []
	saved: []
}>()

const session = useSessionStore().session
const requestsStore = useRequestsStore()
const types = computed(() => reportableSickTypes(useLeaveTypesStore().leaveTypes))

const today = new Date()
const report = ref<UserRef | null>(null)
const earliest = new Date(earliestSickDay(today, session.sickReportDaysBack ?? 0) + 'T00:00:00')

const typeId = ref<number | null>(types.value[0]?.id ?? null)
const startDate = ref<Date | null>(new Date(today.getFullYear(), today.getMonth(), today.getDate()))
// The first day back, when known: without it the leave runs on until the person says they are back
const backDate = ref<Date | null>(null)
const message = ref('')
const note = ref<File | null>(null)
// Picked by the person, not preselected: the note is required, they say when it comes
const noteChoice = ref<NoteChoice | null>(null)
const noteOptions: { value: NoteChoice, label: string, icon: Component, hint: string }[] = [
	{ value: 'now', label: t('absence', 'I already have my doctor\'s note'), icon: Stethoscope, hint: t('absence', 'Add the file now') },
	{ value: 'later', label: t('absence', 'I will provide it later'), icon: ClockOutline, hint: t('absence', 'You get a reminder after a day') },
]
const submitting = ref(false)
const fileInput = useTemplateRef<HTMLInputElement>('fileInput')

const startIso = computed(() => startDate.value ? toIso(startDate.value) : null)
const dayAfterStart = computed(() => startDate.value
	? new Date(startDate.value.getFullYear(), startDate.value.getMonth(), startDate.value.getDate() + 1)
	: earliest)
const openEnded = computed(() => backDate.value === null)
/** The last sick day: the day before the first day back, or for now today */
const endIso = computed(() => {
	if (!startIso.value) {
		return null
	}
	if (backDate.value) {
		const back = backDate.value
		return toIso(new Date(back.getFullYear(), back.getMonth(), back.getDate() - 1))
	}
	const todayIso = toIso(today)
	return startIso.value > todayIso ? startIso.value : todayIso
})
const { workingDays } = useOwnWorkingDays(startIso, endIso)

const selectedType = computed(() => types.value.find((type) => type.id === typeId.value) ?? null)

const told = computed(() => {
	if (props.forReport) {
		return t('absence', 'HR is told right away. The working days are counted from their week and public holidays.')
	}
	return session.managerName
		? t('absence', 'Get well soon. {manager} and HR are told right away.', { manager: session.managerName })
		: t('absence', 'Get well soon. HR is told right away.')
})

const workingDaysText = computed(() => {
	if (!startIso.value || !endIso.value) {
		return ''
	}
	if (endIso.value < startIso.value) {
		return t('absence', 'The first day back comes after the first sick day.')
	}
	// Somebody else's week is the server's to count
	if (props.forReport) {
		return openEnded.value ? t('absence', 'Leave the day back empty when you do not know it: it runs on until somebody says they are back.') : ''
	}
	if (workingDays.value === 0) {
		return t('absence', 'These dates hold no working day of yours.')
	}
	return openEnded.value
		? n('absence', '{days} working day so far. Leave the day back empty when you do not know it: it runs on until you say you are back.', '{days} working days so far. Leave the day back empty when you do not know it: it runs on until you say you are back.', workingDays.value, { days: workingDays.value })
		: n('absence', '{days} working day', '{days} working days', workingDays.value, { days: workingDays.value })
})

const canSubmit = computed(() => typeId.value !== null && !!startIso.value && !!endIso.value && endIso.value >= startIso.value
	&& (props.forReport ? report.value !== null : workingDays.value > 0 && noteChoiceDone(noteChoice.value, note.value !== null)))

/**
 * Keeps the picked file, when it is small enough to upload.
 *
 * @param event the change of the file input
 */
function onFile(event: Event): void {
	const input = event.target as HTMLInputElement
	const file = input.files?.[0] ?? null
	if (file && file.size > (session.maxAttachmentBytes ?? 0)) {
		showError(t('absence', 'This file is too large.'))
		input.value = ''
		note.value = null
		return
	}
	note.value = file
	// Picking the same file again after removing it must still fire a change
	input.value = ''
}

/**
 * Books the sick leave, then attaches the doctor's note when there is one.
 */
async function submit(): Promise<void> {
	if (!canSubmit.value || typeId.value === null || !startIso.value || !endIso.value) {
		return
	}
	submitting.value = true
	try {
		const created = await requestsStore.createRequest({
			typeId: typeId.value,
			startDate: startIso.value,
			endDate: endIso.value,
			workingDays: props.forReport ? null : workingDays.value,
			reason: message.value.trim() || null,
			openEnded: openEnded.value,
			employeeUid: props.forReport ? report.value?.uid ?? null : null,
		})
		if (noteChoice.value === 'now' && note.value) {
			try {
				await api.uploadAttachment(created.id, note.value)
			} catch (e) {
				showError(serverMessage(e) || t('absence', 'Your sick leave is reported, but the doctor\'s note could not be attached. Add it from the request.'))
			}
		}
		showSuccess(props.forReport ? t('absence', 'Sick leave recorded') : t('absence', 'Get well soon. Your sick leave is reported.'))
		emit('saved')
		emit('close')
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not report your sick leave'))
	} finally {
		submitting.value = false
	}
}
</script>

<style scoped lang="scss">
.sick {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline, 4px) * 3);
	padding: var(--default-grid-baseline, 4px);

	&__lead {
		color: var(--color-text-maxcontrast);
		margin: 0;
	}

	&__field {
		display: flex;
		flex-direction: column;
		gap: 4px;
		border: 0;
		padding: 0;
		margin: 0;
	}

	&__label {
		font-weight: 600;
	}

	&__optional {
		font-weight: normal;
		color: var(--color-text-maxcontrast);
	}

	&__note {
		display: flex;
		align-items: center;
		gap: 8px;
	}

	&__file {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__description {
		margin: -4px 0 0;
		color: var(--color-text-maxcontrast);
	}

	&__dates {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
		gap: 12px;
	}

	&__hint {
		margin: -4px 0 0;
		color: var(--color-text-maxcontrast);

		&--error {
			color: var(--color-text-error, var(--color-error));
		}
	}
}
</style>
