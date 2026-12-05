<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcModal
		:name="t('absence', 'Import public holidays')"
		size="large"
		@close="$emit('close')">
		<div class="holidays__form">
			<h3>{{ t('absence', 'Import public holidays') }}</h3>
			<p>{{ t('absence', 'Paste a JSON list. Days already in the list are skipped, and nothing is imported while an entry is invalid.') }}</p>
			<NcTextArea
				v-model="json"
				class="holidays__json"
				:label="t('absence', 'Public holidays as JSON')"
				:placeholder="example"
				resize="vertical"
				rows="12"
				@update:modelValue="plan = null" />
			<p v-if="importError" class="holidays__error">
				{{ importError }}
			</p>
			<template v-if="plan">
				<p>
					<strong>{{ n('absence', '{count} new public holiday', '{count} new public holidays', plan.new.length, { count: plan.new.length }) }}</strong>
					{{ n('absence', '· {count} already there', '· {count} already there', plan.existing, { count: plan.existing }) }}
				</p>
				<ul class="holidays__preview">
					<li v-for="entry in plan.new.slice(0, 10)" :key="entry.region + entry.date">
						{{ formatDate(entry.date) }} · {{ regionLabel(entry.region) }} · {{ entry.label }}
					</li>
					<li v-if="plan.new.length > 10">
						{{ n('absence', 'and {count} more', 'and {count} more', plan.new.length - 10, { count: plan.new.length - 10 }) }}
					</li>
				</ul>
			</template>
			<div class="holidays__buttons">
				<NcButton variant="tertiary" @click="$emit('close')">
					{{ t('absence', 'Cancel') }}
				</NcButton>
				<NcButton
					v-if="!plan"
					variant="primary"
					:disabled="saving || !json.trim()"
					@click="check">
					{{ t('absence', 'Check') }}
				</NcButton>
				<NcButton
					v-else
					variant="primary"
					:disabled="saving || !plan.new.length"
					@click="runImport">
					{{ n('absence', 'Import {count} public holiday', 'Import {count} public holidays', plan.new.length, { count: plan.new.length }) }}
				</NcButton>
			</div>
		</div>
	</NcModal>
</template>

<script setup lang="ts">
import type { HolidayImportResult } from '../types/index.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import api from '../services/api.ts'
import { formatDate } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { EVERYWHERE, regionLabel } from '../utils/regions.ts'

/** The pasted list, kept by the page while the dialog is closed */
const json = defineModel<string>('json', { required: true })

const emit = defineEmits<{
	close: []
	imported: []
}>()

const currentYear = new Date().getFullYear()
const saving = ref(false)
const plan = ref<HolidayImportResult | null>(null)
const importError = ref('')
const example = JSON.stringify([
	{ date: `${currentYear + 1}-01-01`, region: 'DE', label: t('absence', 'New Year\'s Day') },
	{ date: `${currentYear + 1}-12-24`, region: EVERYWHERE, label: t('absence', 'Company day off'), recurring: true },
], null, 2)

/**
 * Asks the server what importing the pasted list would add.
 */
async function check(): Promise<void> {
	saving.value = true
	importError.value = ''
	try {
		plan.value = await api.importHolidays(json.value, true)
	} catch (e) {
		importError.value = serverMessage(e) || t('absence', 'Could not read the list')
	} finally {
		saving.value = false
	}
}

/**
 * Imports the pasted list.
 */
async function runImport(): Promise<void> {
	saving.value = true
	try {
		const result = await api.importHolidays(json.value, false)
		showSuccess(n('absence', '{count} public holiday imported', '{count} public holidays imported', result.new.length, { count: result.new.length }))
		emit('imported')
	} catch (e) {
		importError.value = serverMessage(e) || t('absence', 'Could not import the list')
	} finally {
		saving.value = false
	}
}
</script>

<style scoped lang="scss">
.holidays {
	&__form {
		display: flex;
		flex-direction: column;
		gap: calc(2 * var(--default-grid-baseline));
		padding: calc(4 * var(--default-grid-baseline));
	}

	&__json :deep(textarea) {
		font-family: var(--font-face-monospace, monospace);
	}

	&__error {
		white-space: pre-line;
		color: var(--color-error-text);
	}

	&__preview {
		margin: 0;
		padding-inline-start: calc(4 * var(--default-grid-baseline));
		list-style: disc;
	}

	&__buttons {
		display: flex;
		justify-content: flex-end;
		gap: var(--default-grid-baseline);
	}
}
</style>
