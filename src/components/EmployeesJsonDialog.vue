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

			<EmployeesPlanTable v-else :plan="plan" />
		</div>

		<template #actions>
			<template v-if="!plan">
				<NcButton
					class="json__download"
					variant="tertiary"
					:disabled="loading"
					@click="download">
					<template #icon>
						<NcIconSvgWrapper :svg="downloadIcon" :size="20" />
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
import type { EmployeeJsonProblem } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref, useTemplateRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import EmployeesPlanTable from './EmployeesPlanTable.vue'
import SkeletonList from './SkeletonList.vue'
import { useEmployeesPlan } from '../composables/useEmployeesPlan.ts'
import { download as downloadIcon } from '../icons/materialSymbols.ts'
import api from '../services/api.ts'
import { serverMessage } from '../utils/errors.ts'

const emit = defineEmits<{
	close: []
	saved: []
}>()

const loading = ref(true)
const json = ref('')
const count = ref(0)
const { plan, errors, busy, review, apply } = useEmployeesPlan(
	(dryRun, fingerprint) => api.importEmployeesJson(json.value, dryRun, fingerprint),
	() => emit('saved'),
)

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
}
</style>
