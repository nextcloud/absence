<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Gantt-style month timeline: one row per person with a sticky avatar rail and
  - continuous rounded leave pills across the day track (spec §15.2).
-->
<template>
	<div class="gantt">
		<div class="gantt__toolbar">
			<NcButton variant="tertiary" :ariaLabel="t('absence', 'Previous month')" @click="shift(-1)">
				<template #icon>
					<ChevronLeft class="absence-directional" :size="20" />
				</template>
			</NcButton>
			<strong class="gantt__month">{{ monthLabel }}</strong>
			<NcButton variant="tertiary" :ariaLabel="t('absence', 'Next month')" @click="shift(1)">
				<template #icon>
					<ChevronRight class="absence-directional" :size="20" />
				</template>
			</NcButton>
			<NcButton variant="tertiary" @click="goToday">
				{{ t('absence', 'Today') }}
			</NcButton>
		</div>

		<SkeletonList v-if="loading" :rows="4" class="gantt__loading" />

		<NcEmptyContent
			v-else-if="loadError"
			:name="t('absence', 'Could not load the absences')"
			:description="t('absence', 'Something went wrong while fetching the absences of this month.')">
			<template #icon>
				<AlertCircleOutline :size="20" />
			</template>
			<template #action>
				<NcButton @click="load">
					{{ t('absence', 'Try again') }}
				</NcButton>
			</template>
		</NcEmptyContent>

		<div v-else class="gantt__scroll">
			<!-- Read out as a list of people, each with their absences as text: the
			     day columns only mean something to the eye. -->
			<div
				class="gantt__grid"
				role="list"
				:aria-label="t('absence', 'Absences in {month}', { month: monthLabel })"
				:style="{ '--days': days.length }">
				<!-- header -->
				<div class="gantt__row gantt__row--head" aria-hidden="true">
					<div class="gantt__name gantt__name--head">
						{{ t('absence', 'Person') }}
					</div>
					<div class="gantt__track">
						<span
							v-for="d in days"
							:key="'h' + d.day"
							class="gantt__daynum"
							:class="{ 'gantt__daynum--today': d.index === todayIndex }"
							:style="{ '--day': d.index }">{{ d.day }}</span>
					</div>
				</div>

				<!-- rows -->
				<div
					v-for="row in rows"
					:key="row.uid"
					class="gantt__row"
					role="listitem">
					<div class="gantt__name">
						<NcAvatar
							:user="row.uid"
							:displayName="row.name"
							:size="24"
							hideStatus />
						<EmployeeName
							class="gantt__name-text"
							:uid="row.uid"
							:name="row.name"
							:link="selectable || row.uid === sessionStore.session.uid" />
					</div>
					<div class="gantt__track">
						<span
							v-for="d in days"
							:key="'c' + row.uid + d.day"
							class="gantt__col"
							:class="{ 'gantt__col--weekend': d.weekend, 'gantt__col--holiday': row.holidays.has(d.iso) }"
							:title="row.holidays.get(d.iso)"
							:style="{ '--day': d.index }">
							<span v-if="row.holidays.has(d.iso)" class="hidden-visually">{{ holidayLabel(row, d.iso) }}</span>
						</span>
						<span v-if="todayIndex >= 0" class="gantt__today" :style="{ '--day': todayIndex }" />
						<template v-for="(seg, i) in row.segments" :key="i">
							<!-- HR opens the request straight away: the sidebar has every detail -->
							<span v-if="selectable" class="gantt__pill-anchor" :style="{ '--day': seg.first, '--length': seg.length }">
								<button
									type="button"
									class="gantt__pill"
									:class="{
										'gantt__pill--pending': seg.pending,
										'gantt__pill--single': seg.length === 1,
										'gantt__pill--active': requestsStore.selectedId === seg.requestId,
									}"
									:style="{ '--pill': seg.color, '--pill-text': seg.textColor }"
									:title="seg.title"
									@click="$emit('select', seg.requestId)">
									<span class="gantt__pill-icon" aria-hidden="true">{{ seg.icon }}</span>
									<span class="hidden-visually">{{ seg.label }}</span>
								</button>
							</span>
							<AbsenceDetailsPopover
								v-else
								class="gantt__pill-anchor"
								:style="{ '--day': seg.first, '--length': seg.length }"
								:heading="row.name"
								:lines="seg.details">
								<template #trigger="{ attrs }">
									<button
										v-bind="attrs"
										type="button"
										class="gantt__pill"
										:class="{
											'gantt__pill--pending': seg.pending,
											'gantt__pill--single': seg.length === 1,
										}"
										:style="{ '--pill': seg.color, '--pill-text': seg.textColor }"
										:title="seg.title">
										<span class="gantt__pill-icon" aria-hidden="true">{{ seg.icon }}</span>
										<span class="hidden-visually">{{ seg.label }}</span>
									</button>
								</template>
							</AbsenceDetailsPopover>
						</template>
					</div>
				</div>
			</div>

			<NcEmptyContent
				v-if="!rows.length"
				:name="t('absence', 'No absences this month')"
				:description="t('absence', 'A calm, well-staffed month.')">
				<template #icon>
					<CalendarBlankOutline :size="20" />
				</template>
			</NcEmptyContent>
		</div>

		<div class="legend">
			<span v-for="item in legend" :key="item.key" class="legend__item">
				<span class="legend__swatch" :style="{ background: item.color }" />{{ item.icon }} {{ item.label }}
			</span>
			<span class="legend__item legend__item--muted">
				<span class="legend__swatch legend__swatch--pending" />{{ t('absence', 'Pending / not yet approved') }}
			</span>
			<span v-if="hasHolidays" class="legend__item legend__item--muted">
				<span class="legend__swatch legend__swatch--holiday" />{{ t('absence', 'Public holiday for this person') }}
			</span>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { CalendarResponse, CoverageEvent, CoverageScope, JsonMap, PeopleFilterValues, PersonHoliday } from '../types/index.ts'
import type { TimelineRow } from '../utils/timeline.ts'

import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import CalendarBlankOutline from 'vue-material-design-icons/CalendarBlankOutline.vue'
import ChevronLeft from 'vue-material-design-icons/ChevronLeft.vue'
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue'
import AbsenceDetailsPopover from './AbsenceDetailsPopover.vue'
import EmployeeName from './EmployeeName.vue'
import SkeletonList from './SkeletonList.vue'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { formatDate, toIso } from '../utils/dates.ts'
import { latestOnly } from '../utils/latest.ts'
import { locale } from '../utils/locale.ts'
import { timelineLegend, timelineRows } from '../utils/timeline.ts'
import { localeWeekend } from '../utils/weekdays.ts'

const props = withDefaults(defineProps<{
	scope?: CoverageScope
	// Pills open the request instead of a popover. Only set it where the
	// viewer may actually read every request in the timeline (HR's "Who's off") —
	// elsewhere the calendar can include leave whose detail the API would refuse.
	selectable?: boolean
	/** Only these people, see PeopleFilters */
	filters?: PeopleFilterValues | null
}>(), {
	scope: 'team',
	selectable: false,
	filters: null,
})
defineEmits<{
	select: [requestId: number]
}>()
const requestsStore = useRequestsStore()
const leaveTypesStore = useLeaveTypesStore()
const sessionStore = useSessionStore()

/** One day column of the month */
interface TimelineDay {
	day: number
	index: number
	/** A weekend day in the viewer's locale */
	weekend: boolean
	iso: string
}

const today = new Date()
const year = ref(today.getFullYear())
const month = ref(today.getMonth())
const events = shallowRef<CoverageEvent[]>([])
const people = shallowRef<CalendarResponse['people']>([])
const holidays = shallowRef<JsonMap<PersonHoliday[]>>([])
const loading = ref(true)
const loadError = ref(false)

// Fast month navigation: only the month asked for last may land.
const startLoad = latestOnly()

const firstDay = computed(() => new Date(year.value, month.value, 1))

const lastDay = computed(() => new Date(year.value, month.value + 1, 0))

const monthLabel = computed(() => firstDay.value.toLocaleDateString(locale(), { month: 'long', year: 'numeric' }))

const days = computed(() => {
	const arr: TimelineDay[] = []
	const weekend = localeWeekend()
	for (let i = 1; i <= lastDay.value.getDate(); i++) {
		const dt = new Date(year.value, month.value, i)
		arr.push({ day: i, index: i - 1, weekend: weekend.has(dt.getDay() || 7), iso: toIso(dt) })
	}
	return arr
})

const todayIndex = computed(() => {
	const now = new Date()
	if (now.getFullYear() === year.value && now.getMonth() === month.value) {
		return now.getDate() - 1
	}
	return -1
})

const rows = computed(() => timelineRows(events.value, holidays.value, year.value, month.value, leaveTypesStore.eventLook, people.value))

const hasHolidays = computed(() => rows.value.some((row) => row.holidays.size > 0))

const legend = computed(() => timelineLegend(events.value, leaveTypesStore.leaveTypes, leaveTypesStore.eventLook))

watch([() => props.scope, () => props.filters], () => {
	load()
})

onMounted(() => {
	load()
	// A cancellation made through the sidebar must drop off the timeline.
	window.addEventListener('absence:refresh', load)
})

onBeforeUnmount(() => {
	window.removeEventListener('absence:refresh', load)
})

/**
 * Fetch the absences of the month on show.
 */
async function load() {
	const isLatest = startLoad()
	loading.value = true
	loadError.value = false
	try {
		const fetched = await api.getCalendar(toIso(firstDay.value), toIso(lastDay.value), props.scope, props.filters ?? {})
		if (isLatest()) {
			events.value = fetched.events
			people.value = fetched.people
			holidays.value = fetched.holidays
		}
	} catch {
		if (isLatest()) {
			events.value = []
			people.value = []
			holidays.value = []
			loadError.value = true
		}
	} finally {
		if (isLatest()) {
			loading.value = false
		}
	}
}

/**
 * What a screen reader gets for a shaded day.
 *
 * @param row the person
 * @param iso the day, 'YYYY-MM-DD'
 */
function holidayLabel(row: TimelineRow, iso: string): string {
	return t('absence', 'Public holiday on {date}: {name}', { date: formatDate(iso), name: row.holidays.get(iso) ?? '' }, undefined, { escape: false, sanitize: false })
}

/**
 * Move to another month.
 *
 * @param delta the number of months to move by, -1 or 1
 */
function shift(delta: number) {
	let m = month.value + delta
	let y = year.value
	if (m < 0) {
		m = 11
		y--
	}
	if (m > 11) {
		m = 0
		y++
	}
	month.value = m
	year.value = y
	load()
}

/**
 * Come back to the current month.
 */
function goToday() {
	const now = new Date()
	year.value = now.getFullYear()
	month.value = now.getMonth()
	load()
}
</script>

<style scoped lang="scss">
$holiday-stripes: repeating-linear-gradient(-45deg, var(--color-primary-element) 0 2px, var(--color-primary-element-light) 2px 7px);

$name-w: 180px;
// Below this width per day the day area scrolls sideways instead of shrinking
$day-min-w: 24px;

.gantt {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline, 4px) * 3);

	&__toolbar {
		display: flex;
		align-items: center;
		gap: 8px;
	}

	&__month {
		font-size: var(--default-font-size);
		min-width: 150px;
		text-align: center;
	}

	&__scroll {
		overflow-x: auto;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container);

		// Keep a strip clear below the last row. The horizontal scrollbar lives
		// inside this box, and an overlay scrollbar (the macOS default) is painted
		// *over* the content rather than taking space of its own — so with the
		// pills sitting only 8px clear of the track's bottom edge it cut the last
		// row's pill and its selection ring in half. Only the last row could ever
		// show this, which is exactly how it was reported.
		padding-block-end: 12px;

		// This is a scroll container, so its automatic minimum size in a flex
		// column is 0 — a height-constrained ancestor could shrink it and clip
		// rows outright. Nothing constrains it today; this keeps it that way.
		flex: 0 0 auto;
	}

	&__grid {
		min-width: max-content;
	}

	&__row {
		display: flex;
		align-items: stretch;
		border-bottom: 1px solid var(--color-border-dark, var(--color-border));

		&:last-child { border-bottom: none; }

		&--head {
			position: sticky;
			top: 0;
			z-index: 3;
			background: var(--color-main-background);
		}
	}

	&__name {
		position: sticky;
		inset-inline-start: 0;
		z-index: 2;
		flex: 0 0 #{$name-w};
		width: $name-w;
		display: flex;
		align-items: center;
		gap: 8px;
		padding: 8px 12px;
		background: var(--color-main-background);
		border-inline-end: 1px solid var(--color-border);

		&--head {
			font-size: var(--font-size-small);
			color: var(--color-text-maxcontrast);
		}
	}

	&__name-text {
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
	}

	&__track {
		position: relative;
		height: 42px;
		flex: 1 1 auto;
		min-width: calc(var(--days) * #{$day-min-w});
	}

	// Day columns, the today line and the pills sit at a share of the track
	// width, so the whole month fits whatever the width.
	&__daynum,
	&__col,
	&__today {
		inset-inline-start: calc(var(--day) * 100% / var(--days));
	}

	&__daynum,
	&__col {
		width: calc(100% / var(--days));
	}

	&__daynum {
		position: absolute;
		top: 50%;
		transform: translateY(-50%);
		text-align: center;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);

		&--today {
			color: var(--color-primary-element-text, #fff);
			background: var(--color-primary-element);
			border-radius: var(--border-radius-element);
			padding: 1px 0;
		}
	}

	&__col {
		position: absolute;
		top: 0;
		bottom: 0;

		&--weekend { background: var(--color-background-dark); }
		// After the weekend so a holiday on a weekend day still shows as one.
		// Stripes of the primary colour: the light fill alone is too faint in dark mode.
		&--holiday { background: $holiday-stripes; }
	}

	&__today {
		position: absolute;
		top: 0;
		bottom: 0;
		width: 2px;
		background: var(--color-primary-element);
		opacity: 0.7;
		z-index: 1;
	}

	// Places the pill; the popover's wrapper element
	&__pill-anchor {
		position: absolute;
		top: 8px;
		inset-inline-start: calc(var(--day) * 100% / var(--days) + 2px);
		width: calc(var(--length) * 100% / var(--days) - 4px);
		height: 26px;
		z-index: 1;
	}

	// A <button>: override the server's control styling
	&__pill {
		width: 100%;
		height: 100%;
		min-height: 0;
		margin: 0;
		display: flex;
		align-items: center;
		padding: 0 8px;
		border: none;
		border-radius: var(--border-radius-pill, 14px);
		background: var(--pill);
		color: var(--pill-text, #fff);
		font: inherit;
		font-size: var(--font-size-small);
		text-align: start;
		overflow: hidden;
		cursor: pointer;
		animation: pill-in 300ms ease both;

		&:hover {
			filter: brightness(1.08);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: 1px;
		}

		// One day is barely wider than the icon: centre it instead of padding it off-centre
		&--single {
			justify-content: center;
			padding: 0;
		}

		// The line box of the small font sits the emoji above the middle
		&-icon {
			line-height: 1;
		}

		&--pending {
			background: repeating-linear-gradient(
				45deg,
				var(--pill),
				var(--pill) 6px,
				color-mix(in srgb, var(--pill) 55%, transparent) 6px,
				color-mix(in srgb, var(--pill) 55%, transparent) 12px
			);
			opacity: 0.9;
		}

		&--active {
			outline: 2px solid var(--color-main-text);
			outline-offset: 1px;
		}
	}
}

@keyframes pill-in {
	from { opacity: 0; transform: scaleX(0.9); transform-origin: left; }
	to { opacity: 1; transform: scaleX(1); }
}

.legend {
	display: flex;
	flex-wrap: wrap;
	gap: 14px;
	font-size: var(--font-size-small);
	color: var(--color-text-maxcontrast);

	&__item {
		display: inline-flex;
		align-items: center;
		gap: 6px;
	}

	&__swatch {
		width: 14px;
		height: 14px;
		border-radius: var(--border-radius-small);

		&--holiday { background: $holiday-stripes; }

		&--pending {
			background: repeating-linear-gradient(45deg, var(--color-text-maxcontrast), var(--color-text-maxcontrast) 3px, transparent 3px, transparent 6px);
		}
	}
}

@media (prefers-reduced-motion: reduce) {
	.gantt__pill { animation: none; }
}
</style>
