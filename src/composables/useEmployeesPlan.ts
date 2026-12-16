/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { EmployeeJsonProblem, EmployeesJsonPlan } from '../types/index.ts'

import { isAxiosError } from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { ref } from 'vue'
import { serverMessage } from '../utils/errors.ts'

/**
 * Reviewing changes to employees and applying them with the review's
 * fingerprint (§6.5, §6.5a), for the employees JSON import and the batch
 * changes alike.
 *
 * @param send asks the server: with dryRun what would change, else makes the changes
 * @param onSaved after the changes were made
 */
export function useEmployeesPlan(send: (dryRun: boolean, fingerprint?: string) => Promise<EmployeesJsonPlan>, onSaved: () => void) {
	const plan = ref<EmployeesJsonPlan | null>(null)
	const errors = ref<EmployeeJsonProblem[]>([])
	const busy = ref(false)

	/**
	 * Asks what would change. The plan stays empty while something is wrong.
	 *
	 * @return whether the server answered
	 */
	async function review(): Promise<boolean> {
		busy.value = true
		try {
			const checked = await send(true)
			errors.value = checked.errors
			plan.value = checked.errors.length ? null : checked
			return true
		} catch (error) {
			showError(serverMessage(error) || t('absence', 'Could not review the changes'))
			return false
		} finally {
			busy.value = false
		}
	}

	/**
	 * Makes the reviewed changes. A 409 means someone changed one of these
	 * employees since the review: review again, so the table shows what
	 * applying does now.
	 */
	async function apply(): Promise<void> {
		if (!plan.value?.fingerprint) {
			return
		}
		busy.value = true
		try {
			const result = await send(false, plan.value.fingerprint)
			showSuccess(n('absence', '{count} employee updated', '{count} employees updated', result.changes.length, { count: result.changes.length }))
			onSaved()
		} catch (error) {
			showError(serverMessage(error) || t('absence', 'Could not save the changes'))
			if (isAxiosError(error) && error.response?.status === 409) {
				await review()
			}
		} finally {
			busy.value = false
		}
	}

	return { plan, errors, busy, review, apply }
}
