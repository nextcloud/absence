<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- NcListItem renders its own <li>: it gets a list of its own so the row stays one element the list transitions can animate -->
	<li class="rli" :class="{ 'rli--active': active }" :style="{ '--type-color': type.color }">
		<ul class="rli__list" role="presentation">
			<NcListItem
				:name="title"
				:active="active"
				@click="select">
				<template #icon>
					<span class="rli__icon" :style="{ background: colorSoft }" aria-hidden="true">{{ type.icon }}</span>
				</template>
				<template #subname>
					<template v-for="(part, i) in subtitle" :key="i">
						<span v-if="i > 0">&nbsp;· </span>
						<span class="rli__part">{{ part }}</span>
					</template>
				</template>
				<template v-if="waiting" #details>
					<span :title="waiting.title">{{ waiting.label }}</span>
				</template>
				<template v-if="showStatus || othersOff" #indicator>
					<span v-if="othersOff" class="rli__clash" :title="othersOff.title">
						<span aria-hidden="true">⚠️</span>
						{{ othersOff.label }}
					</span>
					<StatusChip v-if="showStatus" :status="leaveTypesStore.displayStatus(request)" />
				</template>
			</NcListItem>
		</ul>
	</li>
</template>

<script setup lang="ts">
import type { LeaveRequest } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import StatusChip from './StatusChip.vue'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { formatDateTime, formatRange } from '../utils/dates.ts'
import { waitingFor } from '../utils/decision.ts'
import { namesAndMore } from '../utils/people.ts'

const props = withDefaults(defineProps<{
	request: LeaveRequest
	active?: boolean
	showEmployee?: boolean
}>(), {
	active: false,
	showEmployee: false,
})

const emit = defineEmits<{
	select: [id: number]
}>()

const leaveTypesStore = useLeaveTypesStore()

const type = computed(() => leaveTypesStore.leaveType(props.request.typeId))

// On a decision queue every row waits, so the status only tells a withdrawal apart
const showStatus = computed(() => !props.request.decision || props.request.status === 'WITHDRAWAL_PENDING')

const waiting = computed(() => {
	const since = props.request.decision?.waitingSince
	if (!since) {
		return null
	}
	return {
		label: waitingFor(since, new Date()),
		title: formatDateTime(since),
	}
})

const othersOff = computed(() => {
	const names = props.request.decision?.othersOff ?? []
	if (!names.length) {
		return null
	}
	return {
		label: t('absence', '{names} off too', { names: namesAndMore({ count: names.length, names: names.slice(0, 1) }) }, { escape: false, sanitize: false }),
		title: names.join(', '),
	}
})

const colorSoft = computed(() => `color-mix(in srgb, ${type.value.color} 18%, transparent)`)

/** Older payloads carry no name; the uid is a poor label but better than blank. */
const employeeName = computed(() => props.request.employeeName || props.request.employeeUid)

const title = computed(() => {
	if (props.showEmployee) {
		return `${employeeName.value} · ${type.value.label}`
	}
	return type.value.label
})

/** The parts of the date line, each kept on one line when the row wraps. */
const subtitle = computed(() => {
	const range = formatRange(props.request.startDate, props.request.endDate)
	const days = n('absence', '%n working day', '%n working days', props.request.workingDays)
	const after = props.request.decision?.availableAfter
	if (after !== undefined && after !== null) {
		return [range, days, n('absence', '%n available after', '%n available after', Math.round(after * 10) / 10)]
	}
	return [range, days]
})

/**
 * Selecting a row opens the detail sidebar — it must not navigate.
 *
 * NcListItem always renders an anchor and defaults its href to "#", and it
 * only calls preventDefault() itself when given a `to` (router-link) prop.
 * Left alone, the browser follows that "#" — which under this app's hash
 * history is the route "/", redirecting to My leave. So an HR user opening
 * someone's absence was thrown back to their own overview.
 *
 * @param event the native click NcListItem forwards
 */
function select(event?: MouseEvent) {
	event?.preventDefault?.()
	emit('select', props.request.id)
}
</script>

<style scoped lang="scss">
.rli__list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.rli {
	list-style: none;
	position: relative;
	container-type: inline-size;
	border-radius: var(--border-radius-element);
	transition: transform 150ms ease, background-color 150ms ease;

	// Leave-type accent as a straight vertical bar on the left (not following the
	// row's rounded corners).
	&::before {
		content: '';
		position: absolute;
		inset-inline-start: 0;
		top: 8px;
		bottom: 8px;
		width: 3px;
		border-radius: var(--border-radius-small);
		background: var(--type-color);
		z-index: 1;
	}

	&:hover {
		background: var(--color-background-hover);
		transform: translateY(-1px);
	}

	&--active {
		background: var(--color-background-hover);
	}

	// The list item pins its details column to the bottom: the chips sat lower in
	// a row without a waiting time than in one with it.
	:deep(.list-item-content__details) {
		justify-content: center;
	}

	// Round the list item so the stripe + hover background clip nicely.
	:deep(.list-item),
	:deep(.list-item__wrapper) {
		border-radius: var(--border-radius-element);
	}

	&__clash {
		display: inline-flex;
		align-items: center;
		gap: 4px;
		padding: 2px 10px;
		border-radius: var(--border-radius-pill, 16px);
		font-size: var(--font-size-small, 13px);
		font-weight: 600;
		color: var(--color-warning-text);
		background: color-mix(in srgb, var(--color-warning) 18%, var(--color-main-background));
		white-space: nowrap;
	}

	&__part {
		white-space: nowrap;
	}

	&__icon {
		display: flex;
		align-items: center;
		justify-content: center;
		width: 40px;
		height: 40px;
		border-radius: 50%;
		font-size: 1.2rem;
	}
}

// A narrow row stacks: the name and the date line wrap instead of being cut,
// and the waiting time and the chips move under them.
@container (max-width: 512px) {
	.rli {
		:deep(.list-item) {
			--list-item-height: auto;
		}

		:deep(.list-item__anchor) {
			flex-shrink: 1;
		}

		:deep(.list-item-content) {
			flex-wrap: wrap;
			gap: var(--default-grid-baseline);
		}

		:deep(.list-item-content__main) {
			flex-basis: 100%;
		}

		:deep(.list-item-content__name),
		:deep(.list-item-content__subname) {
			white-space: normal;
		}

		:deep(.list-item-content__details) {
			flex-direction: row;
			flex-wrap: wrap;
			justify-content: flex-start;
			align-items: center;
			gap: var(--default-grid-baseline);
		}
	}
}

@media (prefers-reduced-motion: reduce) {
	.rli {
		transition: none;
		&:hover { transform: none; }
	}
}
</style>
