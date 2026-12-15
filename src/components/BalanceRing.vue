<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Animated donut ring showing the available days of one leave type out of its
  - entitlement (§15.2).
-->
<template>
	<div class="ring" role="group" :aria-label="ariaLabel">
		<svg viewBox="0 0 120 120" class="ring__svg">
			<circle
				class="ring__track"
				cx="60"
				cy="60"
				:r="radius" />
			<circle
				class="ring__arc"
				cx="60"
				cy="60"
				:r="radius"
				:stroke="row.typeColor"
				:stroke-dasharray="circumference"
				:stroke-dashoffset="arcOffset"
				transform="rotate(-90 60 60)" />
			<text
				x="60"
				y="54"
				class="ring__value"
				:class="{ 'ring__value--negative': targetValue < 0 }">{{ valueLabel }}</text>
			<text x="60" y="74" class="ring__unit">{{ t('absence', 'available') }}</text>
		</svg>
		<div class="ring__label">
			<span class="ring__icon" aria-hidden="true">{{ row.typeIcon }}</span>
			<span class="ring__name">{{ row.typeLabel }}</span>
		</div>
		<div class="ring__meta">
			<template v-if="row.entitlement !== null">
				{{ t('absence', '{used} of {total} taken', { used: format(row.used), total: format(row.entitlement) }) }}
			</template>
			<template v-else>
				{{ t('absence', '{used} taken', { used: format(row.used) }) }}
			</template>
			<span v-if="row.pending > 0" class="ring__pending">· {{ t('absence', '{n} pending', { n: format(row.pending) }) }}</span>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { BalanceRow } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ringFigures } from '../utils/balance.ts'
import { countUp } from '../utils/countUp.ts'
import { formatNumber } from '../utils/locale.ts'

const props = defineProps<{
	row: BalanceRow
}>()

const radius = 50
const circumference = 2 * Math.PI * radius

const animated = ref(false)
const tween = ref(0)

const figures = computed(() => ringFigures(props.row))

// Animate from full (nothing drawn) to the available fraction.
const arcOffset = computed(() => animated.value ? circumference * (1 - figures.value.fraction) : circumference)

const targetValue = computed(() => figures.value.value)

const valueLabel = computed(() => format(tween.value))

const ariaLabel = computed(() => n('absence', '{type}: %n day available', '{type}: %n days available', targetValue.value, { type: props.row.typeLabel }, { escape: false }))

let stopCount: (() => void) | null = null

onMounted(() => {
	if (reducedMotion()) {
		animated.value = true
		tween.value = targetValue.value
		return
	}
	requestAnimationFrame(() => {
		animated.value = true
	})
	showTarget()
})

// The same ring can get another row, such as another year of the same type
watch(targetValue, () => showTarget())

onBeforeUnmount(() => stopCount?.())

/**
 * Whether the person asked the system for less motion
 */
function reducedMotion(): boolean {
	return window.matchMedia('(prefers-reduced-motion: reduce)').matches
}

/**
 * Bring the figure in the ring to the row's value, counting from what it shows now
 */
function showTarget(): void {
	stopCount?.()
	if (reducedMotion()) {
		tween.value = targetValue.value
		return
	}
	stopCount = countUp(tween.value, targetValue.value, (value) => {
		tween.value = value
	})
}

/**
 * A number of days in the account's locale.
 *
 * @param v the number of days
 */
function format(v: number): string {
	return formatNumber(v)
}
</script>

<style scoped lang="scss">
.ring {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 4px;
	padding: calc(var(--default-grid-baseline, 4px) * 3);

	&__svg {
		width: 120px;
		height: 120px;
	}

	&__track {
		fill: none;
		stroke: var(--color-background-darker, var(--color-border));
		stroke-width: 10;
	}

	&__arc {
		fill: none;
		stroke-width: 10;
		stroke-linecap: round;
		transition: stroke-dashoffset 900ms cubic-bezier(0.4, 0, 0.2, 1);
	}

	&__value {
		font-size: var(--absence-font-size-figure);
		font-weight: 600;
		text-anchor: middle;
		fill: var(--color-main-text);

		&--negative {
			fill: var(--color-error-text);
		}
	}

	&__unit {
		font-size: var(--font-size-small);
		text-anchor: middle;
		fill: var(--color-text-maxcontrast);
	}

	&__label {
		display: flex;
		align-items: center;
		gap: 6px;
		font-weight: 600;
	}

	&__meta {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__pending {
		color: var(--color-warning-text, var(--color-warning));
	}
}
</style>
