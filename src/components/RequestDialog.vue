<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Create / edit a leave request with a live working-day + balance preview (§15.2).
-->
<template>
	<NcDialog
		:name="dialogTitle"
		size="normal"
		isForm
		@submit="submit"
		@update:open="(open) => !open && $emit('close')">
		<div class="dialog">
			<NcNoteCard v-if="hrMode" type="info">
				{{ t('absence', 'Record an absence on behalf of an employee (e.g. sick leave). It is booked directly, without an approval step.') }}
			</NcNoteCard>

			<div v-if="hrMode" class="dialog__field">
				<label class="dialog__label">{{ t('absence', 'Employee') }}</label>
				<!-- eslint-disable @nextcloud/no-deprecated-library-props -- NcSelectUsers migration deferred: needs live-instance testing -->
				<NcSelect
					v-model="selectedEmployee"
					:options="employeeOptions"
					:loading="employeeLoading"
					:userSelect="true"
					label="displayName"
					:filterable="false"
					:placeholder="t('absence', 'Search for an employee…')"
					required
					:aria-label-combobox="t('absence', 'Employee')"
					@search="onEmployeeSearch" />
				<!-- eslint-enable @nextcloud/no-deprecated-library-props -->
			</div>

			<div class="dialog__field">
				<label class="dialog__label">{{ t('absence', 'Leave type') }}</label>
				<NcSelect
					v-model="selectedType"
					:options="typeOptions"
					label="label"
					:clearable="false"
					required
					:aria-label-combobox="t('absence', 'Leave type')">
					<template #option="{ icon, label, enabled }">
						<span class="opt">
							<span class="opt__icon">{{ icon }}</span>{{ label }}
							<span v-if="!enabled" class="dialog__optional">{{ t('absence', '(disabled)') }}</span>
						</span>
					</template>
					<template #selected-option="{ icon, label, enabled }">
						<span class="opt">
							<span class="opt__icon">{{ icon }}</span>{{ label }}
							<span v-if="!enabled" class="dialog__optional">{{ t('absence', '(disabled)') }}</span>
						</span>
					</template>
				</NcSelect>
			</div>

			<div v-if="showCategories" class="dialog__field">
				<label class="dialog__label">{{ t('absence', 'Category') }}</label>
				<NcSelect
					v-model="category"
					:options="categoryOptions"
					label="label"
					:clearable="false"
					:aria-label-combobox="t('absence', 'Category')">
					<template #option="{ icon, label, enabled }">
						<span class="opt">
							<span class="opt__icon">{{ icon }}</span>{{ label }}
							<span v-if="!enabled" class="dialog__optional">{{ t('absence', '(disabled)') }}</span>
						</span>
					</template>
					<template #selected-option="{ icon, label, enabled }">
						<span class="opt">
							<span class="opt__icon">{{ icon }}</span>{{ label }}
							<span v-if="!enabled" class="dialog__optional">{{ t('absence', '(disabled)') }}</span>
						</span>
					</template>
				</NcSelect>
				<p class="dialog__hint">
					{{ t('absence', 'Only HR ever sees this category. Everyone else, including the employee, sees a neutral absence.') }}
				</p>
			</div>

			<div v-if="showDisability" class="dialog__field">
				<NcCheckboxRadioSwitch v-model="disability">
					{{ t('absence', 'Disability-related leave') }}
				</NcCheckboxRadioSwitch>
				<p class="dialog__hint">
					{{ t('absence', 'For the additional statutory entitlement. Only HR can set and see this flag.') }}
				</p>
			</div>

			<div class="dialog__row">
				<div class="dialog__field">
					<NcDateTimePickerNative
						v-model="startDate"
						type="date"
						:label="t('absence', 'From')"
						required />
				</div>
				<div class="dialog__field">
					<NcDateTimePickerNative
						v-model="endDate"
						type="date"
						:label="t('absence', 'To')"
						:min="startDate"
						required />
				</div>
			</div>

			<NcNoteCard v-if="acrossNewYear && countsAgainstBalance" type="info">
				<template v-if="yearShare && yearShare.moved > 0">
					{{ t('absence', 'This absence runs across New Year: {kept} days come from {year} (all that is left) and {moved} from {next}.', { kept: formatDays(yearShare.kept), moved: formatDays(yearShare.moved), year: startYear, next: startYear + 1 }) }}
				</template>
				<template v-else>
					{{ t('absence', 'This absence runs across New Year. It uses what is left of {year} first, and the rest from {next}.', { year: startYear, next: startYear + 1 }) }}
				</template>
			</NcNoteCard>

			<div class="dialog__field">
				<NcTextField
					:modelValue="workingDays"
					type="number"
					:min="keepsStoredFraction ? undefined : 1"
					:max="calendarDays || undefined"
					:step="keepsStoredFraction ? 'any' : 1"
					required
					:label="t('absence', 'Working days')"
					@update:modelValue="onWorkingDaysInput" />
				<p class="dialog__hint" :class="{ 'dialog__hint--warning': estimate !== null }">
					{{ workingDaysHint }}
					<a
						v-if="isOwnLeave && (prefillActive || estimate !== null)"
						:href="settingsUrl"
						target="_blank"
						rel="noreferrer noopener"
						class="dialog__link">{{ t('absence', 'Check your working days') }}</a>
				</p>
			</div>

			<div v-if="balanceRow && selectedType && !hrMode && workingDaysNum > 0" class="preview" :style="{ '--type-color': typeColor }">
				<div class="preview__days">
					<span class="preview__count">
						<span aria-hidden="true">{{ selectedType.icon }}</span>
						{{ n('absence', '{days} day', '{days} days', workingDaysNum, { days: formatDays(workingDaysNum) }) }}
					</span>
					<span class="preview__caption">{{ selectedType.label }}</span>
				</div>
				<div class="preview__balance">
					<span>{{ t('absence', 'Available') }}</span>
					<strong>{{ formatDays(balanceRow.available) }} → {{ formatDays(projected) }}</strong>
					<span class="preview__bar" role="presentation">
						<span class="preview__bar-fill" :style="{ width: availablePct + '%' }" />
					</span>
				</div>
			</div>

			<NcNoteCard v-if="goesNegative" type="warning">
				{{ t('absence', 'Heads up: this goes beyond your available balance. You can still submit, HR may approve it.') }}
			</NcNoteCard>

			<NcNoteCard v-if="overlapCount" :type="tight ? 'warning' : 'info'">
				<template v-if="tight">
					{{ n('absence', 'Heads up: %n colleague is already off then ({names}), so approving this would leave the team thin. You can still submit.', 'Heads up: %n colleagues are already off then ({names}), so approving this would leave the team thin. You can still submit.', overlapCount, { names: overlapLabel }, { escape: false, sanitize: false }) }}
				</template>
				<template v-else>
					{{ n('absence', '%n colleague is off then ({names}).', '%n colleagues are off then ({names}).', overlapCount, { names: overlapLabel }, { escape: false, sanitize: false }) }}
				</template>
			</NcNoteCard>

			<div v-if="needsReplacement" class="dialog__field">
				<label class="dialog__label">
					{{ t('absence', 'Replacement') }}
					<span v-if="replacementRequired" class="dialog__req">*</span>
					<span v-else class="dialog__optional">{{ t('absence', '(optional)') }}</span>
				</label>
				<!-- eslint-disable @nextcloud/no-deprecated-library-props -- NcSelectUsers migration deferred: needs live-instance testing -->
				<NcSelect
					v-model="selectedReplacement"
					:options="replacementOptions"
					:loading="replacementLoading"
					:userSelect="true"
					label="displayName"
					:filterable="false"
					:placeholder="replacementPlaceholder"
					:required="replacementRequired"
					:aria-label-combobox="t('absence', 'Replacement')"
					@search="onReplacementSearch" />
				<!-- eslint-enable @nextcloud/no-deprecated-library-props -->
				<p class="dialog__hint">
					{{ replacementHint }}
				</p>
				<NcNoteCard v-if="replacementAway && selectedReplacement" type="warning">
					{{ t('absence', '{name} is off on some of these days.', { name: selectedReplacement.displayName }, undefined, { escape: false, sanitize: false }) }}
				</NcNoteCard>
				<NcButton
					v-if="selectedReplacement && !withSecond"
					class="dialog__add-second"
					variant="tertiary"
					@click="withSecond = true">
					<template #icon>
						<AccountPlus :size="20" />
					</template>
					{{ t('absence', 'Add a second replacement') }}
				</NcButton>
			</div>

			<div v-if="needsSecond" class="dialog__field">
				<label class="dialog__label">
					{{ t('absence', 'Second replacement') }}
				</label>
				<div class="dialog__second">
					<!-- eslint-disable @nextcloud/no-deprecated-library-props -- NcSelectUsers migration deferred: needs live-instance testing -->
					<NcSelect
						v-model="secondReplacement"
						class="dialog__second-person"
						:options="secondOptions"
						:loading="secondLoading"
						:userSelect="true"
						label="displayName"
						:filterable="false"
						:placeholder="t('absence', 'Who takes over?')"
						:required="true"
						:aria-label-combobox="t('absence', 'Second replacement')"
						@search="onSecondSearch" />
					<!-- eslint-enable @nextcloud/no-deprecated-library-props -->
					<NcDateTimePickerNative
						v-model="handoverDate"
						type="date"
						:label="t('absence', 'Takes over on')"
						:min="handoverMin"
						:max="endDate"
						required />
				</div>
				<p class="dialog__hint">
					{{ handoverHint }}
				</p>
				<NcNoteCard v-if="secondAway && secondReplacement" type="warning">
					{{ t('absence', '{name} is off on some of these days.', { name: secondReplacement.displayName }, undefined, { escape: false, sanitize: false }) }}
				</NcNoteCard>
				<NcButton variant="tertiary" @click="removeSecond">
					<template #icon>
						<AccountRemove :size="20" />
					</template>
					{{ t('absence', 'Remove the second replacement') }}
				</NcButton>
			</div>

			<div class="dialog__field">
				<label class="dialog__label">
					{{ t('absence', 'Reason') }}
					<span v-if="requiresNote" class="dialog__req">*</span>
					<span v-else class="dialog__optional">{{ t('absence', '(optional)') }}</span>
				</label>
				<NcTextArea
					v-model="reason"
					:placeholder="t('absence', 'Optional note for your manager')"
					resize="vertical"
					rows="2"
					:required="requiresNote" />
			</div>
		</div>

		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ t('absence', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" type="submit" :disabled="submitting">
				<template #icon>
					<NcLoadingIcon v-if="submitting" :size="20" />
					<Send v-else :size="20" />
				</template>
				{{ submitLabel }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type {
	BalanceRow,
	ContractPeriod,
	HolidayRecord,
	LeaveRequest,
	LeaveType,
	UserRef,
} from '../types/index.ts'
import type { RequestFormValues } from '../utils/requestPayload.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AccountPlus from 'vue-material-design-icons/AccountPlus.vue'
import AccountRemove from 'vue-material-design-icons/AccountRemove.vue'
import Send from 'vue-material-design-icons/Send.vue'
import { useReplacementPicker } from '../composables/useReplacementPicker.ts'
import { useTeamCoverage } from '../composables/useTeamCoverage.ts'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { weekdaysOn } from '../utils/contract.ts'
import { countWorkingDays, dayBefore, formatDate, parseWeekdays, toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatRegionCode, makeHolidayChecker } from '../utils/holidays.ts'
import { missingYears } from '../utils/holidayYears.ts'
import { latestOnly } from '../utils/latest.ts'
import { categoriesOf, parentType, topLevelTypes } from '../utils/leaveTypeGroups.ts'
import { formatNumber } from '../utils/locale.ts'
import { namesAndMore } from '../utils/people.ts'
import { defaultLeaveType, estimateMismatch, isStoredRange, prefilledWorkingDays } from '../utils/prefill.ts'
import { availablePercent, balanceRowFor, canSubmitRequest, colleaguesOff, coverageTight, handoverFits, projectedAvailable, wouldGoNegative } from '../utils/requestForm.ts'
import { offeredLeaveTypes, requestChanges, requestCreation } from '../utils/requestPayload.ts'
import { crossesNewYear, shareAcrossNewYear } from '../utils/yearSplit.ts'

const props = withDefaults(defineProps<{
	request?: LeaveRequest | null
	// HR "record absence for an employee" mode (e.g. sick leave).
	hrMode?: boolean
	/** In hrMode, who the absence is recorded for, picked already */
	employee?: UserRef | null
}>(), {
	request: null,
	hrMode: false,
	employee: null,
})
const emit = defineEmits<{
	close: []
	saved: []
}>()
const leaveTypesStore = useLeaveTypesStore()
const sessionStore = useSessionStore()
const requestsStore = useRequestsStore()

/** An entry of the category picker under sick or family leave: a null id is the parent type itself */
interface CategoryOption {
	id: number | null
	icon: string
	label: string
	enabled: boolean
}

const selectedType = ref<LeaveType | null>(null)
const category = ref<CategoryOption | null>(null)
const disability = ref(false)
const startIso = ref<string | null>(null)
const endIso = ref<string | null>(null)
const workingDays = ref<string | number>('')
// True once the user edits the field by hand — stops auto-prefill from
// overwriting their number (§7: prefilled but manually changeable).
const workingDaysTouched = ref(false)
const holidayChecker = ref<((iso: string) => boolean) | null>(null)
// The public holidays fetched so far for the person whose absence this is.
// Replaced with the person, so a late answer for the previous one lands nowhere.
let holidaySource: { code: string, years: Set<number>, days: HolidayRecord[] } | null = null
// The contract periods of somebody else whose absence this is, once loaded.
const subjectPeriods = ref<ContractPeriod[] | null>(null)
const reason = ref('')
const submitting = ref(false)
const selectedEmployee = ref<UserRef | null>(props.employee)
const employeeOptions = ref<UserRef[]>([])
const employeeLoading = ref(false)

// HR picking one employee after another: only the last one's data may land.
const startSubjectLoad = latestOnly()

const isEdit = computed(() => props.request !== null)

const dialogTitle = computed(() => {
	if (props.hrMode) {
		return t('absence', 'Record absence')
	}
	return isEdit.value ? t('absence', 'Edit request') : t('absence', 'Request time off')
})

const submitLabel = computed(() => {
	if (isEdit.value) {
		return t('absence', 'Save changes')
	}
	// HR records directly — there is no request/approval flow.
	return props.hrMode ? t('absence', 'Record absence') : t('absence', 'Send request')
})

/** The enabled types, and the type of the request being edited even when it was disabled since. */
const offeredTypes = computed<LeaveType[]>(() => offeredLeaveTypes(leaveTypesStore.enabledLeaveTypes, leaveTypesStore.leaveTypes, props.request))

const typeOptions = computed<LeaveType[]>(() => {
	// HR may record any enabled type (incl. sick); employees only self-requestable ones.
	// HR correcting an existing record needs the same full list — otherwise the
	// record's own type (sick) is missing from the picker it is preselected in.
	if (props.hrMode || (isEdit.value && sessionStore.session.isHr)) {
		// Confidential categories are picked under sick or family leave, not
		// as top-level types, unless their parent is not there to hang them off.
		return topLevelTypes(offeredTypes.value)
	}
	return offeredLeaveTypes(leaveTypesStore.requestableLeaveTypes, leaveTypesStore.leaveTypes, props.request)
})

/** The confidential (HR-only) types under the selected one: the server only sends these to HR. */
const categories = computed<LeaveType[]>(() => selectedType.value ? categoriesOf(selectedType.value, offeredTypes.value) : [])

const showCategories = computed<boolean>(() => {
	return (props.hrMode || (isEdit.value && sessionStore.session.isHr === true))
		&& categories.value.length > 0
})

/**
 * The disability flag (§5.8) is HR's alone, and belongs to annual leave —
 * the additional statutory entitlement it marks is annual leave.
 */
const showDisability = computed<boolean>(() => {
	return (props.hrMode || (isEdit.value && sessionStore.session.isHr === true))
		&& selectedType.value !== null
		&& selectedType.value.key === 'annual'
})

const categoryOptions = computed<[CategoryOption, ...CategoryOption[]]>(() => {
	const parent = selectedType.value
	let general = parent ? parent.label : ''
	if (parent?.key === 'sick') {
		general = t('absence', 'General sick leave')
	} else if (parent?.key === 'family') {
		general = t('absence', 'General family leave')
	}
	return [
		{ id: null, icon: parent ? parent.icon : '', label: general, enabled: true },
		...categories.value.map((c) => ({ id: c.id, icon: c.icon, label: c.label, enabled: c.enabled })),
	]
})

const typeColor = computed(() => selectedType.value ? selectedType.value.color : 'var(--color-primary-element)')

const requiresNote = computed(() => selectedType.value ? selectedType.value.requiresNote : false)

const needsReplacement = computed(() => selectedType.value ? selectedType.value.requiresReplacement : false)

const subjectUid = computed<string | null>(() => {
	// Whose leave this is — that person can't be their own replacement.
	return props.hrMode ? (selectedEmployee.value && selectedEmployee.value.uid) : (props.request ? props.request.employeeUid : sessionStore.session.uid)
})

/** Whether this dialog is about the signed-in user's own leave. */
const isOwnLeave = computed(() => subjectUid.value === sessionStore.session.uid)

/**
 * Whose absence this is, for wording aimed at somebody else's record.
 * Empty until HR has picked an employee, which the strings below allow for.
 */
const subjectName = computed(() => {
	if (props.hrMode) {
		return selectedEmployee.value ? selectedEmployee.value.displayName : ''
	}
	return props.request ? (props.request.employeeName || props.request.employeeUid) : ''
})

/**
 * Demanded only of somebody arranging their own leave: they know who can cover
 * and are asked to sort it out before going (§5.1). HR recording an absence for
 * somebody else is stating a fact, often after it happened, and cannot nominate
 * cover on their behalf — so the field is offered there but never required.
 * Mirrors the same rule in ReplacementService::plan().
 */
const replacementRequired = computed(() => needsReplacement.value && isOwnLeave.value)

const replacementPlaceholder = computed(() => {
	return isOwnLeave.value
		? t('absence', 'Who covers for you?')
		: t('absence', 'Who is the replacement?')
})

const replacementHint = computed(() => {
	if (isOwnLeave.value) {
		return t('absence', 'A colleague who covers your duties while you are away. They are notified once your leave is approved.')
	}
	return subjectName.value
		? t('absence', 'Optional. A colleague who covers for {name} while they are away, and is notified once this is recorded.', { name: subjectName.value }, undefined, { escape: false, sanitize: false })
		: t('absence', 'Optional. A colleague who covers these duties while this employee is away, and is notified once this is recorded.')
})

/** Whether a second colleague takes over from the first on the handover day (§5.1) */
const withSecond = ref(false)
const needsSecond = computed(() => needsReplacement.value && withSecond.value)
// 'YYYY-MM-DD', the first day of the second replacement
const handoverIso = ref<string | null>(null)
const handingOver = computed(() => needsSecond.value && !!startIso.value && !!endIso.value && handoverFits(startIso.value, endIso.value, handoverIso.value))
// The last day of the first replacement
const firstEndIso = computed(() => handingOver.value ? dayBefore(handoverIso.value as string) : endIso.value)

const {
	selected: selectedReplacement,
	options: replacementOptions,
	loading: replacementLoading,
	away: replacementAway,
	onSearch: onReplacementSearch,
	loadTeammates,
	pastReplacements,
} = useReplacementPicker({ subjectUid, isOwnLeave, needsReplacement, startIso, endIso: firstEndIso })

const {
	selected: secondReplacement,
	options: secondPickerOptions,
	loading: secondLoading,
	away: secondAway,
	onSearch: onSecondSearch,
} = useReplacementPicker({ subjectUid, isOwnLeave, needsReplacement: needsSecond, startIso: handoverIso, endIso })

// Nobody covers twice
const secondOptions = computed(() => secondPickerOptions.value.filter((option) => option.uid !== selectedReplacement.value?.uid))

const handoverDate = computed<Date | null>({
	get() {
		return handoverIso.value ? new Date(handoverIso.value + 'T00:00:00') : null
	},

	set(v) {
		handoverIso.value = v ? toIso(v) : null
	},
})

/** The second takes over at the earliest on the second day of the leave */
const handoverMin = computed(() => {
	if (!startIso.value) {
		return null
	}
	const day = new Date(startIso.value + 'T00:00:00')
	day.setDate(day.getDate() + 1)
	return day
})

const handoverHint = computed(() => {
	const first = selectedReplacement.value
	const second = secondReplacement.value
	if (!first || !second || !handingOver.value || !endIso.value) {
		return t('absence', 'The first replacement covers until the day before, the second from that day to the end.')
	}
	return t('absence', '{first} covers until {until}, then {second} until {end}.', {
		first: first.displayName,
		until: formatDate(firstEndIso.value),
		second: second.displayName,
		end: formatDate(endIso.value),
	}, undefined, { escape: false, sanitize: false })
})

/**
 * Back to one replacement covering the whole leave.
 */
function removeSecond() {
	withSecond.value = false
	secondReplacement.value = null
	handoverIso.value = null
}

// Bridge the native date pickers (Date objects) to our ISO string state.
const startDate = computed<Date | null>({
	get() {
		return startIso.value ? new Date(startIso.value + 'T00:00:00') : null
	},

	set(v) {
		startIso.value = v ? toIso(v) : null
		// Keep the end on/after the start.
		if (startIso.value && endIso.value && endIso.value < startIso.value) {
			endIso.value = startIso.value
		}
	},
})

const endDate = computed<Date | null>({
	get() {
		return endIso.value ? new Date(endIso.value + 'T00:00:00') : null
	},

	set(v) {
		endIso.value = v ? toIso(v) : null
	},
})

/**
 * Calendar days in the range: the most working days it can hold, one per day.
 * Zero while a date is missing or the end is before the start.
 */
const calendarDays = computed(() => startIso.value && endIso.value
	? countWorkingDays(startIso.value, endIso.value, new Set([1, 2, 3, 4, 5, 6, 7]))
	: 0)

const workingDaysNum = computed(() => {
	const v = parseFloat(String(workingDays.value))
	return Number.isFinite(v) ? v : 0
})

/** A half day saved before full days only stays accepted while the field still holds it (§3.3). */
const keepsStoredFraction = computed(() => props.request !== null
	&& !Number.isInteger(props.request.workingDays)
	&& workingDaysNum.value === props.request.workingDays)

/**
 * The weekdays the absent person works: mine from the session, somebody
 * else's from their contract on the first day of the absence. Null when
 * nothing is known, and then nothing is prefilled.
 */
const subjectWeekdays = computed<Set<number> | null>(() => {
	return isOwnLeave.value
		? parseWeekdays(sessionStore.session.workWeekdays || '1,2,3,4,5')
		: weekdaysOn(subjectPeriods.value, startIso.value)
})

// The prefill note only shows while the value is a count made here: not
// once edited, and not for the stored count of a saved request.
const prefillActive = computed(() => {
	return !workingDaysTouched.value
		&& subjectWeekdays.value !== null
		&& !isStoredRange(props.request, startIso.value, endIso.value)
})

/** What the dates add up to, while it differs from the number typed by hand */
const estimate = computed(() => estimateMismatch({
	request: props.request,
	touched: workingDaysTouched.value,
	startIso: startIso.value,
	endIso: endIso.value,
	weekdays: subjectWeekdays.value,
	isHoliday: holidayChecker.value,
}, workingDaysNum.value))

const workingDaysHint = computed(() => {
	const verify = props.hrMode ? [] : [t('absence', 'Your manager will verify it.')]
	if (estimate.value !== null) {
		return n('absence', 'The dates add up to {days} working day. Check the number you entered.', 'The dates add up to {days} working days. Check the number you entered.', estimate.value, { days: formatDays(estimate.value) })
	}
	if (prefillActive.value && !isOwnLeave.value) {
		return t('absence', 'Prefilled from the working days and public holidays of {name}. This is only an estimate: always check the number and adjust it manually if it is off.', { name: subjectName.value }, undefined, { escape: false, sanitize: false })
	}
	if (prefillActive.value) {
		return [t('absence', 'Prefilled from your working days and public holidays. This is only an estimate: always check the number and adjust it manually if it is off.'), ...verify].join(' ')
	}
	return [t('absence', 'Number of working days this absence covers (excluding weekends and public holidays). This is only an estimate: always check the number and adjust it manually if it is off.'), ...verify].join(' ')
})

/** Whether the picked range runs over New Year (§3.4) */
const acrossNewYear = computed(() => crossesNewYear(startIso.value, endIso.value))

const startYear = computed(() => Number((startIso.value ?? '').slice(0, 4)))

const countsAgainstBalance = computed(() => selectedType.value?.countsAgainstBalance ?? false)

const settingsUrl = computed(() => generateUrl('/settings/user/availability'))

const balanceRow = computed<BalanceRow | null>(() => {
	// The store holds the current user's balance, so only meaningful for self-service
	const type = selectedType.value
	if (!type || props.hrMode || !startIso.value) {
		return null
	}
	return balanceRowFor(requestsStore.balance.balances, type.id, startIso.value)
})

/**
 * How a new absence over New Year shares its days between both years, as the
 * server will count them. Null when it stays in one year, and for a change to
 * a saved absence, whose own days are already out of the available figure.
 */
const yearShare = computed(() => acrossNewYear.value && balanceRow.value && balanceRow.value.available !== null && !props.request
	? shareAcrossNewYear(balanceRow.value.available, workingDaysNum.value)
	: null)

/** The next year's row, for the days a new absence over New Year takes from it */
const nextYearRow = computed<BalanceRow | null>(() => yearShare.value && selectedType.value
	? balanceRowFor(requestsStore.balance.balances, selectedType.value.id, `${startYear.value + 1}-01-01`)
	: null)

/** The days the first year pays for */
const firstYearDays = computed(() => yearShare.value ? yearShare.value.kept : workingDaysNum.value)

const projected = computed<number | null>(() => balanceRow.value ? projectedAvailable(balanceRow.value, firstYearDays.value) : null)

const goesNegative = computed<boolean>(() => wouldGoNegative(balanceRow.value, countsAgainstBalance.value, firstYearDays.value)
	|| wouldGoNegative(nextYearRow.value, countsAgainstBalance.value, yearShare.value?.moved ?? 0))

const availablePct = computed(() => balanceRow.value ? availablePercent(balanceRow.value, projected.value ?? 0) : 0)

/**
 * The coverage endpoint answers for *my* team, so the warning only means
 * something when the leave is my own. HR recording an absence for someone
 * else would otherwise be shown their own colleagues, which is worse than
 * showing nothing.
 */
const coverageApplies = computed(() => !props.hrMode && subjectUid.value === sessionStore.session.uid)

const coverage = useTeamCoverage(startIso, endIso, coverageApplies)

/** Colleagues off during the picked dates, excluding me and this very request. */
const overlapNames = computed(() => colleaguesOff(coverage.value, sessionStore.session.uid, props.request?.id ?? null))

const overlapCount = computed(() => overlapNames.value.length)

const overlapLabel = computed(() => {
	const names = overlapNames.value
	return namesAndMore({ count: names.length, names: names.slice(0, 3) })
})

/** Whether submitting would push the team to the admin's concurrency limit, known before the ask, not after. */
const tight = computed(() => coverageTight(coverage.value))

const canSubmit = computed(() => canSubmitRequest({
	type: selectedType.value,
	startIso: startIso.value,
	endIso: endIso.value,
	workingDays: workingDaysNum.value,
	hrMode: props.hrMode,
	employee: selectedEmployee.value,
	replacementRequired: replacementRequired.value,
	replacement: selectedReplacement.value,
	secondReplacement: needsSecond.value ? secondReplacement.value : null,
	handoverIso: handoverIso.value,
	reason: reason.value,
}))

watch(selectedType, () => {
	// Leaving sick or family leave abandons any picked confidential category;
	// arriving on one starts from the explicit default, never an empty field,
	// and keeps the category a record being edited opened with.
	const picked = category.value
	if (!showCategories.value) {
		category.value = null
	} else if (!picked || picked.id === null || !categories.value.some((c) => c.id === picked.id)) {
		category.value = categoryOptions.value[0]
	}
})

watch(startIso, () => {
	recomputePrefill()
	loadHolidays()
})

watch(endIso, () => {
	recomputePrefill()
	loadHolidays()
})

watch(subjectUid, () => {
	loadSubject()
	loadTeammates()
})

onMounted(async () => {
	await initFromProps()
	loadSubject()
	loadTeammates()
	if (!props.hrMode && !requestsStore.balance.balances.length) {
		// No year on purpose: the server then answers every year, which balanceRow needs for leave booked in another year
		await requestsStore.loadMyBalance()
	}
})

/**
 * Take a number typed into the working-days field.
 *
 * @param v what the field holds now
 */
function onWorkingDaysInput(v: string | number) {
	workingDays.value = v
	workingDaysTouched.value = true
}

/** Prefill the working-day count from the picked range (see prefilledWorkingDays). */
function recomputePrefill() {
	const value = prefilledWorkingDays({
		request: props.request,
		touched: workingDaysTouched.value,
		startIso: startIso.value,
		endIso: endIso.value,
		weekdays: subjectWeekdays.value,
		isHoliday: holidayChecker.value,
	})
	if (value !== null) {
		workingDays.value = value
	}
}

/**
 * The working days and public holidays of the person whose absence this is.
 * Mine are in the session; somebody else's come from their profile. The
 * holidays load in the background and the prefill refreshes once they are
 * there: weekday counting works without them.
 */
async function loadSubject() {
	const isLatest = startSubjectLoad()
	subjectPeriods.value = null
	holidayChecker.value = null
	holidaySource = null
	recomputePrefill()
	const uid = subjectUid.value
	if (!uid) {
		return
	}
	let code = formatRegionCode(sessionStore.session.holidayCountry ?? '', sessionStore.session.holidayRegion ?? '')
	if (!isOwnLeave.value) {
		try {
			const profile = await api.getProfile(uid)
			if (!isLatest()) {
				return
			}
			subjectPeriods.value = profile.contract.periods
			code = profile.regionCode
			recomputePrefill()
		} catch {
			if (isLatest()) {
				showError(t('absence', 'Could not load the working days of {name}', { name: subjectName.value }, undefined, { escape: false, sanitize: false }))
			}
			return
		}
	}
	holidaySource = { code, years: new Set(), days: [] }
	await loadHolidays()
}

/**
 * Fetches the public holidays of the years of the picked range that are not
 * there yet, in one request, and refreshes the prefill with them.
 */
async function loadHolidays() {
	const source = holidaySource
	const years = source ? missingYears(startIso.value, endIso.value, source.years) : []
	if (!source || years.length === 0) {
		return
	}
	// Marked before the answer: both dates can change at once, and must not ask twice
	years.forEach((year) => source.years.add(year))
	try {
		const days = await api.listApplyingHolidays(source.code, `${Math.min(...years)}-01-01`, `${Math.max(...years)}-12-31`)
		source.days.push(...days)
		if (source === holidaySource) {
			holidayChecker.value = makeHolidayChecker(source.days)
			recomputePrefill()
		}
	} catch {
		// Load failed: prefill stays weekday-only, and the next date change asks again
		years.forEach((year) => source.years.delete(year))
	}
}

/**
 * A number of days for display.
 *
 * @param v the days, null or undefined when there is no figure
 */
function formatDays(v: number | null | undefined): string {
	if (v === null || v === undefined) {
		return '–'
	}
	return formatNumber(v)
}

/**
 * Fill the form from the request being edited, or with the defaults of a new one.
 */
async function initFromProps() {
	const types = typeOptions.value
	const request = props.request
	if (request) {
		const requestType = offeredTypes.value.find((x) => x.id === request.typeId) || null
		const parent = requestType ? parentType(requestType, offeredTypes.value) : null
		if (requestType && parent) {
			// A confidential record edits as its parent (sick or family leave) + its category.
			selectedType.value = parent
			category.value = { id: requestType.id, icon: requestType.icon, label: requestType.label, enabled: requestType.enabled }
		} else {
			// A type this page does not know stays unpicked: preselecting another one would save it.
			selectedType.value = requestType
		}
		disability.value = !!request.disability
		startIso.value = request.startDate
		endIso.value = request.endDate
		workingDays.value = String(request.workingDays)
		reason.value = request.reason || ''
		if (request.replacementUid) {
			selectedReplacement.value = { uid: request.replacementUid, displayName: request.replacementName || request.replacementUid }
		}
		const second = request.replacements[1]
		if (second) {
			withSecond.value = true
			secondReplacement.value = { uid: second.uid, displayName: second.displayName }
			handoverIso.value = second.firstDay
		}
	} else {
		selectedType.value = defaultLeaveType(types, props.hrMode)
		const today = toIso(new Date())
		startIso.value = today
		endIso.value = today
		// Prefill the replacement used last time (self-service only).
		if (!props.hrMode) {
			selectedReplacement.value = pastReplacements()[0] || null
		}
	}
}

/**
 * Search the employee HR records the absence for.
 *
 * @param query what was typed into the picker
 */
async function onEmployeeSearch(query: string) {
	if (!query || query.length < 2) {
		return
	}
	employeeLoading.value = true
	try {
		employeeOptions.value = await api.searchUsers(query)
	} catch {
		employeeOptions.value = []
	} finally {
		employeeLoading.value = false
	}
}

/**
 * Create the request, or save the changes to the one being edited.
 */
async function submit() {
	const type = selectedType.value
	const startDate = startIso.value
	const endDate = endIso.value
	// canSubmit already implies the type and both dates: repeated to narrow them.
	if (!canSubmit.value || !type || !startDate || !endDate) {
		return
	}
	submitting.value = true
	const form: RequestFormValues = {
		typeId: (showCategories.value && category.value && category.value.id !== null)
			? category.value.id
			: type.id,
		startDate,
		endDate,
		workingDays: workingDaysNum.value,
		reason: reason.value,
		asksReplacement: needsReplacement.value,
		replacementUid: selectedReplacement.value ? selectedReplacement.value.uid : null,
		secondReplacementUid: needsSecond.value && secondReplacement.value ? secondReplacement.value.uid : null,
		handoverDate: needsSecond.value ? handoverIso.value : null,
	}
	if (showDisability.value) {
		form.disability = disability.value
	}
	try {
		if (props.request) {
			await requestsStore.updateRequest(props.request.id, requestChanges(form, props.request))
		} else {
			// Whose absence it is only counts when it is recorded: the server does not read it on an update
			await requestsStore.createRequest(requestCreation(form, props.hrMode && selectedEmployee.value ? selectedEmployee.value.uid : null))
		}
		emit('saved')
	} catch (e) {
		const message = serverMessage(e)
		showError(message || t('absence', 'Could not save the request'))
	} finally {
		submitting.value = false
	}
}
</script>

<style scoped lang="scss">
.dialog {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline, 4px) * 3);
	padding: var(--default-grid-baseline, 4px);

	&__row {
		display: flex;
		gap: calc(var(--default-grid-baseline, 4px) * 3);
		flex-wrap: wrap;

		.dialog__field {
			flex: 1 1 140px;
		}
	}

	&__field {
		display: flex;
		flex-direction: column;
		gap: 4px;
	}

	&__label {
		font-weight: 600;
		font-size: var(--default-font-size);
	}

	&__req {
		color: var(--color-error);
	}

	&__optional {
		font-weight: 400;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__second {
		display: flex;
		gap: 12px;
		align-items: flex-end;
		flex-wrap: wrap;
	}

	&__second-person {
		flex: 1 1 200px;
	}

	&__add-second {
		margin-top: 4px;
	}

	&__hint {
		margin: 4px 0 0;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__hint--warning {
		color: var(--color-warning-text);
	}

	&__link {
		text-decoration: underline;
	}

}

.preview {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: calc(var(--default-grid-baseline, 4px) * 3);
	border-radius: var(--border-radius-large, 12px);
	background: color-mix(in srgb, var(--type-color) 12%, var(--color-main-background));
	border: 2px solid color-mix(in srgb, var(--type-color) 40%, transparent);

	&__days {
		display: flex;
		flex-direction: column;
		line-height: 1.1;
	}

	&__count {
		font-size: var(--absence-font-size-figure);
		font-weight: 600;
		color: var(--type-color);
	}

	&__caption {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__balance {
		flex: 0 1 50%;
		display: flex;
		flex-direction: column;
		align-items: flex-end;
		gap: 4px;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__bar {
		display: block;
		width: 100%;
		height: 6px;
		border-radius: 3px;
		background: var(--color-background-dark);
		overflow: hidden;
	}

	&__bar-fill {
		display: block;
		height: 100%;
		border-radius: 3px;
		background: var(--type-color);
		transition: width 300ms ease;
	}
}

.opt {
	display: inline-flex;
	align-items: center;
	gap: 8px;

	&__icon {
		font-size: 1.1em;
	}
}
</style>
