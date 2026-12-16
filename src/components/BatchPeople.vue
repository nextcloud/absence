<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Who the batch changes are for (§6.5a): ticked in the list of employees, or
  - pasted as names and matched. Both pick into the same selection.
-->
<template>
	<div class="people">
		<NcRadioGroup
			:modelValue="mode"
			:label="t('absence', 'Pick people')"
			hideLabel
			@update:modelValue="mode = $event === 'paste' ? 'paste' : 'list'">
			<NcRadioGroupButton value="list" :label="t('absence', 'Checklist')">
				<template #icon>
					<FormatListChecks :size="20" />
				</template>
			</NcRadioGroupButton>
			<NcRadioGroupButton value="paste" :label="t('absence', 'Paste names')">
				<template #icon>
					<TextBoxOutline :size="20" />
				</template>
			</NcRadioGroupButton>
		</NcRadioGroup>

		<template v-if="mode === 'list'">
			<NcTextField
				:modelValue="search"
				:label="t('absence', 'Search people')"
				trailingButtonIcon="close"
				:showTrailingButton="search !== ''"
				@update:modelValue="search = String($event)"
				@trailingButtonClick="search = ''">
				<template #icon>
					<Magnify :size="20" />
				</template>
			</NcTextField>
			<div class="people__head">
				<NcCheckboxRadioSwitch
					:modelValue="allShown"
					:indeterminate="someShown && !allShown"
					:disabled="shown.length === 0"
					@update:modelValue="toggleShown">
					{{ t('absence', '{selected} of {count} selected', { selected: selected.length, count: rows.length }) }}
				</NcCheckboxRadioSwitch>
				<NcButton v-if="selected.length" variant="tertiary" @click="selected = []">
					{{ t('absence', 'Clear') }}
				</NcButton>
			</div>
			<ul class="people__list">
				<li
					v-for="row in shown"
					:key="row.uid"
					class="people__row"
					:class="{ 'people__row--on': picked.has(row.uid) }">
					<NcCheckboxRadioSwitch :modelValue="picked.has(row.uid)" @update:modelValue="toggle(row.uid)">
						<span class="people__person">
							<NcAvatar
								:user="row.uid"
								:displayName="row.displayName"
								:size="32"
								disableMenu
								hideStatus />
							<span class="people__name">
								<span>{{ row.displayName }}</span>
								<span class="people__meta">{{ row.regionCode ? `${regionFlag(row.regionCode)} ${row.regionCode}` : t('absence', 'No region') }}</span>
							</span>
						</span>
					</NcCheckboxRadioSwitch>
					<span v-if="row.annual?.entitlement != null" class="people__days">
						{{ n('absence', '%n day', '%n days', row.annual.entitlement) }}
					</span>
				</li>
			</ul>
			<p v-if="shown.length === 0" class="people__empty">
				{{ t('absence', 'Nobody matches the search') }}
			</p>
		</template>

		<template v-else>
			<NcTextArea
				v-model="pasted"
				:label="t('absence', 'Names')"
				:helperText="t('absence', 'One name, e-mail address or user ID per line. Paste a column from a spreadsheet as it is.')"
				rows="7"
				resize="vertical" />
			<div class="people__match">
				<NcButton variant="primary" :disabled="lines.length === 0 || matching" @click="match">
					<template #icon>
						<AccountMultipleCheckOutline :size="20" />
					</template>
					{{ t('absence', 'Match employees') }}
				</NcButton>
				<span class="people__meta">{{ n('absence', '%n line', '%n lines', lines.length) }}</span>
			</div>

			<template v-if="matches.length">
				<div class="people__counts">
					<NcChip
						v-if="counts.exact"
						variant="success"
						noClose
						:text="n('absence', '%n exact', '%n exact', counts.exact)" />
					<NcChip
						v-if="counts.close"
						variant="primary"
						noClose
						:text="n('absence', '%n close match', '%n close matches', counts.close)" />
					<NcChip
						v-if="counts.ambiguous"
						variant="warning"
						noClose
						:text="n('absence', '%n to pick', '%n to pick', counts.ambiguous)" />
					<NcChip
						v-if="counts.missing"
						variant="error"
						noClose
						:text="n('absence', '%n not found', '%n not found', counts.missing)" />
				</div>
				<ul class="people__list people__results">
					<li
						v-for="item in matches"
						:key="item.line"
						class="people__result"
						:class="`people__result--${item.status}`">
						<span class="people__line" :title="item.line">{{ item.line }}</span>
						<span class="people__arrow">
							<span v-if="fit(item) !== null" class="people__score">{{ fit(item) }}</span>
							<ArrowRight :size="16" />
						</span>
						<span
							v-if="item.status === 'exact' || item.status === 'close'"
							class="people__found"
							:class="{ 'people__found--aside': picks[item.line] === '' }">
							<NcAvatar
								:user="item.candidates[0]!.uid"
								:displayName="item.candidates[0]!.displayName"
								:size="36"
								disableMenu
								hideStatus />
							<span class="people__name">
								<span class="people__ellipsis">{{ item.candidates[0]!.displayName }}</span>
								<span class="people__meta people__ellipsis">{{ describe(item.candidates[0]!.uid) }}</span>
							</span>
						</span>
						<span v-else-if="item.status === 'ambiguous'" class="people__picks">
							<button
								v-for="candidate in item.candidates"
								:key="candidate.uid"
								type="button"
								class="people__pick"
								:class="{ 'people__pick--on': picks[item.line] === candidate.uid }"
								:aria-pressed="picks[item.line] === candidate.uid"
								@click="pick(item.line, candidate.uid)">
								<NcAvatar
									:user="candidate.uid"
									:displayName="candidate.displayName"
									:size="20"
									disableMenu
									hideStatus />
								{{ candidate.displayName }}
							</button>
						</span>
						<span v-else class="people__missing">{{ t('absence', 'No employee matches') }}</span>
						<NcButton
							v-if="item.status === 'close' && picks[item.line] === ''"
							variant="tertiary"
							:aria-label="t('absence', 'Use {name} again', { name: item.candidates[0]!.displayName })"
							:title="t('absence', 'Use {name} again', { name: item.candidates[0]!.displayName })"
							@click="setAside(item.line, item.candidates[0]!.uid)">
							<template #icon>
								<Undo :size="20" />
							</template>
						</NcButton>
						<NcButton
							v-else-if="item.status === 'close'"
							variant="tertiary"
							:aria-label="t('absence', 'Not {name}', { name: item.candidates[0]!.displayName })"
							:title="t('absence', 'Not {name}', { name: item.candidates[0]!.displayName })"
							@click="setAside(item.line, item.candidates[0]!.uid)">
							<template #icon>
								<CloseIcon :size="20" />
							</template>
						</NcButton>
					</li>
				</ul>
			</template>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { EmployeeRow, NameMatch } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AccountMultipleCheckOutline from 'vue-material-design-icons/AccountMultipleCheckOutline.vue'
import ArrowRight from 'vue-material-design-icons/ArrowRight.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import FormatListChecks from 'vue-material-design-icons/FormatListChecks.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import TextBoxOutline from 'vue-material-design-icons/TextBoxOutline.vue'
import Undo from 'vue-material-design-icons/Undo.vue'
import api from '../services/api.ts'
import { matchedPeople, matchFit, pastedLines } from '../utils/batch.ts'
import { serverMessage } from '../utils/errors.ts'
import { regionFlag } from '../utils/regions.ts'

/** The uids picked */
const selected = defineModel<string[]>({ required: true })

const props = defineProps<{
	/** Every employee */
	rows: EmployeeRow[]
}>()

const mode = ref<'list' | 'paste'>('list')
const search = ref('')
const pasted = ref('')
const matching = ref(false)
const matches = ref<NameMatch[]>([])
const picks = ref<Record<string, string>>({})

const picked = computed(() => new Set(selected.value))
const shown = computed(() => {
	const q = search.value.trim().toLowerCase()
	return q ? props.rows.filter((row) => row.displayName.toLowerCase().includes(q) || row.uid.toLowerCase().includes(q)) : props.rows
})
const allShown = computed(() => shown.value.length > 0 && shown.value.every((row) => picked.value.has(row.uid)))
const someShown = computed(() => shown.value.some((row) => picked.value.has(row.uid)))
const lines = computed(() => pastedLines(pasted.value))
const counts = computed(() => ({
	exact: matches.value.filter((item) => item.status === 'exact').length,
	close: matches.value.filter((item) => item.status === 'close').length,
	ambiguous: matches.value.filter((item) => item.status === 'ambiguous').length,
	missing: matches.value.filter((item) => item.status === 'missing').length,
}))

const byUid = computed(() => new Map(props.rows.map((row) => [row.uid, row])))

/**
 * @param item a matched line
 * @return how well it fits, as a percentage, or null for a full fit or no fit
 */
function fit(item: NameMatch): string | null {
	const percent = matchFit(item)
	return percent === null ? null : t('absence', '{percent} %', { percent })
}

/**
 * @param uid an employee
 * @return their user ID and region, to tell people with the same name apart
 */
function describe(uid: string): string {
	const row = byUid.value.get(uid)
	return row?.regionCode ? `${uid} · ${regionFlag(row.regionCode)} ${row.regionCode}` : uid
}

/**
 * @param uid the person ticked or unticked
 */
function toggle(uid: string): void {
	selected.value = picked.value.has(uid) ? selected.value.filter((other) => other !== uid) : [...selected.value, uid]
}

/**
 * Ticks everyone the search shows, or unticks them when they all are.
 */
function toggleShown(): void {
	const uids = new Set(shown.value.map((row) => row.uid))
	selected.value = allShown.value
		? selected.value.filter((uid) => !uids.has(uid))
		: [...new Set([...selected.value, ...uids])]
}

/**
 * Finds who the pasted lines name, and picks the people found.
 */
async function match(): Promise<void> {
	matching.value = true
	try {
		matches.value = await api.matchEmployees(lines.value)
		picks.value = {}
		addMatched()
	} catch (error) {
		showError(serverMessage(error) || t('absence', 'Could not match the names'))
	} finally {
		matching.value = false
	}
}

/**
 * @param line a line that fits several people
 * @param uid the one it means
 */
function pick(line: string, uid: string): void {
	const before = picks.value[line]
	picks.value = { ...picks.value, [line]: uid }
	if (before !== undefined && before !== uid) {
		selected.value = selected.value.filter((other) => other !== before)
	}
	addMatched()
}

/**
 * Sets a close match aside, or uses it again.
 *
 * @param line the line of the close match
 * @param uid the person it found
 */
function setAside(line: string, uid: string): void {
	if (picks.value[line] === '') {
		picks.value = Object.fromEntries(Object.entries(picks.value).filter(([other]) => other !== line))
		addMatched()
		return
	}
	picks.value = { ...picks.value, [line]: '' }
	selected.value = selected.value.filter((other) => other !== uid)
}

/**
 * Adds the people the lines name to the selection.
 */
function addMatched(): void {
	selected.value = [...new Set([...selected.value, ...matchedPeople(matches.value, picks.value).map((person) => person.uid)])]
}
</script>

<style scoped lang="scss">
.people {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);

	&__head,
	&__match,
	&__counts {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__head {
		justify-content: space-between;
		border-bottom: 1px solid var(--color-border);
	}

	&__list {
		display: flex;
		flex-direction: column;
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__row {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
		padding-inline-end: calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-element);

		&--on {
			background-color: var(--color-primary-element-light);
		}
	}

	&__person {
		display: inline-flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		min-width: 0;
	}

	&__name {
		display: flex;
		flex-direction: column;
		line-height: 1.3;
	}

	&__meta,
	&__days,
	&__empty {
		color: var(--color-text-maxcontrast);
		font-weight: normal;
	}

	// One grid for all the rows: the arrows line up after the longest line
	&__results {
		display: grid;
		grid-template-columns: minmax(0, max-content) max-content minmax(0, 1fr) var(--default-clickable-area);
	}

	// Every result row is as tall as two small chips, so the list keeps its rhythm
	&__result {
		display: grid;
		grid-column: 1 / -1;
		grid-template-columns: subgrid;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		height: calc(var(--default-grid-baseline) * 16);
		padding: 0 calc(var(--default-grid-baseline) * 2);
		border-bottom: 1px solid var(--color-border);

		&--ambiguous {
			background: var(--color-warning-light, transparent);
		}

		&--missing {
			background: var(--color-error-light, transparent);
		}
	}

	&__line {
		overflow: hidden;
		font-family: var(--font-face-monospace, monospace);
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	// A percentage, when there is one, reads on the arrow
	&__arrow {
		display: flex;
		align-items: center;
		justify-content: flex-end;
		gap: 2px;
		padding-inline: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
		line-height: 1;
	}

	&__score {
		white-space: nowrap;
		font-size: var(--font-size-small, 13px);
		color: var(--color-primary-element);
		font-variant-numeric: tabular-nums;
	}

	&__found {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		min-width: 0;

		.people__name {
			min-width: 0;
		}

		.people__ellipsis {
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}

		&--aside {
			opacity: .5;
			text-decoration: line-through;
		}
	}

	&__picks {
		display: grid;
		grid-auto-flow: column;
		grid-template-rows: repeat(2, 1fr);
		align-self: stretch;
		align-items: center;
		justify-content: start;
		column-gap: calc(var(--default-grid-baseline) * 2);
	}

	&__pick {
		display: inline-flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 1.5);
		box-sizing: border-box;
		height: 26px;
		min-height: 0;
		margin: 0;
		padding: 0 calc(var(--default-grid-baseline) * 3) 0 calc(var(--default-grid-baseline) / 2);
		border: 1px solid var(--color-border-maxcontrast);
		border-radius: var(--border-radius-pill);
		background: var(--color-main-background);
		color: var(--color-main-text);
		font-weight: normal;
		white-space: nowrap;
		cursor: pointer;

		&:hover {
			background: var(--color-background-hover);
		}

		&--on,
		&--on:hover {
			border-color: var(--color-primary-element);
			background: var(--color-primary-element);
			color: var(--color-primary-element-text);
		}
	}

	&__missing {
		color: var(--color-error-text);
	}
}
</style>
