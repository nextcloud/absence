<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="page">
		<header class="page__header">
			<h2 class="page__title">
				{{ t('absence', 'Team') }}
			</h2>
			<NcButton v-if="sickReports.length" class="team-record" @click="openSickRecord?.()">
				<template #icon>
					<Thermometer :size="20" />
				</template>
				{{ t('absence', 'Record sick leave') }}
			</NcButton>
		</header>
		<SickTodayList v-if="sickReports.length" />
		<TeamTimeline scope="team" />

		<!-- The number a manager needs while deciding: how many days each report
		     has left. Same permission as opening each report's request detail
		     (the server scopes the endpoint to the caller's own reports). -->
		<section v-if="balances.length" class="team-balances">
			<h3 class="team-balances__title">
				{{ t('absence', 'Balances {year}', { year }) }}
			</h3>
			<div class="table-wrap">
				<table class="tbl">
					<thead>
						<tr>
							<th>{{ t('absence', 'Employee') }}</th>
							<th>{{ t('absence', 'Type') }}</th>
							<th class="num">
								{{ t('absence', 'Entitlement') }}
							</th>
							<th class="num">
								{{ t('absence', 'Taken') }}
							</th>
							<th class="num">
								{{ t('absence', 'Pending') }}
							</th>
							<th class="num">
								{{ t('absence', 'Available') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="row in balances" :key="row.employeeUid + '-' + row.typeId">
							<td>
								<div class="emp">
									<NcAvatar
										:user="row.employeeUid"
										:displayName="row.displayName"
										:size="24"
										hideStatus />
									<EmployeeName :uid="row.employeeUid" :name="row.displayName" link />
								</div>
							</td>
							<td><span class="type"><span aria-hidden="true">{{ row.typeIcon }}</span> {{ row.typeLabel }}</span></td>
							<td class="num">
								{{ fmt(row.entitlement) }}
							</td>
							<td class="num">
								{{ fmt(row.used) }}
							</td>
							<td class="num">
								{{ fmt(row.pending) }}
							</td>
							<td class="num lead" :class="availableClass(row)">
								{{ fmt(row.available) }}
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</section>
	</div>
</template>

<script setup lang="ts">
import type { EmployeeBalanceRow } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, inject, onMounted, shallowRef } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import Thermometer from 'vue-material-design-icons/Thermometer.vue'
import EmployeeName from '../components/EmployeeName.vue'
import SickTodayList from '../components/SickTodayList.vue'
import TeamTimeline from '../components/TeamTimeline.vue'
import api from '../services/api.ts'
import { useSessionStore } from '../stores/session.ts'
import { openSickRecordKey } from '../utils/injectionKeys.ts'
import { formatNumber } from '../utils/locale.ts'

const openSickRecord = inject(openSickRecordKey, undefined)
const sickReports = computed(() => useSessionStore().session.sickReports ?? [])

const year = new Date().getFullYear()
const balances = shallowRef<EmployeeBalanceRow[]>([])

onMounted(async () => {
	try {
		balances.value = await api.getTeamBalances(year)
	} catch {
		// The timeline stands on its own; a failed balances call costs the
		// table, not the page.
		showError(t('absence', 'Could not load the balances of your team'))
	}
})

/**
 * A figure of the table, or a dash when the type has none
 *
 * @param v the figure
 */
function fmt(v: number | null | undefined): string {
	return v === null || v === undefined ? '–' : formatNumber(v)
}

/**
 * The class that marks an overdrawn balance
 *
 * @param row the balance row
 */
function availableClass(row: EmployeeBalanceRow): string {
	return (row.available ?? 0) < 0 ? 'neg' : ''
}
</script>

<style scoped lang="scss">
.team-record {
	margin-inline-start: auto;
}

.team-balances {
	margin-top: 24px;

	&__title {
		margin: 0 0 8px;
	}
}

.emp, .type {
	display: inline-flex;
	align-items: center;
	gap: 8px;
}

.num.lead {
	font-weight: 600;

	&.neg {
		color: var(--color-error-text);
	}
}
</style>
