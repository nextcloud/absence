<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - What the next year would give someone's vacation if nothing else changes (§6.2a).
-->
<template>
	<p class="next-year">
		<CalendarArrowRight :size="20" class="next-year__icon" />
		<span>
			<strong>{{ n('absence', '{year}: about {days} day', '{year}: about {days} days', estimate.days, { year: String(estimate.year), days: formatNumber(estimate.days) }) }}</strong>
			<span class="next-year__parts">
				{{ n('absence', '{base} and {carry} carried over, if nothing else is taken', '{base} and {carry} carried over, if nothing else is taken', estimate.carryOverDays, { base: formatNumber(estimate.baseDays), carry: formatNumber(estimate.carryOverDays) }) }}
			</span>
		</span>
	</p>
</template>

<script setup lang="ts">
import type { NextYearEstimate } from '../types/index.ts'

import { n } from '@nextcloud/l10n'
import CalendarArrowRight from 'vue-material-design-icons/CalendarArrowRight.vue'
import { formatNumber } from '../utils/locale.ts'

defineProps<{
	estimate: NextYearEstimate
}>()
</script>

<style scoped lang="scss">
.next-year {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 2);
	margin: 0;

	&__icon {
		color: var(--color-text-maxcontrast);
	}

	&__parts {
		display: block;
		color: var(--color-text-maxcontrast);
	}
}
</style>
