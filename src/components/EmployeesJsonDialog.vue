<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR edits everybody's region code, dates and contract as one JSON list (§6.5):
  - edit or paste, review what changes, apply all of it or nothing.
-->
<template>
	<NcDialog
		:name="name"
		size="large"
		@update:open="(open) => !open && $emit('close')">
		<div class="json">
			<template v-if="!plan">
				<NcNoteCard v-if="errors.length" type="error">
					<p>
						<strong>{{ t('absence', 'Nothing was saved.') }}</strong>
						{{ n('absence', 'Fix this entry and review again.', 'Fix these {count} entries and review again.', errors.length, { count: errors.length }) }}
					</p>
					<ul class="json__errors">
						<li v-for="(error, index) in errors" :key="index">
							{{ where(error) }}{{ error.message }}
						</li>
					</ul>
				</NcNoteCard>
				<p v-else class="json__hint">
					{{ n('absence', 'The current data of the {count} employee. Edit it or paste a whole list, then review. "name" is ignored, it is there to read the list. "vacation" sets the vacation days of the years it lists, "adjustment" the days added or taken off, with a "note" saying why, "carryOver" a carry-over rule of their own (null for the company setting).', 'The current data of the {count} employees. Edit it or paste a whole list, then review. "name" is ignored, it is there to read the list. "vacation" sets the vacation days of the years it lists, "adjustment" the days added or taken off, with a "note" saying why, "carryOver" a carry-over rule of their own (null for the company setting).', count, { count }) }}
				</p>
				<SkeletonList v-if="loading" :rows="6" />
				<div v-else class="json__editor">
					<ol ref="gutter" class="json__gutter" aria-hidden="true">
						<li v-for="line in lineCount" :key="line" :class="{ 'json__gutter--error': errorLines.has(line) }">
							{{ line }}
						</li>
					</ol>
					<textarea
						ref="editor"
						v-model="json"
						class="json__text"
						spellcheck="false"
						:aria-label="t('absence', 'Employees as JSON')"
						@scroll="syncGutter" />
				</div>
			</template>

			<template v-else>
				<p class="json__hint">
					{{ n('absence', '{count} employee stays the same.', '{count} employees stay the same.', plan.unchanged, { count: plan.unchanged }) }}
				</p>
				<div v-if="plan.changes.length" class="json__table">
					<table>
						<thead>
							<tr>
								<th>{{ t('absence', 'Employee') }}</th>
								<th>{{ t('absence', 'Account') }}</th>
								<th>{{ t('absence', 'Field') }}</th>
								<th>{{ t('absence', 'Now') }}</th>
								<th>{{ t('absence', 'After') }}</th>
							</tr>
						</thead>
						<tbody>
							<template v-for="change in plan.changes" :key="change.user">
								<tr v-for="(field, index) in change.fields" :key="change.user + field.field">
									<td>{{ index === 0 ? change.name : '' }}</td>
									<td>{{ index === 0 ? change.user : '' }}</td>
									<td>{{ fieldLabel(field) }}</td>
									<td class="json__now">
										<span v-for="(line, i) in describe(field).now" :key="i" class="json__line">{{ line }}</span>
									</td>
									<td class="json__after">
										<span v-for="(line, i) in describe(field).after" :key="i" class="json__line">{{ line }}</span>
									</td>
								</tr>
							</template>
						</tbody>
					</table>
				</div>
			</template>
		</div>

		<template #actions>
			<template v-if="!plan">
				<NcButton
					class="json__download"
					variant="tertiary"
					:disabled="loading"
					@click="download">
					<template #icon>
						<DownloadOutline :size="20" />
					</template>
					{{ t('absence', 'Download') }}
				</NcButton>
				<NcButton @click="$emit('close')">
					{{ t('absence', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" :disabled="loading || busy || !json.trim()" @click="review">
					{{ t('absence', 'Review changes') }}
				</NcButton>
			</template>
			<template v-else>
				<NcButton @click="plan = null">
					{{ t('absence', 'Back to editing') }}
				</NcButton>
				<NcButton variant="primary" :disabled="busy || !plan.changes.length" @click="apply">
					{{ n('absence', 'Apply {count} change', 'Apply {count} changes', plan.changes.length, { count: plan.changes.length }) }}
				</NcButton>
			</template>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { CarryOverRuleValues, ContractPeriod, EmployeeJsonFieldChange, EmployeeJsonProblem, EmployeesJsonPlan } from '../types/index.ts'

import { isAxiosError } from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref, useTemplateRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import DownloadOutline from 'vue-material-design-icons/DownloadOutline.vue'
import SkeletonList from './SkeletonList.vue'
import api from '../services/api.ts'
import { describeCarryOverRule } from '../utils/carryOver.ts'
import { contractDiff, describePeriod } from '../utils/contract.ts'
import { formatDate } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { regionFlag } from '../utils/regions.ts'

const emit = defineEmits<{
	close: []
	saved: []
}>()

const loading = ref(true)
const busy = ref(false)
const json = ref('')
const count = ref(0)
const plan = ref<EmployeesJsonPlan | null>(null)
const errors = ref<EmployeeJsonProblem[]>([])

const gutter = useTemplateRef<HTMLOListElement>('gutter')
const editor = useTemplateRef<HTMLTextAreaElement>('editor')

const lineCount = computed(() => json.value.split('\n').length)

const errorLines = computed(() => new Set(errors.value.map((error) => error.line).filter((line) => line !== null)))

// The review gets its own heading, with the number of changes
const name = computed(() => {
	if (!plan.value) {
		return t('absence', 'Edit employees as JSON')
	}
	const changes = plan.value.changes.length
	return changes
		? n('absence', 'Review {count} change', 'Review {count} changes', changes, { count: changes })
		: t('absence', 'Nothing changes')
})

onMounted(async () => {
	try {
		const exported = await api.exportEmployeesJson()
		json.value = exported.json
		count.value = exported.count
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not load the employees'))
	} finally {
		loading.value = false
	}
	// The dialog focuses the editor, and the browser scrolls to where the caret is: keep it on the first line
	await nextTick()
	editor.value?.setSelectionRange(0, 0)
})

/**
 * @param error a problem with the list
 * @return where it is, as the start of its line of text
 */
function where(error: EmployeeJsonProblem): string {
	if (error.line !== null) {
		return t('absence', 'Line {line}: ', { line: error.line })
	}
	return error.entry !== null ? t('absence', 'Entry {entry}: ', { entry: error.entry }) : ''
}

/**
 * @param change a changed field
 */
function fieldLabel(change: EmployeeJsonFieldChange): string {
	if (change.field === 'vacation') {
		return t('absence', 'Vacation days {year}', { year: change.year })
	}
	if (change.field === 'adjustment') {
		return t('absence', 'Adjustment {year}', { year: change.year })
	}
	const labels: Record<string, string> = {
		region: t('absence', 'Region'),
		start: t('absence', 'Start'),
		end: t('absence', 'End'),
		contract: t('absence', 'Contract'),
		carryOver: t('absence', 'Carry-over'),
	}
	return labels[change.field] ?? change.field
}

/**
 * The two sides of a changed field, as lines of text.
 *
 * @param change a changed field
 */
function describe(change: EmployeeJsonFieldChange): { now: string[], after: string[] } {
	const none = t('absence', 'none')
	if (change.field === 'vacation') {
		const now = change.stored ? String(change.before) : t('absence', '{days} by default, not stored', { days: change.before })
		return { now: [now], after: [String(change.after)] }
	}
	if (change.field === 'adjustment') {
		const signed = (days: number) => (days > 0 ? `+${days}` : String(days))
		return { now: [signed(change.before)], after: [signed(change.after), change.note] }
	}
	if (change.field === 'carryOver') {
		const rule = (value: CarryOverRuleValues | null) => (value ? describeCarryOverRule(value) : t('absence', 'company setting'))
		return { now: [rule(change.before)], after: [rule(change.after)] }
	}
	if (change.field === 'region') {
		const code = (value: string | null) => (value ? `${regionFlag(value)} ${value}` : none)
		return { now: [code(change.before)], after: [code(change.after)] }
	}
	if (change.field !== 'contract') {
		return { now: [change.before ? formatDate(change.before) : none], after: [change.after ? formatDate(change.after) : none] }
	}
	const { removed, added, kept } = contractDiff(change.before, change.after)
	const from = (period: ContractPeriod) => t('absence', '{pattern} from {date}', { pattern: describePeriod(period), date: formatDate(period.from) })
	const since = (period: ContractPeriod) => t('absence', '{pattern} since {date}', { pattern: describePeriod(period), date: formatDate(period.from) })
	return {
		now: removed.length ? removed.map(from) : (kept.length ? kept.map(since) : [none]),
		after: added.length ? added.map(from) : [t('absence', 'removed')],
	}
}

/**
 * Keeps the line numbers beside their lines.
 *
 * @param event the scroll of the text
 */
function syncGutter(event: Event) {
	if (gutter.value && event.target instanceof HTMLTextAreaElement) {
		gutter.value.scrollTop = event.target.scrollTop
	}
}

/**
 * Saves the text as it stands as employees.json.
 */
function download() {
	const link = document.createElement('a')
	link.href = URL.createObjectURL(new Blob([json.value], { type: 'application/json' }))
	link.download = 'employees.json'
	link.click()
	URL.revokeObjectURL(link.href)
}

/**
 * Asks the server what the list would change, or what is wrong with it.
 */
async function review() {
	busy.value = true
	try {
		const checked = await api.importEmployeesJson(json.value, true)
		errors.value = checked.errors
		plan.value = checked.errors.length ? null : checked
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not check the list'))
	} finally {
		busy.value = false
	}
}

/**
 * Saves the reviewed list. A 409 means someone changed the data since the
 * review: review again, so the table shows what the list changes now.
 */
async function apply() {
	if (!plan.value?.fingerprint) {
		return
	}
	busy.value = true
	try {
		const result = await api.importEmployeesJson(json.value, false, plan.value.fingerprint)
		showSuccess(n('absence', '{count} employee updated', '{count} employees updated', result.changes.length, { count: result.changes.length }))
		emit('saved')
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not save the list'))
		if (isAxiosError(e) && e.response?.status === 409) {
			await review()
		}
	} finally {
		busy.value = false
	}
}
</script>

<style scoped lang="scss">
.json {
	display: flex;
	flex-direction: column;
	gap: 12px;

	// Apart from Cancel and Review, at the start of the actions
	&__download {
		margin-inline-end: auto;
	}

	&__hint {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__errors {
		margin: 4px 0 0;
		padding: 0;
		list-style: none;
	}

	// The gutter and the text share font and line height, so the numbers stay
	// beside their lines.
	&__editor {
		--json-line: 1.5em;
		display: flex;
		height: 50vh;
		min-height: 240px;
		border: 2px solid var(--color-border-maxcontrast);
		border-radius: var(--border-radius-element);
		background: var(--color-background-hover);
		font-family: var(--font-face-monospace, monospace);
		font-size: var(--font-size-small);
		overflow: hidden;
	}

	&__gutter {
		flex: 0 0 auto;
		margin: 0;
		padding: 8px 8px 8px 12px;
		list-style: none;
		overflow: hidden;
		text-align: end;
		color: var(--color-text-maxcontrast);
		user-select: none;

		li {
			height: var(--json-line);
			line-height: var(--json-line);
		}

		&--error {
			color: var(--color-error-text);
			font-weight: 600;
		}
	}

	&__text {
		flex: 1 1 auto;
		height: 100%;
		margin: 0;
		padding: 8px;
		border: none;
		border-radius: 0;
		background: transparent;
		color: var(--color-main-text);
		font: inherit;
		line-height: var(--json-line);
		white-space: pre;
		overflow: auto;
		resize: none;
		tab-size: 4;

		&:focus,
		&:focus-visible {
			box-shadow: none;
			outline: none;
		}
	}

	&__editor:focus-within {
		border-color: var(--color-main-text);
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
			font-size: var(--font-size-small);
			font-weight: 600;
			color: var(--color-text-maxcontrast);
		}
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
