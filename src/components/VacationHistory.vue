<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  - Someone's vacation year by year: what they had, what was carried in and
  - what of it expired, the adjustments, what they took and what was left.
-->
<template>
	<div class="history">
		<p v-if="error" class="history__note">
			{{ error }}
		</p>
		<table v-else-if="years.length" class="history__table">
			<thead>
				<tr>
					<th>{{ t('absence', 'Year') }}</th>
					<th class="num">
						{{ t('absence', 'Allowance') }}
					</th>
					<th class="num">
						{{ t('absence', 'Carried in') }}
					</th>
					<th class="num">
						{{ t('absence', 'Adjusted') }}
					</th>
					<th class="num">
						{{ t('absence', 'Taken') }}
					</th>
					<th class="num">
						{{ t('absence', 'Left') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in years" :key="row.year">
					<th scope="row">
						{{ row.year }}
					</th>
					<td class="num">
						{{ fmt(row.baseDays) }}
					</td>
					<td class="num">
						{{ fmt(row.carriedIn) }}
						<span v-if="row.expired > 0" class="history__sub">{{ t('absence', '{days} expired', { days: fmt(row.expired) }) }}</span>
					</td>
					<td class="num">
						{{ row.adjustment ? signed(row.adjustment) : '–' }}
						<span
							v-for="(adjustment, index) in row.adjustments.filter((a) => a.note)"
							:key="index"
							class="history__sub">{{ signed(adjustment.days) }} · {{ adjustment.note }}</span>
					</td>
					<td class="num">
						{{ fmt(row.used) }}
						<span v-if="row.pending > 0" class="history__sub">{{ t('absence', '{days} waiting', { days: fmt(row.pending) }) }}</span>
					</td>
					<td class="num history__left" :class="{ 'history__left--negative': (row.left ?? 0) < 0 }">
						{{ row.left === null ? '–' : fmt(row.left) }}
					</td>
				</tr>
			</tbody>
		</table>
	</div>
</template>

<script setup lang="ts">
import type { VacationYear } from '../types/index.ts'

import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import api from '../services/api.ts'
import { serverMessage } from '../utils/errors.ts'
import { latestOnly } from '../utils/latest.ts'
import { locale } from '../utils/locale.ts'

const props = defineProps<{
	uid: string
}>()

const years = ref<VacationYear[]>([])
const error = ref<string | null>(null)
const startLoad = latestOnly()
const number = new Intl.NumberFormat(locale(), { maximumFractionDigits: 1 })

watch(() => props.uid, load)
onMounted(() => {
	load()
	// A recorded or corrected absence changes what was taken
	subscribe('absence:refresh', load)
})
onBeforeUnmount(() => unsubscribe('absence:refresh', load))

/**
 * Load the years of the person
 */
async function load(): Promise<void> {
	const isLatest = startLoad()
	try {
		const loaded = await api.getVacationHistory(props.uid)
		if (isLatest()) {
			years.value = loaded
			error.value = null
		}
	} catch (e) {
		if (isLatest()) {
			error.value = serverMessage(e) || t('absence', 'Could not load the vacation history')
		}
	}
}

/**
 * @param days a number of days
 */
function fmt(days: number): string {
	return number.format(days)
}

/**
 * @param days a number of days, with its sign
 */
function signed(days: number): string {
	return days > 0 ? `+${fmt(days)}` : fmt(days)
}
</script>

<style scoped lang="scss">
.history {
	overflow-x: auto;

	&__table {
		width: 100%;
		border-collapse: collapse;

		th,
		td {
			padding: 6px 8px;
			text-align: start;
			vertical-align: top;
			border-bottom: 1px solid var(--color-border);
		}

		thead th {
			color: var(--color-text-maxcontrast);
			font-weight: normal;
		}

		.num {
			text-align: end;
			font-variant-numeric: tabular-nums;
		}
	}

	&__sub {
		display: block;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__left {
		font-weight: bold;

		&--negative {
			color: var(--color-error-text);
		}
	}

	&__note {
		color: var(--color-text-maxcontrast);
	}
}
</style>
