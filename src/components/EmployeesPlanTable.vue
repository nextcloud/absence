<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - What reviewed changes do to each employee (§6.5, §6.5a): now and after,
  - field by field.
-->
<template>
	<div class="plan">
		<p v-if="plan.unchanged" class="plan__hint">
			{{ n('absence', '{count} employee stays the same.', '{count} employees stay the same.', plan.unchanged, { count: plan.unchanged }) }}
		</p>
		<div v-if="plan.changes.length" class="plan__table">
			<table>
				<thead>
					<tr>
						<th>{{ t('absence', 'Employee') }}</th>
						<th>{{ t('absence', 'Field') }}</th>
						<th>{{ t('absence', 'Now') }}</th>
						<th>{{ t('absence', 'After') }}</th>
					</tr>
				</thead>
				<tbody>
					<template v-for="change in plan.changes" :key="change.user">
						<tr v-for="(field, index) in change.fields" :key="change.user + field.field">
							<td>
								<span v-if="index === 0" class="plan__person">
									<NcAvatar
										:user="change.user"
										:displayName="change.name"
										:size="28"
										disableMenu
										hideStatus />
									<span class="plan__name">
										{{ change.name }}
										<span class="plan__account">{{ change.user }}</span>
									</span>
								</span>
							</td>
							<td>{{ jsonChangeLabel(field) }}</td>
							<td class="plan__now">
								<span v-for="(line, i) in describeJsonChange(field).now" :key="i" class="plan__line">{{ line }}</span>
							</td>
							<td class="plan__after">
								<span v-for="(line, i) in describeJsonChange(field).after" :key="i" class="plan__line">{{ line }}</span>
							</td>
						</tr>
					</template>
				</tbody>
			</table>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { EmployeesJsonPlan } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import { describeJsonChange, jsonChangeLabel } from '../utils/employeeJson.ts'

defineProps<{
	plan: EmployeesJsonPlan
}>()
</script>

<style scoped lang="scss">
.plan {
	display: flex;
	flex-direction: column;
	gap: 12px;

	&__hint {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	// The modal sits outside the app's root, where the shared table styles apply
	&__table {
		max-height: 50vh;
		overflow: auto;

		table {
			width: 100%;
			border-collapse: collapse;
		}

		th, td {
			padding: 10px 8px;
			text-align: start;
			vertical-align: top;
			border-bottom: 1px solid var(--color-border);
		}

		th {
			position: sticky;
			top: 0;
			background: var(--color-main-background);
			font-size: var(--font-size-small);
			font-weight: 600;
			color: var(--color-text-maxcontrast);
		}
	}

	&__person {
		display: inline-flex;
		align-items: center;
		gap: 8px;
	}

	&__name {
		display: flex;
		flex-direction: column;
		line-height: 1.3;
	}

	&__account {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__line {
		display: block;
	}

	&__now {
		color: var(--color-text-maxcontrast);
	}

	&__after {
		color: var(--color-success-text);
		font-weight: 600;
	}
}
</style>
