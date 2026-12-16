<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - The same changes for many employees at once (§6.5a): pick people or paste
  - their names, switch on the changes, review and apply.
-->
<template>
	<div class="page batch">
		<header class="page__header">
			<div>
				<h2 class="page__title">
					{{ t('absence', 'Batch changes') }}
				</h2>
				<p class="batch__sub">
					{{ t('absence', 'Pick people, then the changes to make to all of them at once.') }}
				</p>
			</div>
		</header>

		<div class="batch__columns">
			<section class="batch__column">
				<h3 class="batch__heading">
					{{ t('absence', 'People') }}
				</h3>
				<SkeletonList v-if="loading" :rows="6" />
				<BatchPeople v-else v-model="selected" :rows="rows" />
			</section>

			<section class="batch__column">
				<h3 class="batch__heading">
					{{ t('absence', 'Changes') }}
				</h3>
				<BatchChangeCards v-model="form" :year="year" />
				<div class="batch__footer">
					<span class="batch__summary">{{ summary }}</span>
					<NcButton variant="primary" :disabled="!ready" @click="reviewing = true">
						{{ n('absence', 'Review changes for %n person', 'Review changes for %n people', selected.length) }}
					</NcButton>
				</div>
			</section>
		</div>

		<BatchReviewDialog
			v-if="reviewing && changes"
			:uids="selected"
			:changes="changes"
			@applied="applied"
			@close="reviewing = false" />
	</div>
</template>

<script setup lang="ts">
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import BatchChangeCards from '../../components/BatchChangeCards.vue'
import BatchPeople from '../../components/BatchPeople.vue'
import BatchReviewDialog from '../../components/BatchReviewDialog.vue'
import SkeletonList from '../../components/SkeletonList.vue'
import { useBatchChanges } from '../../composables/useBatchChanges.ts'

const { year, loading, rows, selected, form, changes, changeCount, ready, load } = useBatchChanges()

const reviewing = ref(false)

const summary = computed(() => (changeCount.value === 0
	? t('absence', 'Switch on a change')
	: n('absence', '%n change', '%n changes', changeCount.value) + ' · ' + n('absence', '%n person', '%n people', selected.value.length)))

onMounted(load)

/**
 * After applying: the list shows the new values, the people stay picked for
 * another change.
 */
function applied(): void {
	reviewing.value = false
	load()
}
</script>

<style scoped lang="scss">
.batch {
	&__sub {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__columns {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr));
		gap: calc(var(--default-grid-baseline) * 7);
		align-items: start;
	}

	&__column {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 3);
		min-width: 0;
	}

	&__heading {
		margin: 0;
		font-size: var(--default-font-size);
		font-weight: bold;
	}

	&__footer {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
		padding-top: calc(var(--default-grid-baseline) * 3);
		border-top: 1px solid var(--color-border);
	}

	&__summary {
		color: var(--color-text-maxcontrast);
	}
}
</style>
