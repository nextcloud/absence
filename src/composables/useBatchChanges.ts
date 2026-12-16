/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { EmployeeRow } from '../types/index.ts'
import type { BatchForm } from '../utils/batch.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, reactive, ref, shallowRef } from 'vue'
import api from '../services/api.ts'
import { batchChanges } from '../utils/batch.ts'
import { serverMessage } from '../utils/errors.ts'

/**
 * The batch changes page (§6.5a): every employee, the people picked among
 * them and the change cards.
 */
export function useBatchChanges() {
	const year = new Date().getFullYear()
	const loading = ref(true)
	const rows = shallowRef<EmployeeRow[]>([])
	const selected = ref<string[]>([])
	const form = reactive<BatchForm>({
		allowance: { on: false, year, days: '' },
		adjustment: { on: true, year, days: '', note: '', proRata: true },
		region: { on: false, code: '' },
		carryOver: { on: false, policy: 'company', cap: '', expiry: '' },
	})

	const changes = computed(() => batchChanges(form))
	const changeCount = computed(() => [form.allowance, form.adjustment, form.region, form.carryOver].filter((card) => card.on).length)
	const ready = computed(() => selected.value.length > 0 && changes.value !== null)

	/**
	 * Loads every employee, for the checklist.
	 */
	async function load(): Promise<void> {
		loading.value = true
		try {
			rows.value = (await api.listEmployees(year)).rows.filter((row) => !row.disabled)
		} catch (error) {
			showError(serverMessage(error) || t('absence', 'Could not load the employees'))
		} finally {
			loading.value = false
		}
	}

	return { year, loading, rows, selected, form, changes, changeCount, ready, load }
}
