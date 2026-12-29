<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - A small, warm summary of the year's time off so far: days taken, trips
  - booked, the longest break and the month with the most days off. Reads from the store's own
  - approved requests; renders nothing until there is at least one trip to show.
-->
<template>
	<section v-if="stats" class="yir">
		<header class="yir__head">
			<CreationOutline :size="20" class="yir__spark" />
			<h3 class="yir__title">
				{{ t('absence', 'Your year so far ({year})', { year }) }}
			</h3>
		</header>
		<div class="yir__grid">
			<div class="yir__tile">
				<span class="yir__value">{{ format(stats.days) }}</span>
				<span class="yir__label">{{ t('absence', 'days of leave taken') }}</span>
			</div>
			<div class="yir__tile">
				<span class="yir__value">{{ stats.trips }}</span>
				<span class="yir__label">{{ n('absence', 'trip booked', 'trips booked', stats.trips) }}</span>
			</div>
			<div class="yir__tile">
				<span class="yir__value">{{ format(stats.longest) }}</span>
				<span class="yir__label">{{ t('absence', 'longest break, in days') }}</span>
			</div>
			<div v-if="stats.favouriteMonth" class="yir__tile">
				<span class="yir__value yir__value--word">{{ stats.favouriteMonth }}</span>
				<span class="yir__label">{{ t('absence', 'most days off') }}</span>
			</div>
		</div>
	</section>
</template>

<script setup lang="ts">
import type { BalanceRow } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import CreationOutline from 'vue-material-design-icons/CreationOutline.vue'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { usedByMonth, usedInYear } from '../utils/balance.ts'
import { formatNumber, locale } from '../utils/locale.ts'

const props = defineProps<{
	year: number
}>()
const requestsStore = useRequestsStore()
const leaveTypesStore = useLeaveTypesStore()

/** The figures of the card */
interface YearStats {
	days: number
	trips: number
	longest: number
	favouriteMonth: string | null
}

/**
 * Summary of this year's approved, balance-counting leave (holidays and the
 * like — not sick leave, which is not a "trip"). Null when there is nothing
 * to celebrate yet, so the card stays hidden.
 */
const stats = computed<YearStats | null>(() => {
	const mine = requestsStore.requests.filter((r) => {
		if (r.status !== 'APPROVED') {
			return false
		}
		if (Number(r.startDate.slice(0, 4)) !== props.year) {
			return false
		}
		// Genuine, balance-counting leave only — not sick leave, and not a
		// withheld confidential absence (whose type is null on this view).
		const type = leaveTypesStore.leaveType(r.typeId)
		return type.countsAgainstBalance === true && type.key && type.key !== 'sick'
	})
	if (!mine.length) {
		return null
	}
	// The days taken in each month of the year, leave over a New Year split by its dates
	const counted = (row: BalanceRow) => row.countsAgainstBalance && row.typeKey !== 'sick'
	// The months show when the leave was taken; the total is what the balance rings count, so the two figures agree
	const months = usedByMonth(requestsStore.balance.balances, props.year, counted)
	const days = usedInYear(requestsStore.balance.balances, props.year, counted)
	const longest = Math.max(...mine.map((r) => r.workingDays))
	let favouriteMonth: string | null = null
	const peak = Math.max(...months)
	if (peak > 0) {
		favouriteMonth = new Date(props.year, months.indexOf(peak), 1)
			.toLocaleDateString(locale(), { month: 'long' })
	}
	return {
		days: Math.round(days * 10) / 10,
		trips: mine.length,
		longest: Math.round(longest * 10) / 10,
		favouriteMonth,
	}
})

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
.yir {
	padding: calc(var(--default-grid-baseline, 4px) * 4);
	border-radius: var(--border-radius-container);
	// A quiet, festive wash that reads in both themes.
	background: linear-gradient(135deg,
		color-mix(in srgb, var(--color-primary-element) 16%, var(--color-main-background)),
		color-mix(in srgb, var(--color-primary-element) 5%, var(--color-main-background)));
	border: 1px solid color-mix(in srgb, var(--color-primary-element) 24%, transparent);

	&__head {
		display: flex;
		align-items: center;
		gap: 8px;
		margin-bottom: 14px;
	}

	&__spark {
		font-size: 1.3rem;
		line-height: 1;
	}

	&__title {
		margin: 0;
		font-size: var(--default-font-size);
	}

	&__grid {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
		gap: calc(var(--default-grid-baseline, 4px) * 3);
	}

	&__tile {
		display: flex;
		flex-direction: column;
		gap: 2px;
	}

	// One size for numbers and the month name, so values and labels line up.
	&__value {
		font-size: var(--absence-font-size-figure);
		font-weight: 600;
		line-height: 1.2;
		color: var(--color-main-text);

		&--word {
			// Long month names should not blow the tile width out.
			overflow-wrap: anywhere;
		}
	}

	&__label {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}
}
</style>
