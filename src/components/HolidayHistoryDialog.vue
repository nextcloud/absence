<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog
		:name="t('absence', 'Changes to the public holidays')"
		size="normal"
		@update:open="(open) => !open && $emit('close')">
		<div class="holidays__form">
			<p v-if="!history.length">
				{{ t('absence', 'No changes yet.') }}
			</p>
			<ul class="holidays__history">
				<li v-for="(change, i) in history" :key="i">
					<span class="holidays__when">{{ formatDateTime(change.at) }}</span>
					{{ describeChange(change) }}
				</li>
			</ul>
		</div>
	</NcDialog>
</template>

<script setup lang="ts">
import type { HolidayChange, HolidayDescription } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import { formatDate, formatDateTime } from '../utils/dates.ts'
import { regionLabel } from '../utils/regions.ts'

defineProps<{
	/** The changes, newest first */
	history: HolidayChange[]
}>()

defineEmits<{
	close: []
}>()

/**
 * One sentence for an entry of the history.
 *
 * @param change the entry
 */
function describeChange(change: HolidayChange): string {
	const who = change.actorName || t('absence', 'An administrator')
	const day = (d: HolidayDescription) => `${d.label} (${formatDate(d.date)}, ${regionLabel(d.region)})`
	// Kept as a string for the default branch: a newer server may know more actions
	const action: string = change.action
	switch (change.action) {
		case 'added':
			return t('absence', '{who} added {day}', { who, day: day(change.detail) }, undefined, { escape: false, sanitize: false })
		case 'deleted':
			return t('absence', '{who} deleted {day}', { who, day: day(change.detail) }, undefined, { escape: false, sanitize: false })
		case 'changed':
			return t('absence', '{who} changed {before} to {after}', { who, before: day(change.detail.before), after: day(change.detail.after) }, undefined, { escape: false, sanitize: false })
		case 'imported':
			return n('absence', '{who} imported {count} public holiday', '{who} imported {count} public holidays', change.detail.count, { who, count: change.detail.count }, { escape: false, sanitize: false })
		case 'everyone_edits':
			return t('absence', '{who} let everyone edit public holidays', { who }, undefined, { escape: false, sanitize: false })
		case 'hr_edits':
			return t('absence', '{who} made public holidays editable by HR only', { who }, undefined, { escape: false, sanitize: false })
		default:
			return action
	}
}
</script>

<style scoped lang="scss">
.holidays {
	&__form {
		display: flex;
		flex-direction: column;
		gap: calc(2 * var(--default-grid-baseline));
		// No action buttons below to keep the list off the bottom edge
		padding-block-end: calc(3 * var(--default-grid-baseline));
	}

	&__when {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		margin-inline-end: var(--default-grid-baseline);
	}

	&__history {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		margin: 0;
		padding: 0;
		list-style: none;
	}
}
</style>
