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
				<div class="profile-timeline__year">
					<NcSelect
						v-model="year"
						:options="years"
						:clearable="false"
						:inputLabel="t('absence', 'Year')"
						labelOutside />
				</div>
				<NcRadioGroup
					class="profile-timeline__show"
					:modelValue="category"
					:label="t('absence', 'Show')"
					hideLabel
					@update:modelValue="category = toCategory($event)">
					<NcRadioGroupButton value="all" :label="t('absence', 'All')" />
					<NcRadioGroupButton
						v-for="option in categories"
						:key="option.id"
						:value="option.id"
						:label="option.label" />
				</NcRadioGroup>
			</div>

			<NcLoadingIcon v-if="loading" :size="32" class="profile-timeline__loading" />
			<NcNoteCard v-else-if="error" type="error" :text="error" />
			<NcEmptyContent
				v-else-if="!months.length"
				:name="t('absence', 'Nothing to show for {year}', { year })">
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
				<ul>
					<NcListItem
						v-for="(entry, index) in month.entries"
						:key="`${month.key}-${index}`"
						:name="timelineSentence(entry)"
						:details="formatDateTime(entry.createdAt)"
						:bold="false">
						<template #icon>
							<span class="profile-timeline__icon" aria-hidden="true">{{ timelineIcon(entry) }}</span>
						</template>
						<template #subname>
							{{ byline(entry) }}
						</template>
					</NcListItem>
				</ul>
			</section>
		</div>
	</NcDialog>
</template>

<script setup lang="ts">
import type { TimelineEntry } from '../types/index.ts'
import type { TimelineCategory } from '../utils/profileTimeline.ts'

import { t } from '@nextcloud/l10n'
import { computed, ref, toRef } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import TimelineClockOutline from 'vue-material-design-icons/TimelineClockOutline.vue'
import { useProfileTimeline } from '../composables/useProfileTimeline.ts'
import { formatDateTime, localizeDays } from '../utils/dates.ts'
import { timelineByMonth, timelineCategories, timelineIcon, timelineSentence } from '../utils/profileTimeline.ts'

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
const category = ref<TimelineCategory | 'all'>('all')
const categories = timelineCategories()

/**
 * @param value the value of the picked button
 */
function toCategory(value: string): TimelineCategory | 'all' {
	return categories.find((option) => option.id === value)?.id ?? 'all'
}

/** From this year back to the first one, newest first */
const years = computed(() => {
	const first = Math.min(props.firstYear ?? currentYear - 4, currentYear)
	return Array.from({ length: currentYear - first + 1 }, (_, i) => currentYear - i)
})

const { entries, loading, error } = useProfileTimeline(toRef(props, 'uid'), year)

const months = computed(() => timelineByMonth(entries.value, category.value === 'all' ? null : category.value))

// Their detail repeats the dates and type the sentence already says
const RESTATED = new Set(['request_created', 'request_imported', 'request_updated'])

/**
 * Who did it, and the note or detail when the viewer may read it
 *
 * @param entry the entry
 */
function byline(entry: TimelineEntry): string {
	const who = entry.actor === 'system'
		? t('absence', 'Automatically')
		: entry.actor ? (entry.actorName || entry.actor) : t('absence', 'Import')
	const note = entry.kind === 'vacation' ? entry.note : entry.kind === 'request' && entry.detail && !RESTATED.has(entry.eventType) ? localizeDays(entry.detail) : null
	return note ? `${who} · ${note}` : who
}
</script>

<style scoped lang="scss">
.profile-timeline {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	// The same height whatever the filter shows
	min-height: 75vh;
	padding-bottom: calc(var(--default-grid-baseline) * 4);

	&__filters {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 3);
		position: sticky;
		top: 0;
		z-index: 2;
		padding-block: calc(var(--default-grid-baseline) * 2);
		background: var(--color-main-background);
	}

	&__year {
		flex: 0 0 120px;

		// NcSelect is 260px wide at least: a year needs much less
		:deep(.v-select.select) {
			min-width: 0;
			width: 100%;
		}
	}

	&__show {
		flex: 1 1 auto;
		min-width: 0;
		white-space: nowrap;
	}

	&__loading {
		margin-block: calc(var(--default-grid-baseline) * 8);
	}

	&__month-name {
		margin: calc(var(--default-grid-baseline) * 2) 0 0;
		font-size: var(--default-font-size);
		color: var(--color-text-maxcontrast);
	}

	&__icon {
		display: grid;
		place-items: center;
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		border-radius: 50%;
		background: var(--color-background-hover);
		font-size: 20px;
	}
}
</style>
