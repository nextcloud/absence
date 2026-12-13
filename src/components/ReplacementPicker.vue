<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="replacement-picker">
		<div class="replacement-picker__fields">
			<!-- ReplacementList shows the visible label, above all rows -->
			<NcSelectUsers
				:modelValue="selected ? userOption(selected) : undefined"
				:options="offered"
				:loading="loading"
				:filterable="false"
				:placeholder="placeholder"
				:required="required"
				labelOutside
				:aria-label-combobox="ariaLabel"
				@update:modelValue="selected = pickedUser($event)"
				@search="onSearch" />
			<!-- @slot What goes on the same line, after the person -->
			<slot />
		</div>
		<NcNoteCard v-if="away && selected" type="warning">
			<template v-if="suggestAnother">
				{{ t('absence', '{name} is off on some of these days. You can add a replacement who takes over from them.', { name: selected.displayName }, undefined, { escape: false, sanitize: false }) }}
			</template>
			<template v-else>
				{{ t('absence', '{name} is off on some of these days.', { name: selected.displayName }, undefined, { escape: false, sanitize: false }) }}
			</template>
		</NcNoteCard>
	</div>
</template>

<script setup lang="ts">
import type { UserRef } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { computed, toRef } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import { useReplacementPicker } from '../composables/useReplacementPicker.ts'
import { pickedUser, userOption } from '../utils/people.ts'

const selected = defineModel<UserRef | null>({ required: true })

const props = defineProps<{
	/** Whose absence it is: they cannot be their own replacement */
	subjectUid: string | null
	suggestions: UserRef[]
	/** The first day they cover, 'YYYY-MM-DD' */
	firstIso: string | null
	/** The last day they cover, 'YYYY-MM-DD' */
	lastIso: string | null
	placeholder: string
	ariaLabel: string
	required?: boolean
	/** Who may not be picked here: the people on the rows around it */
	exclude?: string[]
	/** Whether a replacement can be added after this one, when they are off */
	suggestAnother?: boolean
}>()

const { options, loading, away, onSearch } = useReplacementPicker({
	selected,
	subjectUid: toRef(props, 'subjectUid'),
	suggestions: toRef(props, 'suggestions'),
	firstIso: toRef(props, 'firstIso'),
	lastIso: toRef(props, 'lastIso'),
})

const offered = computed(() => options.value.filter((person) => !props.exclude?.includes(person.uid)).map(userOption))
</script>

<style scoped lang="scss">
.replacement-picker__fields {
	display: flex;
	gap: 8px;
	align-items: flex-end;

	:deep(.select) {
		flex: 1 1 auto;
		min-width: 0;
		margin: 0;
	}
}
</style>
