<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - The holiday region code a person sets for themselves (§7.2), never guessed:
  - a country their locale or time zone points to is only offered.
  - A changed code first shows which days off it adds and removes. A person's
  - change of a complete code waits for HR, who approve or reject it here.
-->
<template>
	<div class="region-code">
		<NcSelect
			class="region-code__select"
			:modelValue="selected"
			:options="items"
			:filter="filterRegionPickerItems"
			:selectable="(item: RegionPickerItem) => !item.heading"
			:inputLabel="t('absence', 'Country or region')"
			:placeholder="uid ? t('absence', 'Choose their country or region') : t('absence', 'Choose your country or region')"
			:helperText="uid ? undefined : t('absence', 'Not listed? Ask HR to add your country.')"
			:loading="saving"
			:disabled="saving"
			label="label"
			@update:modelValue="pick">
			<template #option="item">
				<span v-if="item.heading" class="region-code__heading">{{ item.label }}</span>
				<span v-else class="region-code__option">
					<span class="region-code__flag" aria-hidden="true">{{ item.flag }}</span>
					<span class="region-code__name">
						{{ item.label }}
						<span v-if="item.country" class="region-code__country">{{ item.country }}</span>
					</span>
					<span class="region-code__code">{{ item.code }}</span>
				</span>
			</template>
			<template #selected-option="item">
				<span class="region-code__option">
					<span class="region-code__flag" aria-hidden="true">{{ item.flag }}</span>
					<span class="region-code__name">{{ item.label }}</span>
					<span class="region-code__code">{{ item.code }}</span>
				</span>
			</template>
		</NcSelect>

		<div v-if="proposedCode" class="region-code__suggestion">
			<p>
				<strong>{{ uid ? t('absence', 'Requested {region}', { region: describeCode(proposedCode) }) : t('absence', 'Waiting for HR: {region}', { region: describeCode(proposedCode) }) }}</strong>
				<span class="region-code__hint">
					{{ uid ? t('absence', 'Their region changes once you approve.') : t('absence', 'Your region changes once HR approves.') }}
				</span>
			</p>
			<div v-if="uid" class="region-code__actions">
				<NcButton :disabled="saving" @click="decide(false)">
					{{ t('absence', 'Decline') }}
				</NcButton>
				<NcButton variant="primary" :disabled="saving" @click="decide(true)">
					{{ t('absence', 'Approve') }}
				</NcButton>
			</div>
			<NcButton v-else :disabled="saving" @click="withdraw">
				{{ t('absence', 'Withdraw') }}
			</NcButton>
		</div>

		<!-- Like the pro rata figure: offered, never applied by itself -->
		<div v-if="offer" class="region-code__suggestion">
			<p>
				<strong>{{ offer.reason }}</strong>
				<span class="region-code__hint">{{ offer.status }}</span>
			</p>
			<NcButton :disabled="saving" @click="pickCode(offer.code)">
				{{ t('absence', 'Use {country}', { country: offer.name }) }}
			</NcButton>
		</div>

		<NcDialog
			:open="change !== null"
			size="normal"
			:name="dialogName"
			:buttons="changeButtons"
			@update:open="onDialogClosed">
			<template v-if="change">
				<p class="change__switch">
					<span class="change__code">{{ describeCode(change.before) }}</span>
					<span class="absence-arrow absence-directional" aria-hidden="true">→</span>
					<span class="hidden-visually">{{ t('absence', 'to') }}</span>
					<span class="change__code">{{ describeCode(change.code) }}</span>
				</p>
				<div class="change__columns">
					<section
						v-for="column in changeColumns"
						:key="column.key"
						class="change__column"
						:class="'change__column--' + column.key">
						<h3 class="change__title">
							{{ column.title }}
							<span class="change__count">{{ column.count }}</span>
						</h3>
						<p v-if="!column.years.length" class="region-code__hint">
							{{ t('absence', 'None') }}
						</p>
						<template v-for="group in column.years" :key="group.year">
							<h4 class="change__year">
								{{ group.year }}
							</h4>
							<ul class="change__list">
								<li v-for="day in group.days" :key="day.date" :class="{ 'change__day--off': !isWorkingDay(day.date) }">
									<span class="change__date">{{ shortDate(day.date) }}</span>
									<span>
										{{ day.label }}
										<span v-if="!isWorkingDay(day.date)" class="change__tag">{{ t('absence', 'day off anyway') }}</span>
									</span>
								</li>
							</ul>
						</template>
					</section>
				</div>
				<p class="region-code__hint">
					{{ n('absence', '{count} day stays the same.', '{count} days stay the same.', change.kept, { count: change.kept }) }}
				</p>
				<p v-if="needsHr" class="region-code__hint">
					{{ t('absence', 'HR approves the change first: your public holidays stay as they are until then.') }}
				</p>
			</template>
		</NcDialog>
	</div>
</template>

<script setup lang="ts">
import type { ButtonVariant } from '@nextcloud/vue/components/NcButton'
import type { HolidayRecord, RegionSuggestion } from '../types/index.ts'
import type { RegionPickerItem } from '../utils/regions.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import api from '../services/api.ts'
import { useSessionStore } from '../stores/session.ts'
import { parseWeekdays } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { compareHolidays, formatRegionCode, groupByYear, parseRegionCode } from '../utils/holidays.ts'
import { locale } from '../utils/locale.ts'
import { filterRegionPickerItems, offersRegion, regionChangeNeedsHr, regionFlag, regionName, regionPickerItems } from '../utils/regions.ts'

const props = defineProps<{
	/** The saved code, e.g. `DE-BY`, empty when none */
	savedCode: string
	/** Somebody else's code, set by HR; the signed-in person's own when left out */
	uid?: string
	/** A country their locale or time zone points to, when the code is missing or looks wrong */
	suggestion?: RegionSuggestion | null
	/** The code the person asked for, waiting for HR; empty or left out when none */
	proposedCode?: string
	/** A confirmed code waits for the editor's Save instead of being saved at once */
	deferred?: boolean
}>()

const emit = defineEmits<{
	saved: [code: string]
}>()

const sessionStore = useSessionStore()

/** What moving from the saved code to the picked one changes */
interface RegionChange {
	before: string
	code: string
	lost: HolidayRecord[]
	gained: HolidayRecord[]
	kept: number
}

/** One side of the comparison: the days lost or the days gained */
interface ChangeColumn {
	key: 'lost' | 'gained'
	title: string
	count: string
	years: { year: string, days: HolidayRecord[] }[]
}

/** A button of the confirmation dialog */
interface DialogButton {
	label: string
	variant?: ButtonVariant
	callback: () => void
}

const code = ref(props.savedCode)
// The code confirmed in the dialog: saved at once, or kept until the editor's Save
const confirmed = ref(props.savedCode)
const dirty = computed(() => confirmed.value !== props.savedCode)
const knownCodes = ref<string[]>([])
// What a changed code would change, shown before saving it
const change = ref<RegionChange | null>(null)
const saving = ref(false)

const items = computed(() => regionPickerItems(knownCodes.value, props.savedCode))
/** The suggested country, while it still applies to the saved code */
const offer = computed(() => {
	const suggestion = props.suggestion
	if (!offersRegion(suggestion, props.savedCode)) {
		return null
	}
	const name = regionName(suggestion.code)
	const reasons = props.uid
		? {
				both: t('absence', 'Their locale and time zone point to {country}', { country: name }),
				locale: t('absence', 'Their locale points to {country}', { country: name }),
				timezone: t('absence', 'Their time zone points to {country}', { country: name }),
			}
		: {
				both: t('absence', 'Your locale and time zone point to {country}', { country: name }),
				locale: t('absence', 'Your locale points to {country}', { country: name }),
				timezone: t('absence', 'Your time zone points to {country}', { country: name }),
			}
	return {
		code: suggestion.code,
		name,
		reason: reasons[suggestion.from],
		status: props.savedCode === ''
			? t('absence', 'No region set yet')
			: t('absence', 'Set now: {region}', { region: regionName(props.savedCode) }),
	}
})

// HR change their own and others' codes at once
const needsHr = computed(() => !props.uid && !sessionStore.session.isHr && regionChangeNeedsHr(props.savedCode, knownCodes.value))

const dialogName = computed(() => {
	if (props.uid) {
		return t('absence', 'Change their public holiday region?')
	}
	return needsHr.value ? t('absence', 'Ask HR to change your public holiday region?') : t('absence', 'Change your public holiday region?')
})

const selected = computed(() => items.value.find((item) => !item.heading && item.code === code.value) ?? null)

/** The days lost and gained, each split by year */
const changeColumns = computed<ChangeColumn[]>(() => {
	const current = change.value
	if (!current) {
		return []
	}
	return [
		{ key: 'lost', title: t('absence', 'No longer days off'), count: `−${current.lost.length}`, years: groupByYear(current.lost) },
		{ key: 'gained', title: t('absence', 'New days off'), count: `+${current.gained.length}`, years: groupByYear(current.gained) },
	]
})

// Only one's own week is known here: for somebody else every weekday counts
const workingWeekdays = computed(() => parseWeekdays(props.uid ? '1,2,3,4,5' : sessionStore.session.workWeekdays))

const changeButtons = computed<DialogButton[]>(() => [
	{ label: t('absence', 'Cancel'), callback: () => {} },
	{ label: needsHr.value ? t('absence', 'Ask HR') : (props.deferred ? t('absence', 'Use this region') : t('absence', 'Change region')), variant: 'primary', callback: () => storeCode() },
])

watch(() => props.savedCode, (saved) => {
	code.value = saved
	confirmed.value = saved
})

onMounted(async () => {
	try {
		knownCodes.value = await api.listHolidayRegions()
	} catch {
		showError(t('absence', 'Could not load the countries and regions with public holidays'))
	}
})

/**
 * @param regionCode a region code, '' for none
 * @return the code with its flag and name, as far as they are known
 */
function describeCode(regionCode: string): string {
	if (!regionCode) {
		return t('absence', 'No region code')
	}
	const name = regionName(regionCode)
	return name === regionCode ? `${regionFlag(regionCode)} ${regionCode}`.trim() : `${regionFlag(regionCode)} ${name} · ${regionCode}`
}

/**
 * @param iso 'YYYY-MM-DD'
 */
function shortDate(iso: string): string {
	return new Date(iso + 'T00:00:00').toLocaleDateString(locale(), { weekday: 'short', day: 'numeric', month: 'short' })
}

/**
 * @param iso 'YYYY-MM-DD'
 */
function isWorkingDay(iso: string): boolean {
	const day = new Date(iso + 'T00:00:00').getDay()
	return workingWeekdays.value.has(day === 0 ? 7 : day)
}

/**
 * An entry picked in the list.
 *
 * @param item the picked entry, null when cleared
 */
function pick(item: RegionPickerItem | null) {
	pickCode(item?.code ?? '')
}

/**
 * Shows what the picked code changes, for the person to confirm.
 *
 * @param picked The picked code, '' to remove it
 */
async function pickCode(picked: string) {
	if (picked === props.savedCode) {
		code.value = picked
		confirmed.value = picked
		return
	}
	code.value = picked
	saving.value = true
	try {
		const year = new Date().getFullYear()
		const [before, after] = await Promise.all([
			api.listApplyingHolidays(props.savedCode, `${year}-01-01`, `${year + 1}-12-31`),
			api.listApplyingHolidays(picked, `${year}-01-01`, `${year + 1}-12-31`),
		])
		change.value = { before: props.savedCode, code: picked, ...compareHolidays(before, after) }
	} catch {
		code.value = props.savedCode
		showError(t('absence', 'Could not load the public holidays of {code}', { code: picked }))
	} finally {
		saving.value = false
	}
}

/**
 * Goes back to the saved code when the change is cancelled, not while it is saved.
 */
function onDialogClosed() {
	change.value = null
	if (!saving.value) {
		code.value = confirmed.value
	}
}

/**
 * Stores the code for whoever the field is for, and gives back the code as stored.
 *
 * @param parsed The picked code, split
 * @param parsed.country Its country, e.g. `DE`
 * @param parsed.region Its region, e.g. `BY`, empty when none
 */
async function saveCode(parsed: { country: string, region: string }): Promise<{ saved: string, proposed: string }> {
	if (props.uid) {
		return { saved: (await api.updateRegion(props.uid, code.value)).regionCode, proposed: '' }
	}
	const updated = await api.updatePersonalConfig({ holiday_country: parsed.country, holiday_region: parsed.region })
	return { saved: formatRegionCode(updated.holidayCountry, updated.holidayRegion), proposed: updated.proposedRegion }
}

/**
 * Saves the picked code, once confirmed.
 */
function storeCode() {
	const parsed = parseRegionCode(code.value)
	if (!parsed) {
		return
	}
	if (props.deferred) {
		confirmed.value = code.value
		return
	}
	saving.value = true
	saveCode(parsed)
		.then(({ saved, proposed }) => {
			emit('saved', saved)
			showSuccess(proposed ? t('absence', 'Sent to HR for approval') : t('absence', 'Region code saved'))
		})
		.catch((e: unknown) => {
			code.value = props.savedCode
			confirmed.value = props.savedCode
			showError(serverMessage(e) || t('absence', 'Could not save the region code'))
		})
		.finally(() => {
			saving.value = false
		})
}

/**
 * HR approve or reject the code the person asked for.
 *
 * @param approve true to approve it
 */
function decide(approve: boolean) {
	const uid = props.uid
	if (!uid) {
		return
	}
	saving.value = true
	;(approve ? api.approveRegion(uid) : api.rejectRegion(uid))
		.then(({ regionCode }) => {
			emit('saved', regionCode)
			showSuccess(approve ? t('absence', 'Region change approved') : t('absence', 'Region change declined'))
		})
		.catch((e: unknown) => showError(serverMessage(e) || t('absence', 'Could not decide the region change')))
		.finally(() => {
			saving.value = false
		})
}

/**
 * The person takes back the change they asked for, by keeping their code.
 */
function withdraw() {
	const parsed = parseRegionCode(props.savedCode)
	saving.value = true
	api.updatePersonalConfig({ holiday_country: parsed?.country ?? '', holiday_region: parsed?.region ?? '' })
		.then(() => {
			emit('saved', props.savedCode)
			showSuccess(t('absence', 'Region change withdrawn'))
		})
		.catch((e: unknown) => showError(serverMessage(e) || t('absence', 'Could not withdraw the region change')))
		.finally(() => {
			saving.value = false
		})
}

/**
 * Saves the confirmed code, for the editor's Save.
 *
 * @throws {Error} when it could not be saved, after saying why
 */
async function save(): Promise<string> {
	const parsed = parseRegionCode(confirmed.value)
	try {
		const { saved } = await saveCode(parsed ?? { country: '', region: '' })
		return saved
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not save the region code'))
		throw e
	}
}

defineExpose({ dirty, save })
</script>

<style scoped lang="scss">
.region-code {
	&__select {
		max-width: 420px;
	}

	&__actions {
		display: flex;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__suggestion {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 3);
		margin-top: calc(var(--default-grid-baseline) * 2);
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border-radius: var(--border-radius-element);
		background: var(--color-background-hover);

		p {
			margin: 0;
			display: flex;
			flex-direction: column;
		}

		.region-code__hint {
			margin: 0;
		}

		// Goes under the text in a narrow card rather than cutting the country name
		> :last-child {
			flex-shrink: 0;
		}
	}

	&__heading {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		font-weight: 600;
	}

	&__option {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		min-width: 0;
	}

	&__flag {
		font-size: 1.2em;
	}

	&__name {
		display: flex;
		flex-direction: column;
		flex: 1;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
	}

	&__country {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__code {
		padding: 0 calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-pill);
		background: var(--color-background-dark);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__hint {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		margin: calc(var(--default-grid-baseline) * 2) 0;
	}
}

.change {
	&__switch {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 3);
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		margin: 0 0 calc(var(--default-grid-baseline) * 4);
		border-radius: var(--border-radius-element);
		background: var(--color-background-hover);
	}

	&__code {
		font-weight: 600;
	}

	&__columns {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
		gap: calc(var(--default-grid-baseline) * 3);
	}

	&__column {
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container);
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
	}

	&__title {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		margin: 0 0 var(--default-grid-baseline);
		font-size: var(--default-font-size);
		font-weight: 600;
	}

	&__count {
		padding: 0 calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-pill);
		font-size: var(--font-size-small);
	}

	&__column--lost &__count {
		color: var(--color-error-text);
		background: color-mix(in srgb, var(--color-error) 15%, transparent);
	}

	&__column--gained &__count {
		color: var(--color-success-text);
		background: color-mix(in srgb, var(--color-success) 15%, transparent);
	}

	&__year {
		margin: calc(var(--default-grid-baseline) * 2) 0 var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		font-weight: 600;
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		margin: 0;
		padding: 0;
		list-style: none;

		li {
			display: grid;
			grid-template-columns: 110px 1fr;
			gap: calc(var(--default-grid-baseline) * 2);
		}
	}

	&__date {
		color: var(--color-text-maxcontrast);
		font-variant-numeric: tabular-nums;
	}

	&__day--off {
		opacity: 0.6;
	}

	&__tag {
		margin-inline-start: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}
}
</style>

<style lang="scss">
// The menu is appended to the body, out of reach of the scoped styles:
// a group heading is not an entry, so it gets no highlight
.vs__dropdown-option--disabled:has(.region-code__heading) {
	background: transparent !important;
	cursor: default;
}
</style>
