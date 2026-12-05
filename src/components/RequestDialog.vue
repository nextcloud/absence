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

			<NcNoteCard v-if="isFollowUp" type="info">
				{{ t('absence', 'This is the rest of the absence you split at New Year. The part before it is already saved.') }}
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

			<NcNoteCard v-if="yearSplit" type="warning">
				<p>{{ t('absence', 'This absence runs across New Year. All its working days count for {year}, the year it starts in.', { year: yearSplit.firstEnd.slice(0, 4) }) }}</p>
				<NcButton
					v-if="!isEdit"
					class="dialog__split"
					variant="secondary"
					@click="splitAtNewYear">
					{{ t('absence', 'Split at New Year') }}
				</NcButton>
			</NcNoteCard>

			<NcNoteCard v-else-if="pendingRest" type="info">
				{{ t('absence', 'Once this part is saved, the form opens again for the rest: {range}.', { range: formatRange(pendingRest.startIso, pendingRest.endIso) }) }}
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
					<strong>{{ formatDays(balanceRow.available) }} → {{ formatDays(projectedAvailable) }}</strong>
					<span class="preview__bar" role="presentation">
						<span class="preview__bar-fill" :style="{ width: availablePct + '%' }" />
					</span>
				</div>
			</div>

			<NcNoteCard v-if="wouldGoNegative" type="warning">
				{{ t('absence', 'Heads up: this goes beyond your available balance. You can still submit, HR may approve it.') }}
			</NcNoteCard>

			<NcNoteCard v-if="overlapCount" :type="coverageTight ? 'warning' : 'info'">
				<template v-if="coverageTight">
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
	Coverage,
	CoverageEvent,
	HolidayRecord,
	LeaveRequest,
	LeaveType,
	UserRef,
} from '../types/index.ts'
import type { RequestFormValues } from '../utils/requestPayload.ts'
import type { DateRange, YearSplit } from '../utils/yearSplit.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Send from 'vue-material-design-icons/Send.vue'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { weekdaysOn } from '../utils/contract.ts'
import { countWorkingDays, formatRange, parseWeekdays, toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatRegionCode, makeHolidayChecker } from '../utils/holidays.ts'
import { missingYears } from '../utils/holidayYears.ts'
import { latestOnly } from '../utils/latest.ts'
import { categoriesOf, parentType, topLevelTypes } from '../utils/leaveTypeGroups.ts'
import { formatNumber } from '../utils/locale.ts'
import { namesAndMore, replacementSuggestions } from '../utils/people.ts'
import { defaultLeaveType, estimateMismatch, isStoredRange, prefilledWorkingDays } from '../utils/prefill.ts'
import { offeredLeaveTypes, requestChanges, requestCreation } from '../utils/requestPayload.ts'
import { restAfter, splitAtYearEnd } from '../utils/yearSplit.ts'

const props = withDefaults(defineProps<{
	request?: LeaveRequest | null
	// HR "record absence for an employee" mode (e.g. sick leave).
	hrMode?: boolean
}>(), {
	request: null,
	hrMode: false,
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
// The cut made with "Split at New Year": its rest is requested next, in this same form.
const split = ref<YearSplit | null>(null)
// True once the form moved on to the rest of a split absence.
const isFollowUp = ref(false)
const selectedEmployee = ref<UserRef | null>(null)
const employeeOptions = ref<UserRef[]>([])
const employeeLoading = ref(false)
const selectedReplacement = ref<UserRef | null>(null)
// The search results while at least two letters are typed, null otherwise.
const replacementResults = ref<UserRef[] | null>(null)
const replacementLoading = ref(false)
// The absent person's teammates, offered before anything is typed (§5.1).
const teammates = ref<UserRef[]>([])
const startTeammatesLoad = latestOnly()
// Whether the picked replacement is off during the picked dates, checked as they change.
const replacementAway = ref(false)
const startAwayLoad = latestOnly()
let awayTimer: ReturnType<typeof setTimeout> | undefined
// Who else on the team is off during the picked dates (§8), fetched as the
// dates change. Answers overtaken by a newer range are discarded.
const coverage = ref<Coverage | null>(null)
const startCoverageLoad = latestOnly()
let coverageTimer: ReturnType<typeof setTimeout> | undefined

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
 * Mirrors the same rule in RequestService::resolveReplacement().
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

/** Typed search results, else the colleagues chosen before and the teammates. */
const replacementOptions = computed<UserRef[]>(() => replacementResults.value ?? replacementSuggestions({
	past: isOwnLeave.value ? pastReplacements() : [],
	teammates: teammates.value,
	selected: selectedReplacement.value,
	subjectUid: subjectUid.value,
}))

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

/** Where the picked range would be cut at New Year, null while it stays within one year (§7). */
const yearSplit = computed(() => splitAtYearEnd(startIso.value, endIso.value))

/** The rest of a split absence, requested once the picked first part is saved. */
const pendingRest = computed(() => restAfter(split.value, startIso.value, endIso.value))

const settingsUrl = computed(() => generateUrl('/settings/user/availability'))

const balanceRow = computed<BalanceRow | null>(() => {
	// The store holds the current user's balance, so only meaningful for
	// self-service. Match the year the leave starts in — the balance list is
	// sorted newest-year first, so taking the first type match would show
	// next year's numbers as soon as any next-year data exists. When there is
	// no row for that year yet (e.g. booking far ahead), show no preview
	// rather than a wrong one.
	const type = selectedType.value
	if (!type || props.hrMode || !startIso.value) {
		return null
	}
	const year = parseInt(startIso.value.slice(0, 4), 10)
	return requestsStore.balance.balances.find((b) => b.typeId === type.id && b.year === year && b.entitlement !== null) || null
})

const projectedAvailable = computed<number | null>(() => {
	if (!balanceRow.value) {
		return null
	}
	return Math.round(((balanceRow.value.available ?? 0) - workingDaysNum.value) * 10) / 10
})

const wouldGoNegative = computed<boolean>(() => {
	return balanceRow.value !== null
		&& selectedType.value !== null
		&& selectedType.value.countsAgainstBalance
		&& projectedAvailable.value !== null
		&& projectedAvailable.value < 0
})

const availablePct = computed(() => {
	if (!balanceRow.value || !balanceRow.value.entitlement) {
		return 0
	}
	return Math.max(0, Math.min(100, ((projectedAvailable.value ?? 0) / balanceRow.value.entitlement) * 100))
})

/**
 * The coverage endpoint answers for *my* team, so the warning only means
 * something when the leave is my own. HR recording an absence for someone
 * else would otherwise be shown their own colleagues, which is worse than
 * showing nothing.
 */
const coverageApplies = computed(() => !props.hrMode && subjectUid.value === sessionStore.session.uid)

/** Colleagues off during the picked dates — excluding me and this very request. */
const overlaps = computed<CoverageEvent[]>(() => {
	if (!coverage.value) {
		return []
	}
	return coverage.value.events.filter((ev) => ev.employeeUid !== sessionStore.session.uid
		&& !(props.request && ev.requestId === props.request.id))
})

/** One entry per person: two requests from the same colleague are still one absence. */
const overlapNames = computed(() => [...new Set(overlaps.value.map((ev) => ev.displayName))])

const overlapCount = computed(() => overlapNames.value.length)

const overlapLabel = computed(() => {
	const names = overlapNames.value
	return namesAndMore({ count: names.length, names: names.slice(0, 3) })
})

/**
 * Whether submitting would push the team to the admin's concurrency limit —
 * the same arithmetic the manager sees when reviewing (CoverageService::
 * getRequestCoverage), shown here so it is known before the ask, not after.
 */
const coverageTight = computed(() => {
	if (!coverage.value || !coverage.value.threshold) {
		return false
	}
	return coverage.value.maxConcurrent + 1 >= coverage.value.threshold
})

const canSubmit = computed(() => {
	if (!selectedType.value || !startIso.value || !endIso.value || workingDaysNum.value <= 0) {
		return false
	}
	if (props.hrMode && !selectedEmployee.value) {
		return false
	}
	if (replacementRequired.value && !selectedReplacement.value) {
		return false
	}
	if (requiresNote.value && reason.value.trim() === '') {
		return false
	}
	return true
})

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
	scheduleCoverage()
})

watch(endIso, () => {
	recomputePrefill()
	loadHolidays()
	scheduleCoverage()
})

watch([startIso, endIso], () => {
	// Dates moved off the first part: the split is dropped for good, not kept for a later 31 December.
	if (!pendingRest.value) {
		split.value = null
	}
})

watch(subjectUid, () => {
	loadSubject()
	loadTeammates()
})

watch([selectedReplacement, startIso, endIso], () => {
	scheduleAway()
})

onBeforeUnmount(() => {
	clearTimeout(coverageTimer)
	clearTimeout(awayTimer)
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

/** Debounced: the dates move a lot while a picker is being dragged. */
function scheduleCoverage() {
	clearTimeout(coverageTimer)
	coverageTimer = setTimeout(() => loadCoverage(), 350)
}

/**
 * Load who else on my team is off during the picked dates.
 */
async function loadCoverage() {
	if (!coverageApplies.value || !startIso.value || !endIso.value || endIso.value < startIso.value) {
		coverage.value = null
		return
	}
	const isLatest = startCoverageLoad()
	try {
		const data = await api.getCoverage(startIso.value, endIso.value, 'team')
		if (isLatest()) {
			coverage.value = data
		}
	} catch {
		// Advisory only — a failed lookup must never stand between somebody and
		// their holiday, so it just leaves the hint out.
		if (isLatest()) {
			coverage.value = null
		}
	}
}

/** Debounced like the coverage note: the dates move a lot while a picker is being dragged. */
function scheduleAway() {
	replacementAway.value = false
	clearTimeout(awayTimer)
	awayTimer = setTimeout(() => loadAway(), 350)
}

/**
 * Check whether the picked replacement is off on any of the picked days.
 */
async function loadAway() {
	const replacement = selectedReplacement.value
	const isLatest = startAwayLoad()
	if (!needsReplacement.value || !replacement || !startIso.value || !endIso.value || endIso.value < startIso.value) {
		return
	}
	try {
		const { away } = await api.isAway(replacement.uid, startIso.value, endIso.value)
		if (isLatest()) {
			replacementAway.value = away === true
		}
	} catch {
		// Advisory only, like the coverage note: a failed check leaves the warning out.
	}
}

/**
 * The teammates of the person whose absence this is: mine, or for HR the
 * employee's. Only the last person picked lands.
 */
async function loadTeammates() {
	const isLatest = startTeammatesLoad()
	teammates.value = []
	const uid = subjectUid.value
	if (!uid) {
		return
	}
	try {
		const list = await api.teammates(isOwnLeave.value ? undefined : uid)
		if (isLatest()) {
			teammates.value = list
		}
	} catch {
		// Suggestions only: typing still searches the whole company.
	}
}

/**
 * Take a number typed into the working-days field.
 *
 * @param v what the field holds now
 */
function onWorkingDaysInput(v: string | number) {
	workingDays.value = v
	workingDaysTouched.value = true
}

/**
 * Shorten the request to end on 31 December and remember the rest. The count
 * goes back to the prefill, so a number typed for the long range does not stay.
 */
function splitAtNewYear() {
	const cut = yearSplit.value
	if (!cut) {
		return
	}
	split.value = cut
	workingDaysTouched.value = false
	endIso.value = cut.firstEnd
}

/**
 * Turn the form into a new request for the rest of a split absence, keeping
 * everything but the dates and the count. The first part is saved: the lists
 * reload now, as the form stays open and cancelling it only closes it.
 *
 * @param rest the range still to request
 */
function openRest(rest: DateRange) {
	split.value = null
	isFollowUp.value = true
	workingDaysTouched.value = false
	startIso.value = rest.startIso
	endIso.value = rest.endIso
	window.dispatchEvent(new CustomEvent('absence:refresh'))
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

// Distinct colleagues used as replacement in the user's past requests, newest first.
/**
 * @return the colleagues, as options of the replacement picker
 */
function pastReplacements(): UserRef[] {
	const seen = new Set<string>()
	const list: UserRef[] = []
	const own = requestsStore.requests
		.filter((r) => r.employeeUid === sessionStore.session.uid && r.replacementUid)
		.sort((a, b) => b.id - a.id)
	for (const r of own) {
		const uid = r.replacementUid
		if (uid && !seen.has(uid)) {
			seen.add(uid)
			list.push({ uid, displayName: r.replacementName || uid })
		}
	}
	return list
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
 * Search the colleague who covers the absence.
 *
 * @param query what was typed into the picker
 */
async function onReplacementSearch(query: string) {
	if (!query || query.length < 2) {
		replacementResults.value = null
		return
	}
	replacementLoading.value = true
	try {
		const users = await api.searchUsers(query)
		// A person can't be their own replacement.
		replacementResults.value = users.filter((u) => u.uid !== subjectUid.value)
	} catch {
		replacementResults.value = []
	} finally {
		replacementLoading.value = false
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
	// Read before the request is sent: the dates stay editable while it runs
	const rest = pendingRest.value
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
			if (rest) {
				openRest(rest)
				return
			}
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

	&__split {
		margin-top: calc(var(--default-grid-baseline, 4px) * 2);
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
