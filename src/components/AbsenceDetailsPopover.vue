<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - The details of an absence in a small popover, opened by the pill or chip the
  - #trigger slot renders: a <button> bound to the slot's `attrs` (aria-expanded,
  - aria-haspopup). Escape closes it and focus goes back to that button.
-->
<template>
	<NcPopover popupRole="dialog">
		<template #trigger="{ attrs }">
			<slot name="trigger" :attrs="attrs" />
		</template>
		<template #default="{ hide }">
			<div class="absence-details" role="dialog" :aria-labelledby="headingId">
				<strong :id="headingId" class="absence-details__heading">{{ heading }}</strong>
				<span v-for="(line, i) in lines" :key="i">{{ line }}</span>
				<NcButton
					v-if="action"
					class="absence-details__action"
					variant="tertiary"
					size="small"
					@click="hide(); emit('action')">
					{{ action }}
				</NcButton>
			</div>
		</template>
	</NcPopover>
</template>

<script setup lang="ts">
import { useId } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcPopover from '@nextcloud/vue/components/NcPopover'

withDefaults(defineProps<{
	/** First line, in bold: whose absence, or what it is */
	heading: string
	lines: string[]
	/** Label of a tertiary button under the details, none when empty */
	action?: string
}>(), {
	action: '',
})

const emit = defineEmits<{
	action: []
}>()

const headingId = `absence-details-${useId()}`
</script>

<style scoped lang="scss">
.absence-details {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 2px;
	max-width: 280px;
	padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
	font-size: var(--font-size-small, 13px);
	color: var(--color-text-maxcontrast);

	&__heading {
		color: var(--color-main-text);
		font-size: var(--default-font-size);
	}

	&__action {
		margin-block-start: var(--default-grid-baseline);
		margin-inline-start: calc(var(--default-grid-baseline) * -2);
	}
}
</style>
