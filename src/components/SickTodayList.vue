<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Who is off sick today (§5.6): everybody for HR, their reports for a
  - manager. The name opens the sick leave.
-->
<template>
	<section v-if="rows.length" class="sick-today">
		<h3 class="sick-today__title">
			{{ n('absence', '{count} person off sick today', '{count} people off sick today', rows.length, { count: rows.length }) }}
		</h3>
		<div class="table-wrap">
			<table class="tbl">
				<thead>
					<tr>
						<th>{{ t('absence', 'Employee') }}</th>
						<th>{{ t('absence', 'Type') }}</th>
						<th>{{ t('absence', 'Since') }}</th>
						<th>{{ t('absence', 'Until') }}</th>
						<th>
							{{ t('absence', 'Doctor\'s note') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in rows" :key="row.requestId">
						<td>
							<NcButton
								variant="tertiary"
								alignment="start"
								:aria-label="t('absence', 'Open the sick leave of {name}', { name: row.employeeName }, { escape: false, sanitize: false })"
								@click="requestsStore.select(row.requestId)">
								{{ row.employeeName }}
							</NcButton>
						</td>
						<td>{{ typeLabel(row.typeId) }}</td>
						<td>{{ formatDate(row.startDate) }}</td>
						<td>{{ row.openEnded ? t('absence', 'No end date yet') : formatDate(row.endDate) }}</td>
						<td>
							<span class="sick-today__note" :class="{ 'sick-today__note--in': row.hasNote }">
								{{ row.hasNote ? t('absence', 'Provided to HR') : t('absence', 'Not yet provided') }}
							</span>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
	</section>
</template>

<script setup lang="ts">
import type { SickToday } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { onMounted, shallowRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { formatDate } from '../utils/dates.ts'

const requestsStore = useRequestsStore()
const leaveTypesStore = useLeaveTypesStore()
const rows = shallowRef<SickToday[]>([])

/**
 * The label of a leave type, with its icon.
 *
 * @param typeId the leave type
 */
function typeLabel(typeId: number): string {
	const type = leaveTypesStore.leaveType(typeId)
	return `${type.icon ?? ''} ${type.label}`.trim()
}

onMounted(async () => {
	try {
		rows.value = await api.sickToday()
	} catch {
		// The list is extra information on the page: without it the rest still works
		rows.value = []
	}
})
</script>

<style scoped lang="scss">
.sick-today {
	margin-bottom: 24px;

	&__title {
		font-size: var(--default-font-size);
		font-weight: 600;
		margin: 0 0 8px;
	}

	&__note {
		border-radius: var(--border-radius-pill, 14px);
		padding: 1px 8px;
		font-size: var(--font-size-small);
		background: var(--color-background-dark);

		&--in {
			background: color-mix(in srgb, var(--color-success) 15%, transparent);
			color: var(--color-success-text, var(--color-success));
			font-weight: 600;
		}
	}
}
</style>
