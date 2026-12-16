<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - What the batch changes do to each person (§6.5a), before they are applied:
  - the same review as the employees JSON import.
-->
<template>
	<NcDialog
		:name="plan ? n('absence', 'Apply the changes to %n person?', 'Apply the changes to %n people?', plan.changes.length) : t('absence', 'Review changes')"
		size="large"
		@update:open="(open) => !open && $emit('close')">
		<div class="review">
			<SkeletonList v-if="!plan && !errors.length" :rows="4" />
			<NcNoteCard v-if="errors.length" type="error">
				<p>{{ t('absence', 'Nothing can be saved yet:') }}</p>
				<ul class="review__errors">
					<li v-for="(error, index) in errors" :key="index">
						{{ error.message }}
					</li>
				</ul>
			</NcNoteCard>
			<EmployeesPlanTable v-if="plan" :plan="plan" />
		</div>

		<template #actions>
			<NcButton @click="$emit('close')">
				{{ t('absence', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="busy || !plan?.fingerprint || !plan.changes.length" @click="apply">
				{{ n('absence', 'Apply to %n person', 'Apply to %n people', plan?.changes.length ?? 0) }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { BatchChanges } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { onMounted } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import EmployeesPlanTable from './EmployeesPlanTable.vue'
import SkeletonList from './SkeletonList.vue'
import { useEmployeesPlan } from '../composables/useEmployeesPlan.ts'
import api from '../services/api.ts'

const props = defineProps<{
	uids: string[]
	changes: BatchChanges
}>()

const emit = defineEmits<{
	applied: []
	close: []
}>()

const { plan, errors, busy, review, apply } = useEmployeesPlan(
	(dryRun, fingerprint) => api.batchChangeEmployees(props.uids, props.changes, dryRun, fingerprint),
	() => emit('applied'),
)

onMounted(async () => {
	if (!await review()) {
		emit('close')
	}
})
</script>

<style scoped lang="scss">
.review {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);

	&__errors {
		margin: 0;
		padding-inline-start: calc(var(--default-grid-baseline) * 5);
		list-style: disc;
	}
}
</style>
