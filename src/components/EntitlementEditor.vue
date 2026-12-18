<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form ref="formEl" class="edit" @submit.prevent>
		<!-- The rollover copies the base, so a one-off change made there would come back every year -->
		<NcNoteCard type="info">
			{{ t('absence', 'Base days are the yearly default: every year from {next} starts with them. To change {year} only, like a pro rata or a one-off correction, use an adjustment instead.', { next: String(year + 1), year: String(year) }) }}
		</NcNoteCard>
		<NcTextField
			v-model="form.baseDays"
			type="number"
			step="1"
			:label="t('absence', 'Base days')" />
		<!-- What the contract would give. Never applied by itself: HR takes it over or not. -->
		<div v-if="proRata" class="edit__prorata">
			<p>
				<strong>{{ t('absence', 'Pro rata: {days} days', { days: fmt(proRata.days) }) }}</strong>
				<span class="edit__prorata-why">{{ proRataReason }}</span>
			</p>
			<NcButton @click="useProRata">
				{{ t('absence', 'Adjust by {days}', { days: signed(proRataDelta) }) }}
			</NcButton>
		</div>
		<NcTextField
			v-model="form.adjustmentDelta"
			type="number"
			step="1"
			:label="t('absence', 'Adjust by (+/−)')"
			:placeholder="t('absence', 'For example 2 to add two days, -2 to take them back')" />
		<!-- The running total, so it is clear the field above adds to this rather
		     than replacing it: entering −2 to undo an earlier +2 used to set the
		     total to −2 and take two days off the allowance instead. -->
		<p class="edit__hint">
			{{ t('absence', 'Adjustments so far: {total} · leaving the field empty changes nothing', { total: signed(currentAdjustment) }) }}
		</p>
		<!-- The figure HR end up with, so a change is checked before it is saved -->
		<NextYearEstimate v-if="nextYear" :estimate="nextYear" />
		<p v-if="outcome" class="edit__outcome" aria-live="polite">
			<CalendarCheckOutline :size="20" />
			{{ n('absence', 'Once saved: {days} day in {year}, {left} left', 'Once saved: {days} days in {year}, {left} left', outcome.entitlement, { days: fmt(outcome.entitlement), year: String(year), left: fmt(outcome.available) }) }}
		</p>
		<NcTextField
			:modelValue="form.adjustmentNote"
			:label="t('absence', 'Adjustment note')"
			:placeholder="t('absence', 'Why is this being adjusted?')"
			:required="String(form.adjustmentDelta).trim() !== ''"
			@update:modelValue="form.adjustmentNote = String($event)" />

		<!-- Why this allowance is what it is. The note HR is made to write when
		     adjusting used to be stored and shown to nobody; this is where it
		     lands, next to the figure it explains. -->
		<section class="log">
			<h4 class="log__title">
				{{ t('absence', 'Change history') }}
			</h4>
			<p v-if="historyLoading" class="log__empty">
				{{ t('absence', 'Loading…') }}
			</p>
			<ol v-else-if="history.length" class="log__list">
				<li v-for="ev in history" :key="ev.id" class="log__item">
					<span class="log__delta" :class="ev.delta < 0 ? 'log__delta--down' : 'log__delta--up'">
						{{ ev.delta > 0 ? '+' : '−' }}{{ fmt(Math.abs(ev.delta)) }}
					</span>
					<div class="log__body">
						<span class="log__what">
							{{ fieldLabel(ev.field) }} {{ fmt(ev.oldValue) }} <span class="absence-arrow absence-directional">→</span> {{ fmt(ev.newValue) }}
						</span>
						<span v-if="ev.note" class="log__note">{{ ev.note }}</span>
						<span class="log__meta">{{ ev.actorUid === 'system' ? t('absence', 'Automatically') : (ev.actorName || ev.actorUid || t('absence', 'An administrator')) }} · {{ formatDateTime(ev.createdAt) }}</span>
					</div>
					<NcButton
						v-if="ev.field === 'manual_adjustment' && ev.delta !== 0"
						variant="tertiary"
						size="small"
						class="log__revert"
						@click="revert(ev)">
						<template #icon>
							<Undo :size="20" />
						</template>
						{{ t('absence', 'Revert') }}
					</NcButton>
				</li>
			</ol>
			<p v-else class="log__empty">
				{{ t('absence', 'No changes recorded yet.') }}
			</p>
		</section>
	</form>
</template>

<script setup lang="ts">
import type { BalanceRow, Contract, EntitlementEvent, EntitlementField, NextYearEstimate as NextYearEstimateData, ProRataSuggestion } from '../types/index.ts'
import type { EntitlementForm } from '../utils/entitlement.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref, useTemplateRef, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CalendarCheckOutline from 'vue-material-design-icons/CalendarCheckOutline.vue'
import Undo from 'vue-material-design-icons/Undo.vue'
import NextYearEstimate from './NextYearEstimate.vue'
import api from '../services/api.ts'
import { formatDate, formatDateTime } from '../utils/dates.ts'
import { entitlementOutcome, entitlementPayload, proRataAdjustment } from '../utils/entitlement.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatNumber } from '../utils/locale.ts'

/**
 * HR's editor for one entitlement of one employee and year, with its change
 * history.
 */

/** The fields as typed, and the stored entitlement they belong to: null while none is stored */
interface EntitlementEditorForm extends EntitlementForm {
	entitlementId: number | null
}

const props = defineProps<{
	uid: string
	/** The balance row of the leave type to edit */
	row: BalanceRow
	year: number
	/** The contract as HR are editing it, null while it is the saved one */
	contract?: Contract | null
}>()

const form = reactive<EntitlementEditorForm>({ baseDays: props.row.baseDays, adjustmentDelta: '', adjustmentNote: '', entitlementId: props.row.entitlementId })
const storedBaseDays = ref(props.row.baseDays)
const currentAdjustment = ref(props.row.manualAdjustment || 0)
const history = ref<EntitlementEvent[]>([])
const historyLoading = ref(false)
const suggestion = ref<ProRataSuggestion | null>(null)
// What the saved figures give the next year; the editor remounts after a save
const nextYear = ref<NextYearEstimateData | null>(null)

// Taken as an adjustment, so the base stays what the following years start from
const proRataDelta = computed(() => {
	const baseDays = Number(form.baseDays)
	return suggestion.value === null || !Number.isFinite(baseDays) ? 0 : proRataAdjustment(suggestion.value.days, baseDays, currentAdjustment.value)
})

// Shown only when there is something left to adjust: for most people the contract gives a full year
const proRata = computed(() => proRataDelta.value !== 0 && Number(form.adjustmentDelta) !== proRataDelta.value ? suggestion.value : null)

const proRataReason = computed(() => {
	if (!proRata.value) {
		return ''
	}
	const { fullDays, months, daysPerWeek } = proRata.value
	return [
		t('absence', 'of {days} days a year', { days: fmt(fullDays) }),
		n('absence', 'employed {months} month of 12', 'employed {months} months of 12', months, { months }),
		n('absence', '{days} day a week', '{days} days a week', daysPerWeek, { days: fmt(daysPerWeek) }),
	].join(' · ')
})

/**
 * Fills in the pro rata as the adjustment, with a note saying where it comes
 * from unless HR wrote one already.
 */
function useProRata() {
	if (suggestion.value === null) {
		return
	}
	const { months, daysPerWeek } = suggestion.value
	if (form.adjustmentNote.trim() === '') {
		form.adjustmentNote = [
			n('absence', 'Pro rata for {year}: employed {months} month of 12', 'Pro rata for {year}: employed {months} months of 12', months, { year: String(props.year), months }),
			n('absence', '{days} day a week', '{days} days a week', daysPerWeek, { days: fmt(daysPerWeek) }),
		].join(', ')
	}
	form.adjustmentDelta = proRataDelta.value
}

onMounted(async () => {
	// Ensure an entitlement row exists to edit; fetch current values.
	try {
		const list = await api.listEntitlements(props.uid, props.year)
		const ent = list.find((e) => e.typeId === props.row.typeId)
		if (ent) {
			currentAdjustment.value = ent.manualAdjustment
			form.baseDays = ent.baseDays
			storedBaseDays.value = ent.baseDays
			form.entitlementId = ent.id
		}
	} catch {
		// The values of the balance row stay in the form.
	}
	loadProRata()
	loadNextYear()
	await loadHistory()
})

/**
 * The estimate of the next year, for vacation in the running year only
 */
async function loadNextYear(): Promise<void> {
	if (props.row.typeKey !== 'annual' || props.year !== new Date().getFullYear()) {
		return
	}
	try {
		nextYear.value = await api.nextYearEstimate(props.uid)
	} catch {
		// A side note: the editor works without it
	}
}

let proRataTimer: ReturnType<typeof setTimeout> | undefined
// The pro rata follows the contract while it is edited, before it is saved
watch(() => props.contract, () => {
	clearTimeout(proRataTimer)
	proRataTimer = setTimeout(loadProRata, 300)
}, { deep: true })

/**
 * What the contract gives, the edited one when there is one. A hint only: the
 * editor works without it, and a contract still being typed may not give one.
 */
function loadProRata() {
	if (props.row.typeKey !== 'annual') {
		return
	}
	const contract = props.contract
	;(contract ? api.proRataForContract(props.year, contract) : api.proRataEntitlement(props.uid, props.year))
		.then((answer) => {
			if (contract === props.contract) {
				suggestion.value = answer
			}
		})
		.catch(() => {})
}

/**
 * @param v a day count, null or undefined for none
 */
function fmt(v: number | null | undefined): string {
	return v === null || v === undefined ? '–' : formatNumber(v)
}

/**
 * The change log for the entitlement being edited. Newest first, because the
 * most recent change is the one that explains the number on screen. Silent on
 * failure: history is context, and losing it must not block the edit itself.
 */
async function loadHistory() {
	if (!form.entitlementId) {
		// Nothing saved yet, so there is nothing to have changed.
		return
	}
	historyLoading.value = true
	try {
		const events = await api.entitlementHistory(form.entitlementId)
		history.value = events.reverse()
	} catch {
		history.value = []
	} finally {
		historyLoading.value = false
	}
}

/**
 * A signed day count, so "+2" and "−2" read as corrections rather than totals.
 *
 * @param value the accumulated adjustment
 */
function signed(value: number): string {
	const n = Number(value) || 0
	return (n > 0 ? '+' : n < 0 ? '−' : '') + fmt(Math.abs(n))
}

/**
 * @param field the figure of the entitlement that changed
 */
function fieldLabel(field: EntitlementField): string {
	return {
		base_days: t('absence', 'Base days'),
		carry_over_days: t('absence', 'Carry-over'),
		manual_adjustment: t('absence', 'Adjustment'),
	}[field] || field
}

const outcome = computed(() => entitlementOutcome(form, storedBaseDays.value, props.row.entitlement, props.row.available))

/**
 * Fills in the adjustment that takes an earlier one back, saved with the rest.
 *
 * @param ev the adjustment to take back
 */
function revert(ev: EntitlementEvent) {
	form.adjustmentDelta = -ev.delta
	form.adjustmentNote = ev.note
		? t('absence', 'Revert of {date}: {note}', { date: formatDate(ev.createdAt?.slice(0, 10)), note: ev.note })
		: t('absence', 'Revert of {date}', { date: formatDate(ev.createdAt?.slice(0, 10)) })
}

// Something to save: other base days, or an adjustment typed in
const dirty = computed(() => Number(form.baseDays) !== storedBaseDays.value || String(form.adjustmentDelta).trim() !== '')

/**
 * Updates the stored entitlement, or creates it when there is none yet. The
 * dialog's Save calls it when something changed.
 *
 * @throws {Error} when it could not be saved, after saying why
 */
async function save(): Promise<void> {
	const data = entitlementPayload(form, storedBaseDays.value)
	if (data === null) {
		const message = t('absence', 'Enter the base days and the adjustment as whole numbers.')
		showError(message)
		throw new Error(message)
	}
	try {
		if (form.entitlementId) {
			await api.updateEntitlement(form.entitlementId, data)
		} else {
			await api.createEntitlement({
				employeeUid: props.uid,
				year: props.year,
				typeId: props.row.typeId,
				...data,
			})
		}
		// Saved: a second Save must not add the adjustment again
		storedBaseDays.value = Number(form.baseDays)
		currentAdjustment.value += data.adjustmentDelta ?? 0
		form.adjustmentDelta = ''
		form.adjustmentNote = ''
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not update entitlement'))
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
.edit {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);

	&__outcome {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		margin: 0;
		font-weight: bold;
	}

	&__prorata {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 3);
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border-radius: var(--border-radius-element);
		background: var(--color-background-hover);

		p {
			margin: 0;
			display: flex;
			flex-direction: column;
		}
	}

	&__prorata-why {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__hint {
		margin: calc(var(--default-grid-baseline) * -1) 0 0;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}
}

.log {
	margin-top: var(--default-grid-baseline);
	border-top: 1px solid var(--color-border);
	padding-top: calc(var(--default-grid-baseline) * 3);

	&__title {
		margin: 0 0 calc(var(--default-grid-baseline) * 2);
		font-size: var(--default-font-size);
		color: var(--color-text-maxcontrast);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
		margin: 0;
		padding: 0;
		list-style: none;
		// Long-serving employees accumulate corrections; keep the dialog usable.
		max-height: 220px;
		overflow-y: auto;
	}

	&__item {
		display: flex;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__delta {
		flex: 0 0 auto;
		min-width: 3.2em;
		text-align: end;
		font-weight: 600;
		font-variant-numeric: tabular-nums;

		&--up { color: var(--color-success-text); }
		&--down { color: var(--color-error-text); }
	}

	&__body {
		display: flex;
		flex: 1 1 auto;
		flex-direction: column;
		gap: 1px;
	}

	&__revert {
		flex: 0 0 auto;
	}

	&__note {
		font-style: italic;
	}

	&__meta,
	&__empty {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__empty {
		margin: 0;
	}
}
</style>
