<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - A manager adds days to, or takes days from, a report's year (§6.1a), with
  - the reason for the history. Everything else about the days stays HR's.
-->
<template>
	<NcDialog
		:name="t('absence', 'Adjust the days of {name}', { name: displayName }, undefined, { escape: false, sanitize: false })"
		size="normal"
		@update:open="(open) => !open && emit('close')">
		<form id="absence-adjust-days" class="adjust" @submit.prevent="submit">
			<div class="adjust__now">
				<span class="adjust__icon" aria-hidden="true">{{ row.typeIcon }}</span>
				<span class="adjust__label">{{ t('absence', '{type} {year}', { type: row.typeLabel, year: String(year) }) }}</span>
				<span class="adjust__figures">
					{{ n('absence', '{days} day · {left} left', '{days} days · {left} left', row.entitlement ?? 0, { days: fmt(row.entitlement), left: fmt(row.available) }) }}
				</span>
			</div>
			<NcTextField
				:modelValue="days"
				type="number"
				step="1"
				min="-9999"
				max="9999"
				required
				:label="t('absence', 'Days to add (+/−)')"
				:helperText="t('absence', 'For example 2 to add two days, -2 to take two away')"
				@update:modelValue="days = String($event)" />
			<NcTextField
				:modelValue="note"
				required
				maxlength="255"
				:label="t('absence', 'Why')"
				:helperText="t('absence', 'Kept in the history, for them and HR')"
				@update:modelValue="note = String($event)" />
			<p v-if="outcome" class="adjust__outcome" aria-live="polite">
				<CalendarCheckOutline :size="20" />
				{{ n('absence', 'Once saved: {days} day in {year}, {left} left', 'Once saved: {days} days in {year}, {left} left', outcome.entitlement, { days: fmt(outcome.entitlement), year: String(year), left: fmt(outcome.available) }) }}
			</p>
		</form>
		<template #actions>
			<NcButton variant="tertiary" @click="emit('close')">
				{{ t('absence', 'Cancel') }}
			</NcButton>
			<NcButton
				type="submit"
				form="absence-adjust-days"
				variant="primary"
				:disabled="saving">
				<template #icon>
					<NcLoadingIcon v-if="saving" :size="20" />
				</template>
				{{ t('absence', 'Adjust') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { BalanceRow } from '../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CalendarCheckOutline from 'vue-material-design-icons/CalendarCheckOutline.vue'
import api from '../services/api.ts'
import { entitlementOutcome } from '../utils/entitlement.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatNumber } from '../utils/locale.ts'

const props = defineProps<{
	uid: string
	displayName: string
	year: number
	/** The balance of the type to adjust */
	row: BalanceRow
}>()

const emit = defineEmits<{
	close: []
	saved: []
}>()

const days = ref('')
const note = ref('')
const saving = ref(false)

// Base days are not edited here: only the adjustment changes the figures
const outcome = computed(() => entitlementOutcome({ baseDays: 0, adjustmentDelta: days.value, adjustmentNote: note.value }, 0, props.row.entitlement, props.row.available))

/**
 * @param v a day count, null for none
 */
function fmt(v: number | null): string {
	return v === null ? '–' : formatNumber(v)
}

/**
 * Saves the adjustment, once the browser has checked the fields.
 */
async function submit(): Promise<void> {
	saving.value = true
	try {
		await api.adjustDays(props.uid, { year: props.year, typeId: props.row.typeId, days: Number(days.value), note: note.value.trim() })
		showSuccess(t('absence', 'Days adjusted'))
		emit('saved')
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not adjust the days'))
	} finally {
		saving.value = false
	}
}
</script>

<style scoped lang="scss">
.adjust {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	padding-bottom: calc(var(--default-grid-baseline) * 2);

	&__now {
		display: flex;
		align-items: baseline;
		gap: calc(var(--default-grid-baseline) * 2);
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-element);
	}

	&__label {
		font-weight: bold;
	}

	&__figures {
		color: var(--color-text-maxcontrast);
	}

	&__outcome {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		margin: 0;
		font-weight: bold;
	}
}
</style>
