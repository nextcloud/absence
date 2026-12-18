<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="profile-calendar">
		<div class="profile-calendar__head">
			<h3>{{ t('absence', 'Absences') }}</h3>
			<div class="profile-calendar__nav">
				<NcButton
					variant="tertiary"
					:aria-label="t('absence', 'Previous month')"
					:disabled="!canGoBack(shown.year, shown.month, today)"
					@click="move(-1)">
					<template #icon>
						<ChevronLeft class="absence-directional" :size="20" />
					</template>
				</NcButton>
				<span class="profile-calendar__month" aria-live="polite">{{ monthName }}</span>
				<NcButton variant="tertiary" :aria-label="t('absence', 'Next month')" @click="move(1)">
					<template #icon>
						<ChevronRight class="absence-directional" :size="20" />
					</template>
				</NcButton>
				<NcButton :disabled="isCurrentMonth" @click="shown = { year: today.getFullYear(), month: today.getMonth() }">
					{{ t('absence', 'Today') }}
				</NcButton>
			</div>
		</div>

		<table class="profile-calendar__grid" :aria-busy="loading">
			<thead>
				<tr>
					<th
						v-for="weekday in weekdayNames"
						:key="weekday.iso"
						scope="col"
						:title="weekday.long">
						{{ weekday.short }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="week in weeks" :key="week[0]?.iso">
					<td
						v-for="day in week"
						:key="day.iso"
						:class="{
							'profile-calendar__day--out': !day.inMonth,
							'profile-calendar__day--weekend': day.weekend,
							'profile-calendar__day--off': day.nonWorking,
							'profile-calendar__day--today': day.iso === todayIso,
						}">
						<span class="profile-calendar__number">{{ day.day }}</span>
						<template v-if="day.inMonth">
							<span v-if="day.holiday" class="profile-calendar__holiday" :title="day.holiday"><PartyPopper :size="14" /><span class="profile-calendar__label"> {{ day.holiday }}</span></span>
							<span v-else-if="day.nonWorking" class="profile-calendar__note profile-calendar__label">{{ t('absence', 'Non-working day') }}</span>
							<template v-for="item in day.leave" :key="item.id">
								<AbsenceDetailsPopover
									v-if="day.labelled.has(item.id)"
									:heading="typeName(item)"
									:lines="[formatRange(item.startDate, item.endDate), ...replacementLines(item)]">
									<template #trigger="{ attrs }">
										<button
											v-bind="attrs"
											type="button"
											class="profile-calendar__chip"
											:style="{ '--chip-color': leaveTypesStore.leaveType(item.typeId).color }"
											:title="label(item)"
											:aria-label="leaveTypesStore.leaveType(item.typeId).label">
											{{ leaveTypesStore.leaveType(item.typeId).icon }}<span class="profile-calendar__label"> {{ leaveTypesStore.leaveType(item.typeId).label }}</span>
										</button>
									</template>
								</AbsenceDetailsPopover>
								<span
									v-else
									class="profile-calendar__chip"
									:style="{ '--chip-color': leaveTypesStore.leaveType(item.typeId).color }"
									:title="label(item)" />
							</template>
							<template v-if="!day.weekend && !day.nonWorking && !day.holiday">
								<template v-for="{ period, named } in periodsOn(covering, day.iso, day === week[0])" :key="period.employeeUid + period.firstDay">
									<AbsenceDetailsPopover
										v-if="named"
										:heading="coveringFor(period)"
										:lines="[formatRange(period.firstDay, period.lastDay)]">
										<template #trigger="{ attrs }">
											<button
												v-bind="attrs"
												type="button"
												class="profile-calendar__chip profile-calendar__chip--covering"
												:title="coveringFor(period)"
												:aria-label="coveringFor(period)">
												<HandshakeOutline :size="14" /><span class="profile-calendar__label"> {{ period.displayName }}</span>
											</button>
										</template>
									</AbsenceDetailsPopover>
									<span
										v-else
										class="profile-calendar__chip profile-calendar__chip--covering"
										:title="coveringFor(period)" />
								</template>
							</template>
						</template>
					</td>
				</tr>
			</tbody>
		</table>

		<p class="profile-calendar__legend">
			<span><i class="profile-calendar__swatch" />{{ t('absence', 'Non-working day') }}</span>
			<span><PartyPopper :size="16" /> {{ t('absence', 'Public holiday') }}</span>
			<span v-if="covering.length > 0"><HandshakeOutline :size="16" /> {{ t('absence', 'Covering for a colleague') }}</span>
		</p>
		<p v-if="!loading && empty" class="profile-calendar__empty">
			{{ t('absence', 'No absences in {month}', { month: monthName }) }}
		</p>
		<p class="profile-calendar__foot">
			<span v-if="!canGoBack(shown.year, shown.month, today)" class="profile-calendar__note">
				{{ t('absence', 'Older absences are in the full list.') }}
			</span>
			<RouterLink class="profile-calendar__link" :to="fullList">
				{{ t('absence', 'See all their absences') }} <span class="absence-arrow absence-directional">→</span>
			</RouterLink>
		</p>
	</div>
</template>

<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import type { ContractPeriod, Covering, LeaveRequest } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { getCanonicalLocale, getDayNames, getDayNamesMin, t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import ChevronLeft from 'vue-material-design-icons/ChevronLeft.vue'
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue'
import HandshakeOutline from 'vue-material-design-icons/HandshakeOutline.vue'
import PartyPopper from 'vue-material-design-icons/PartyPopper.vue'
import AbsenceDetailsPopover from './AbsenceDetailsPopover.vue'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { formatRange, toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { latestOnly } from '../utils/latest.ts'
import { canGoBack, monthGrid, periodsOn } from '../utils/monthGrid.ts'
import { weekOrder } from '../utils/weekdays.ts'

const props = defineProps<{
	uid: string
	/** The viewer is the person themselves */
	self: boolean
	/** The viewer is HR, who reads anybody's leave */
	isHr: boolean
	regionCode: string
	periods: ContractPeriod[]
}>()

/** Leave in force: approved, or approved with a withdrawal waiting (§3.1) */
const IN_FORCE = 'APPROVED,WITHDRAWAL_PENDING'

const leaveTypesStore = useLeaveTypesStore()
const today = new Date()
const todayIso = toIso(today)
const shown = ref({ year: today.getFullYear(), month: today.getMonth() })
const leave = ref<LeaveRequest[]>([])
/** The colleagues they cover for, and when */
const covering = ref<Covering[]>([])
const holidays = ref(new Map<string, string>())
const loading = ref(false)
const startLoad = latestOnly()

// The day name lists start on Sunday, ISO weekday 7
const weekdayNames = computed(() => weekOrder().map((day) => ({ iso: day, short: getDayNamesMin()[day % 7], long: getDayNames()[day % 7] })))
const monthName = computed(() => new Date(shown.value.year, shown.value.month, 1).toLocaleDateString(getCanonicalLocale(), { month: 'long', year: 'numeric' }))
const isCurrentMonth = computed(() => shown.value.year === today.getFullYear() && shown.value.month === today.getMonth())
const weeks = computed(() => monthGrid(shown.value.year, shown.value.month, leave.value, holidays.value, props.periods))
const empty = computed(() => !weeks.value.some((week) => week.some((day) => day.inMonth && (day.leave.length > 0 || periodsOn(covering.value, day.iso, false).length > 0))))

// The person reads theirs in My leave, HR in Absences, a manager in Team
const fullList = computed<RouteLocationRaw>(() => {
	if (props.self) {
		return { name: 'my' }
	}
	// Anyone else who sees the profile is the person's manager (or HR)
	return { name: props.isHr ? 'hr-absences' : 'team-absences', query: { employee: props.uid } }
})

watch([shown, () => props.uid, () => props.regionCode], load, { immediate: true })

// An absence recorded from the profile shows at once
onMounted(() => window.addEventListener('absence:refresh', load))
onBeforeUnmount(() => window.removeEventListener('absence:refresh', load))

/**
 * Moves the shown month.
 *
 * @param step months forward, or back when negative
 */
function move(step: number): void {
	const date = new Date(shown.value.year, shown.value.month + step, 1)
	shown.value = { year: date.getFullYear(), month: date.getMonth() }
}

/**
 * The type's emoji and label, or "Absent" when the viewer may not know it (§5.7).
 *
 * @param request the leave
 */
function typeName(request: LeaveRequest): string {
	const type = leaveTypesStore.leaveType(request.typeId)
	return `${type.icon} ${type.label}`
}

/**
 * Who covers, with their days when there are several.
 *
 * @param request the leave
 */
function replacementLines(request: LeaveRequest): string[] {
	if (request.replacements.length === 1) {
		return [t('absence', 'Replacement: {name}', { name: request.replacements[0]!.displayName }, undefined, { escape: false, sanitize: false })]
	}
	if (request.replacements.length > 1) {
		return [t('absence', 'Replacements:'), ...request.replacements.map((replacement) => `${replacement.displayName}, ${formatRange(replacement.firstDay, replacement.lastDay)}`)]
	}
	return []
}

/**
 * The type and who covers, for the tooltip.
 *
 * @param request the leave
 */
function label(request: LeaveRequest): string {
	return [typeName(request), ...replacementLines(request)].join('\n')
}

/**
 * @param period a colleague they cover for
 */
function coveringFor(period: Covering): string {
	return t('absence', 'Covering for {name}', { name: period.displayName }, undefined, { escape: false, sanitize: false })
}

/** Loads the month's leave and public holidays, the days around it included */
async function load(): Promise<void> {
	const isLatest = startLoad()
	const days = weeks.value.flat()
	const from = days.at(0)?.iso
	const to = days.at(-1)?.iso
	if (!from || !to) {
		return
	}
	loading.value = true
	try {
		const scope = props.self ? 'mine' : (props.isHr ? 'hr' : 'reports')
		const [requests, applying, covers] = await Promise.all([
			api.listRequests({ scope, status: IN_FORCE, from, to, limit: 500, ...(scope === 'hr' ? { employeeUid: props.uid } : {}) }),
			props.regionCode ? api.listApplyingHolidays(props.regionCode, from, to) : Promise.resolve([]),
			// A nice to have: a failure leaves the calendar as it was before
			api.covering(props.uid, from, to).catch(() => []),
		])
		if (!isLatest()) {
			return
		}
		// A manager's list holds all their reports
		leave.value = requests.filter((request) => request.employeeUid === props.uid)
		holidays.value = new Map(applying.map((holiday) => [holiday.date, holiday.label]))
		covering.value = covers
	} catch (e) {
		if (isLatest()) {
			showError(serverMessage(e) || t('absence', 'Could not load the absences'))
		}
	} finally {
		if (isLatest()) {
			loading.value = false
		}
	}
}
</script>

<style scoped lang="scss">
.profile-calendar {
	container-type: inline-size;

	&__head {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-block-end: calc(var(--default-grid-baseline) * 2);

		h3 {
			margin: 0;
		}
	}

	&__nav {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		margin-inline-start: auto;
	}

	&__month {
		min-width: 9em;
		text-align: center;
		font-weight: bold;
	}

	&__grid {
		width: 100%;
		table-layout: fixed;
		border-collapse: separate;
		border-spacing: 0;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container);
		overflow: hidden;

		th {
			padding: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
			background: var(--color-background-dark);
			color: var(--color-text-maxcontrast);
			font-size: var(--font-size-small, 13px);
			text-align: start;
		}

		td {
			height: 64px;
			padding: var(--default-grid-baseline);
			border-block-start: 1px solid var(--color-border);
			vertical-align: top;
			overflow: hidden;
		}
	}

	&__day--out &__number {
		opacity: .4;
	}

	&__day--weekend {
		background: var(--color-background-hover);
	}

	&__day--off {
		background: repeating-linear-gradient(135deg, var(--color-background-hover) 0 6px, transparent 6px 12px);
	}

	&__number {
		display: inline-block;
		min-width: 1.6em;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
		text-align: center;
	}

	&__day--today &__number {
		border-radius: var(--border-radius-pill);
		background: var(--color-primary-element);
		color: var(--color-primary-element-text);
		font-weight: bold;
	}

	&__chip {
		display: block;
		margin-block-start: 2px;
		padding: 0 var(--default-grid-baseline);
		min-height: 1.4em;
		border-inline-start: 3px solid var(--chip-color);
		border-radius: var(--border-radius-small, 4px);
		background: color-mix(in srgb, var(--chip-color) 20%, transparent);
		font-size: var(--font-size-small, 13px);
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
	}

	// The first chip of a stretch opens its details: a <button>, without the server's control styling
	button.profile-calendar__chip {
		width: 100%;
		height: auto;
		margin-inline: 0;
		margin-block-end: 0;
		border: none;
		border-inline-start: 3px solid var(--chip-color);
		color: var(--color-main-text);
		font: inherit;
		font-size: var(--font-size-small, 13px);
		text-align: start;
		cursor: pointer;

		&:hover {
			background: color-mix(in srgb, var(--chip-color) 30%, transparent);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: -2px;
		}
	}

	button.profile-calendar__chip--covering {
		border: 1px dashed var(--color-primary-element);

		&:hover {
			background: var(--color-background-hover);
		}
	}

	&__holiday,
	&__note {
		display: block;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
	}

	// Names only where a day is wide enough to read them: the emoji and the title stay
	&__chip--covering {
		border: 1px dashed var(--color-primary-element);
		background: transparent;
	}

	&__label {
		display: none;
	}

	@container (min-width: 700px) {
		&__label {
			display: inline;
		}
	}

	&__legend {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 4);
		margin-block-start: calc(var(--default-grid-baseline) * 2);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);

		span {
			display: inline-flex;
			align-items: center;
			gap: var(--default-grid-baseline);
		}
	}

	&__swatch {
		display: inline-block;
		width: 14px;
		height: 10px;
		border-radius: var(--border-radius-small);
		background: repeating-linear-gradient(135deg, var(--color-border-dark) 0 3px, transparent 3px 6px);
	}

	&__empty {
		margin-block-start: calc(var(--default-grid-baseline) * 2);
		color: var(--color-text-maxcontrast);
		text-align: center;
	}

	&__foot {
		display: flex;
		flex-wrap: wrap;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-block-start: calc(var(--default-grid-baseline) * 2);
	}

	&__link {
		margin-inline-start: auto;
		color: var(--color-primary-element);
		font-weight: bold;
	}
}
</style>
