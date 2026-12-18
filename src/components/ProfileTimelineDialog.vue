<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Everything that happened to someone in a year (§6.4a): their profile, their
  - vacation days and their leave, month by month, filtered by kind of event.
-->
<template>
	<NcDialog
		:name="t('absence', 'Timeline of {name}', { name: displayName }, undefined, { escape: false, sanitize: false })"
		size="large"
		@update:open="(open) => !open && emit('close')">
		<div class="profile-timeline">
			<div class="profile-timeline__filters">
				<NcSelect
					v-model="year"
					class="profile-timeline__year"
					:options="years"
					:clearable="false"
					:inputLabel="t('absence', 'Year')" />
				<NcSelect
					v-model="types"
					class="profile-timeline__types"
					:options="typeOptions"
					:reduce="(option: TimelineTypeOption) => option.id"
					label="label"
					multiple
					keepOpen
					:inputLabel="t('absence', 'Events')"
					:placeholder="t('absence', 'All events')">
					<template #option="option">
						<span class="profile-timeline__option">
							<span aria-hidden="true">{{ option.icon }}</span>
							{{ option.label }}
							<span class="profile-timeline__count">{{ option.count }}</span>
						</span>
					</template>
				</NcSelect>
			</div>

			<NcLoadingIcon v-if="loading" :size="32" class="profile-timeline__loading" />
			<NcNoteCard v-else-if="error" type="error" :text="error" />
			<NcEmptyContent
				v-else-if="!months.length"
				:name="entries.length ? t('absence', 'No events of these kinds in {year}', { year }) : t('absence', 'Nothing happened in {year}', { year })">
				<template #icon>
					<TimelineClockOutline :size="20" />
				</template>
			</NcEmptyContent>

			<section
				v-for="month in months"
				v-else
				:key="month.key"
				class="profile-timeline__month">
				<h3 class="profile-timeline__month-name">
					{{ month.label }}
				</h3>
				<ol class="profile-timeline__list">
					<li v-for="(entry, index) in month.entries" :key="`${month.key}-${index}`" class="profile-timeline__entry">
						<span class="profile-timeline__marker" aria-hidden="true">{{ timelineTypeMeta(timelineType(entry)).icon }}</span>
						<div class="profile-timeline__body">
							<div class="profile-timeline__head">
								<strong>{{ title(entry) }}</strong>
								<span class="profile-timeline__time">{{ formatDateTime(entry.createdAt) }}</span>
							</div>
							<p class="profile-timeline__what">
								{{ what(entry) }}
								<span v-if="entry.kind === 'vacation'" class="profile-timeline__delta" :class="{ 'profile-timeline__delta--minus': entry.newValue < entry.oldValue }">
									{{ delta(entry.newValue - entry.oldValue) }}
								</span>
							</p>
							<div class="profile-timeline__who">
								<template v-if="entry.actor === 'system'">
									{{ t('absence', 'Automatically') }}
								</template>
								<template v-else-if="entry.actor">
									<NcAvatar
										:user="entry.actor"
										:displayName="entry.actorName || entry.actor"
										:size="20"
										hideStatus />
									{{ entry.actorName || entry.actor }}
								</template>
								<template v-else>
									{{ t('absence', 'Import') }}
								</template>
							</div>
							<p v-if="detail(entry)" class="profile-timeline__detail">
								{{ detail(entry) }}
							</p>
						</div>
					</li>
				</ol>
			</section>
		</div>
	</NcDialog>
</template>

<script setup lang="ts">
import type { TimelineEntry } from '../types/index.ts'
import type { TimelineTypeOption } from '../utils/profileTimeline.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, ref, toRef, watch } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import TimelineClockOutline from 'vue-material-design-icons/TimelineClockOutline.vue'
import { useProfileTimeline } from '../composables/useProfileTimeline.ts'
import { formatDateTime, formatRange, localizeDays } from '../utils/dates.ts'
import { formatNumber } from '../utils/locale.ts'
import { describeProfileChange } from '../utils/profileHistory.ts'
import { timelineByMonth, timelineType, timelineTypeMeta, timelineTypeOptions } from '../utils/profileTimeline.ts'

const props = defineProps<{
	uid: string
	displayName: string
	/** The first year to offer, the contract start's; the last five years when unknown */
	firstYear: number | null
}>()

const emit = defineEmits<{
	close: []
}>()

const currentYear = new Date().getFullYear()
const year = ref(currentYear)
const types = ref<string[]>([])

/** From this year back to the first one, newest first */
const years = computed(() => {
	const first = Math.min(props.firstYear ?? currentYear - 4, currentYear)
	return Array.from({ length: currentYear - first + 1 }, (_, i) => currentYear - i)
})

const { entries, loading, error } = useProfileTimeline(toRef(props, 'uid'), year)

const typeOptions = computed(() => timelineTypeOptions(entries.value))

const months = computed(() => timelineByMonth(entries.value, types.value))

// A kind of event the new year does not have would hide everything
watch(typeOptions, (options) => {
	types.value = types.value.filter((type) => options.some((option) => option.id === type))
})

/**
 * What the entry is about
 *
 * @param entry the entry
 */
function title(entry: TimelineEntry): string {
	const label = timelineTypeMeta(timelineType(entry)).label
	if (entry.kind === 'vacation') {
		return t('absence', '{figure} {year}', { figure: label, year: entry.year })
	}
	return label
}

/**
 * The change in words
 *
 * @param entry the entry
 */
function what(entry: TimelineEntry): string {
	if (entry.kind === 'profile') {
		return describeProfileChange(entry.change)
	}
	if (entry.kind === 'vacation') {
		return n('absence', '{type}: {before} → {after} day', '{type}: {before} → {after} days', entry.newValue, {
			type: entry.typeLabel || t('absence', 'Leave'),
			before: formatNumber(entry.oldValue),
			after: formatNumber(entry.newValue),
		}, { escape: false, sanitize: false })
	}
	return t('absence', '{type}, {dates}', { type: entry.typeLabel || t('absence', 'Leave'), dates: formatRange(entry.startDate, entry.endDate) }, undefined, { escape: false, sanitize: false })
}

/**
 * The note of an adjustment or the detail of a request, when the viewer may read it
 *
 * @param entry the entry
 */
function detail(entry: TimelineEntry): string | null {
	if (entry.kind === 'vacation') {
		return entry.note
	}
	return entry.kind === 'request' && entry.detail ? localizeDays(entry.detail) : null
}

/**
 * A difference of days with its sign
 *
 * @param days the difference
 */
function delta(days: number): string {
	return (days > 0 ? '+' : '−') + formatNumber(Math.abs(Math.round(days * 10) / 10))
}
</script>

<style scoped lang="scss">
.profile-timeline {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);
	padding-bottom: calc(var(--default-grid-baseline) * 4);

	&__filters {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 3);
		position: sticky;
		top: 0;
		z-index: 2;
		padding-block: calc(var(--default-grid-baseline) * 2);
		background: var(--color-main-background);
	}

	&__year {
		width: 140px;
	}

	&__types {
		flex: 1;
		min-width: 240px;
	}

	&__option {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		width: 100%;
	}

	&__count {
		margin-inline-start: auto;
		min-width: 24px;
		padding: 0 calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-pill);
		background: var(--color-background-dark);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		text-align: center;
	}

	&__loading {
		margin: calc(var(--default-grid-baseline) * 8) auto;
	}

	&__month-name {
		margin: 0 0 calc(var(--default-grid-baseline) * 2);
		font-size: var(--default-font-size);
		font-weight: bold;
		color: var(--color-text-maxcontrast);
	}

	&__list {
		list-style: none;
		margin: 0;
		padding: 0;
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__entry {
		display: flex;
		gap: calc(var(--default-grid-baseline) * 3);
		padding: calc(var(--default-grid-baseline) * 3);
		border: 2px solid var(--color-border);
		border-radius: var(--border-radius-large);
	}

	&__marker {
		flex: 0 0 auto;
		width: 32px;
		height: 32px;
		border-radius: 50%;
		display: flex;
		align-items: center;
		justify-content: center;
		background: var(--color-background-hover);
	}

	&__body {
		flex: 1;
		min-width: 0;
	}

	&__head {
		display: flex;
		align-items: baseline;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__time {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
		white-space: nowrap;
	}

	&__what {
		margin: calc(var(--default-grid-baseline) / 2) 0 0;
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__delta {
		padding: 0 calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-pill);
		background: var(--color-success);
		color: var(--color-success-text);
		font-size: var(--font-size-small);
		font-weight: bold;

		&--minus {
			background: var(--color-warning);
			color: var(--color-warning-text);
		}
	}

	&__who {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 1.5);
		margin-top: var(--default-grid-baseline);
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__detail {
		margin: calc(var(--default-grid-baseline) * 2) 0 0;
		padding: calc(var(--default-grid-baseline) * 1.5) calc(var(--default-grid-baseline) * 2.5);
		background: var(--color-background-hover);
		border-radius: var(--border-radius);
		font-size: var(--font-size-small);
		white-space: pre-wrap;
		overflow-wrap: anywhere;
	}
}
</style>
