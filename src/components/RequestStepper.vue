<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Compact horizontal progress stepper for a request: Requested → Review → Outcome.
-->
<template>
	<ol class="stepper" :aria-label="t('absence', 'Request progress')">
		<li
			v-for="(step, i) in steps"
			:key="i"
			class="stepper__step"
			:class="[`stepper__step--${step.state}`, `stepper__step--${step.tone}`]">
			<span class="stepper__dot" aria-hidden="true">
				<component :is="step.icon" :size="16" />
			</span>
			<span class="stepper__label">{{ step.label }}</span>
			<span v-if="i < steps.length - 1" class="stepper__bar" aria-hidden="true" />
		</li>
	</ol>
</template>

<script setup lang="ts">
import type { Component } from 'vue'
import type { RequestStatus } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import CalendarPlusOutline from 'vue-material-design-icons/CalendarPlusOutline.vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import CircleSmall from 'vue-material-design-icons/CircleSmall.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import EyeOutline from 'vue-material-design-icons/EyeOutline.vue'
import HandBackLeftOutline from 'vue-material-design-icons/HandBackLeftOutline.vue'
import UndoVariant from 'vue-material-design-icons/UndoVariant.vue'

interface Step {
	label: string
	state: 'done' | 'current' | 'future'
	tone: 'default' | 'success' | 'error' | 'muted'
	icon: Component
}

const props = defineProps<{
	status: RequestStatus
}>()

const steps = computed<Step[]>(() => {
	const s = props.status
	const requested: Step = { label: t('absence', 'Requested'), state: 'done', tone: 'default', icon: CalendarPlusOutline }

	let review: Step
	if (['PENDING', 'ESCALATED', 'WITHDRAWAL_PENDING'].includes(s)) {
		review = { label: s === 'ESCALATED' ? t('absence', 'With HR') : t('absence', 'In review'), state: 'current', tone: 'default', icon: ClockOutline }
	} else {
		review = { label: t('absence', 'Reviewed'), state: 'done', tone: 'default', icon: EyeOutline }
	}

	let outcome: Step
	switch (s) {
		case 'APPROVED':
			outcome = { label: t('absence', 'Approved'), state: 'done', tone: 'success', icon: CheckCircleOutline }
			break
		case 'REJECTED':
			outcome = { label: t('absence', 'Declined'), state: 'done', tone: 'error', icon: HandBackLeftOutline }
			break
		case 'CANCELLED':
			outcome = { label: t('absence', 'Cancelled'), state: 'done', tone: 'muted', icon: Cancel }
			break
		case 'WITHDRAWAL_PENDING':
			outcome = { label: t('absence', 'Withdrawing'), state: 'current', tone: 'default', icon: UndoVariant }
			break
		default:
			outcome = { label: t('absence', 'Approval'), state: 'future', tone: 'default', icon: CircleSmall }
	}

	return [requested, review, outcome]
})
</script>

<style scoped lang="scss">
.stepper {
	display: flex;
	list-style: none;
	margin: 0;
	padding: 0;

	&__step {
		position: relative;
		flex: 1;
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: 4px;
		--tone: var(--color-primary-element);
	}

	&__step--success { --tone: var(--color-success); }
	&__step--error { --tone: var(--color-error); }
	&__step--muted { --tone: var(--color-text-maxcontrast); }

	&__dot {
		width: 30px;
		height: 30px;
		border-radius: 50%;
		display: flex;
		align-items: center;
		justify-content: center;
		font-size: 0.95rem;
		background: var(--color-background-dark);
		border: 2px solid var(--color-border);
		z-index: 1;
		transition: transform 200ms ease;
	}

	&__label {
		font-size: var(--font-size-small);
		text-align: center;
		color: var(--color-text-maxcontrast);
	}

	&__bar {
		position: absolute;
		top: 15px;
		inset-inline-start: 50%;
		width: 100%;
		height: 2px;
		background: var(--color-border);
		z-index: 0;
	}

	// done / current styling
	&__step--done &__dot,
	&__step--current &__dot {
		background: color-mix(in srgb, var(--tone) 18%, var(--color-main-background));
		border-color: var(--tone);
	}
	&__step--done &__label,
	&__step--current &__label {
		color: var(--color-main-text);
		font-weight: 600;
	}
	&__step--current &__dot {
		transform: scale(1.08);
		box-shadow: 0 0 0 4px color-mix(in srgb, var(--tone) 20%, transparent);
	}
	&__step--done &__bar {
		background: var(--tone);
	}
}

@media (prefers-reduced-motion: reduce) {
	.stepper__dot { transition: none; }
}
</style>
