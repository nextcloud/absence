<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="replacements">
		<span class="replacements__label">
			{{ drafts.length > 1 ? t('absence', 'Replacements') : t('absence', 'Replacement') }}
			<span v-if="!required" class="replacements__optional">{{ t('absence', '(optional)') }}</span>
		</span>
		<div v-for="(draft, index) in drafts" :key="index" class="replacements__row">
			<ReplacementPicker
				:modelValue="draft.person"
				:subjectUid="subjectUid"
				:suggestions="suggestions"
				:firstIso="days[index]?.first ?? null"
				:lastIso="days[index]?.last ?? null"
				:placeholder="index === 0 ? firstPlaceholder : t('absence', 'Who takes over?')"
				:ariaLabel="index === 0 ? t('absence', 'Replacement') : t('absence', 'Replacement {number}', { number: index + 1 })"
				:required="required || index > 0"
				:exclude="neighbours(index)"
				:suggestAnother="canAdd && index === drafts.length - 1"
				@update:modelValue="change(index, { person: $event })">
				<template v-if="drafts.length > 1">
					<NcDateTimePickerNative
						class="replacements__from"
						:modelValue="asDate(index === 0 ? startIso : draft.firstDay)"
						type="date"
						:label="t('absence', 'From')"
						:min="asDate(earliest(index))"
						:max="asDate(endIso)"
						:disabled="index === 0"
						required
						@update:modelValue="change(index, { firstDay: $event ? toIso($event) : null })" />
					<NcButton
						v-if="index > 0"
						variant="tertiary"
						:aria-label="t('absence', 'Remove this replacement')"
						@click="remove(index)">
						<template #icon>
							<Close :size="20" />
						</template>
					</NcButton>
					<span v-else class="replacements__spacer" />
				</template>
			</ReplacementPicker>
			<p v-if="drafts.length > 1 && days[index]" class="replacements__hint">
				{{ t('absence', 'Covers {range}', { range: formatRange(days[index]!.first, days[index]!.last) }) }}
			</p>
		</div>
		<p class="replacements__hint">
			{{ hint }}
		</p>
		<NcButton
			v-if="canAdd"
			class="replacements__add"
			variant="secondary"
			@click="add">
			<template #icon>
				<AccountPlusOutline :size="20" />
			</template>
			{{ t('absence', 'Add a replacement') }}
		</NcButton>
	</div>
</template>

<script setup lang="ts">
import type { UserRef } from '../types/index.ts'
import type { ReplacementDraft } from '../utils/replacements.ts'

import { t } from '@nextcloud/l10n'
import { computed, toRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import AccountPlusOutline from 'vue-material-design-icons/AccountPlusOutline.vue'
import Close from 'vue-material-design-icons/Close.vue'
import ReplacementPicker from './ReplacementPicker.vue'
import { useReplacementSuggestions } from '../composables/useReplacementPicker.ts'
import { formatRange, toIso } from '../utils/dates.ts'
import { coveredDays, nextTakeOver } from '../utils/replacements.ts'

/** Who covers, in the order they do: at least one row, maybe empty */
const drafts = defineModel<ReplacementDraft[]>({ required: true })

const props = defineProps<{
	/** Whose absence it is: they cannot be their own replacement */
	subjectUid: string | null
	/** Empty until HR picked the employee */
	subjectName: string
	isOwnLeave: boolean
	required: boolean
	/** The colleagues chosen before, offered first on their own leave */
	past: UserRef[]
	startIso: string | null
	endIso: string | null
}>()

const { suggestions } = useReplacementSuggestions({
	subjectUid: toRef(props, 'subjectUid'),
	isOwnLeave: toRef(props, 'isOwnLeave'),
	past: toRef(props, 'past'),
})

const days = computed(() => props.startIso && props.endIso ? coveredDays(props.startIso, props.endIso, drafts.value) : [])

const canAdd = computed(() => !!props.startIso && !!props.endIso && !!drafts.value.at(-1)?.person
	&& nextTakeOver(props.startIso, props.endIso, drafts.value) !== null)

const firstPlaceholder = computed(() => props.isOwnLeave ? t('absence', 'Who covers for you?') : t('absence', 'Who is the replacement?'))

const hint = computed(() => {
	if (drafts.value.length > 1) {
		return t('absence', 'Each one covers until the next one takes over. They are notified of their days once the leave is approved.')
	}
	if (props.isOwnLeave) {
		return t('absence', 'A colleague who covers your duties while you are away. They are notified once your leave is approved.')
	}
	return props.subjectName
		? t('absence', 'Optional. A colleague who covers for {name} while they are away, and is notified once this is recorded.', { name: props.subjectName }, undefined, { escape: false, sanitize: false })
		: t('absence', 'Optional. A colleague who covers these duties while this employee is away, and is notified once this is recorded.')
})

/**
 * @param iso 'YYYY-MM-DD'
 */
function asDate(iso: string | null): Date | null {
	return iso ? new Date(iso + 'T00:00:00') : null
}

/**
 * The first day a row may take over: the day after the row before did.
 *
 * @param index the row
 */
function earliest(index: number): string | null {
	if (index === 0) {
		return props.startIso
	}
	const before = index === 1 ? props.startIso : drafts.value[index - 1]!.firstDay
	return before && props.endIso ? nextTakeOver(before, props.endIso, [{ person: null, firstDay: null }]) : null
}

/**
 * @param index the row
 * @param patch what changed on it
 */
function change(index: number, patch: Partial<ReplacementDraft>) {
	drafts.value = drafts.value.map((draft, at) => at === index ? { ...draft, ...patch } : draft)
}

/**
 *
 */
function add() {
	drafts.value = [...drafts.value, { person: null, firstDay: nextTakeOver(props.startIso!, props.endIso!, drafts.value) }]
}

/**
 * Who the rows around one hold: nobody follows themselves.
 *
 * @param index the row
 */
function neighbours(index: number): string[] {
	return [drafts.value[index - 1], drafts.value[index + 1]].flatMap((draft) => draft?.person ? [draft.person.uid] : [])
}

/**
 * Removes a row. When the person before then follows themselves, they keep
 * covering through: the row after goes too.
 *
 * @param index the row
 */
function remove(index: number) {
	const before = drafts.value[index - 1]?.person?.uid
	const after = drafts.value[index + 1]?.person?.uid
	const merged = before !== undefined && before === after ? [index, index + 1] : [index]
	drafts.value = drafts.value.filter((_, at) => !merged.includes(at))
}
</script>

<style scoped lang="scss">
.replacements {
	display: flex;
	flex-direction: column;
	gap: 2px;

	&__label {
		font-weight: 600;
		font-size: var(--default-font-size);
	}

	&__optional {
		font-weight: 400;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__row + &__row {
		margin-top: 6px;
	}

	&__from {
		flex: 0 0 170px;
	}

	&__add {
		align-self: flex-end;
		margin-top: 4px;
	}

	// Keeps the first row's date under the others, where they have a remove button
	&__spacer {
		flex: 0 0 var(--default-clickable-area);
	}

	&__hint {
		margin: 0;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}
}
</style>
