<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Balance ring plus a breakdown ledger explaining how the number is composed:
  - base + carryover ± adjustment = entitlement, minus used/pending → available.
-->
<template>
	<div class="card">
		<BalanceRing :row="row" />
		<dl v-if="row.entitlement !== null" class="ledger">
			<div class="ledger__row">
				<dt>{{ t('absence', 'Base allowance') }}</dt>
				<dd>{{ format(row.baseDays) }}</dd>
			</div>
			<div v-if="row.carryOverDays" class="ledger__row">
				<dt>{{ t('absence', 'Carried over') }}</dt>
				<dd>{{ signed(row.carryOverDays) }}</dd>
			</div>
			<div v-if="row.manualAdjustment" class="ledger__row">
				<dt>{{ t('absence', 'Adjustment') }}</dt>
				<dd>{{ signed(row.manualAdjustment) }}</dd>
			</div>
			<div class="ledger__row ledger__row--total">
				<dt>{{ t('absence', 'Entitlement') }}</dt>
				<dd>{{ format(row.entitlement) }}</dd>
			</div>
			<div class="ledger__row">
				<dt>{{ t('absence', 'Used') }}</dt>
				<dd>{{ row.used ? '−' + format(row.used) : format(0) }}</dd>
			</div>
			<div v-if="row.pending" class="ledger__row ledger__row--pending">
				<dt>{{ t('absence', 'Pending approval') }}</dt>
				<dd>{{ '−' + format(row.pending) }}</dd>
			</div>
			<div
				class="ledger__row ledger__row--available"
				:class="{ 'ledger__row--negative': (row.available ?? 0) < 0 }"
				:style="{ '--type-color': row.typeColor }">
				<dt>{{ t('absence', 'Available') }}</dt>
				<dd>{{ format(row.available) }}</dd>
			</div>
		</dl>
		<p v-if="expiryNotice" class="card__notice">
			{{ expiryNotice }}
		</p>
	</div>
</template>

<script setup lang="ts">
import type { BalanceRow } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import BalanceRing from './BalanceRing.vue'
import { carryOverExpiryNotice } from '../utils/carryOver.ts'
import { formatNumber } from '../utils/locale.ts'

const props = defineProps<{
	row: BalanceRow
}>()

const expiryNotice = computed(() => carryOverExpiryNotice(props.row))

/**
 * A number of days in the account's locale.
 *
 * @param v the number of days, null counting as none
 */
function format(v: number | null): string {
	return formatNumber(v ?? 0)
}

/**
 * A number of days with its sign in front.
 *
 * @param v the number of days
 */
function signed(v: number): string {
	const n = Number(v)
	return (n >= 0 ? '+' : '−') + format(Math.abs(n))
}
</script>

<style scoped lang="scss">
.card {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline, 4px) * 4);
	flex-wrap: wrap;
	background: var(--color-background-hover);
	border-radius: var(--border-radius-large, 12px);
	padding: calc(var(--default-grid-baseline, 4px) * 2) calc(var(--default-grid-baseline, 4px) * 3);

	// Compact variant of the ring inside the card.
	:deep(.ring) {
		padding: calc(var(--default-grid-baseline, 4px));
		gap: 2px;
	}

	:deep(.ring__svg) {
		width: 92px;
		height: 92px;
	}

	:deep(.ring__value) {
		font-size: var(--absence-font-size-figure);
	}

	:deep(.ring__unit) {
		font-size: var(--font-size-small);
	}
}

// A line of its own under the ring and the ledger, in the tone of "Pending approval".
.card__notice {
	flex-basis: 100%;
	margin: 0;
	font-size: var(--font-size-small);
	text-align: end;
	color: var(--color-warning-text, var(--color-warning));
}

.ledger {
	flex: 1;
	min-width: 220px;
	max-width: 340px;
	margin: 0;
	// Push the ledger to the right edge of the card.
	margin-inline-start: auto;
	padding: 0;
	font-size: var(--font-size-small);

	&__row {
		display: flex;
		justify-content: space-between;
		gap: 12px;
		padding: 1px 0;
		color: var(--color-text-maxcontrast);

		// Undo the server-wide dt/dd defaults (12px padding, fixed dt width).
		dt,
		dd {
			padding: 0;
			margin: 0;
			width: auto;
		}

		dt {
			font-weight: 400;
			text-align: start;
		}

		dd {
			font-variant-numeric: tabular-nums;
		}

		&--total {
			border-top: 1px solid var(--color-border);
			color: var(--color-main-text);
			font-weight: 600;
		}

		&--pending {
			color: var(--color-warning-text, var(--color-warning));
		}

		&--available {
			border-top: 1px solid var(--color-border);
			color: var(--color-main-text);
			font-weight: 600;

			dd {
				color: var(--type-color, var(--color-main-text));
			}
		}

		// Overdrawn: never in the type's colour, which is green for vacation
		&--negative dd {
			color: var(--color-error-text);
		}
	}
}
</style>
