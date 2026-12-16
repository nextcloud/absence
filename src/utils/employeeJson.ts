/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { CarryOverRuleValues, ContractPeriod, EmployeeJsonFieldChange } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { describeCarryOverRule } from './carryOver.ts'
import { contractDiff, describePeriod } from './contract.ts'
import { formatDate } from './dates.ts'
import { regionFlag } from './regions.ts'

/**
 * The two sides of a changed field, as lines of text.
 *
 * @param change a changed field
 */
export function describeJsonChange(change: EmployeeJsonFieldChange): { now: string[], after: string[] } {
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
 * The name of a changed field, with its year for days.
 *
 * @param change a changed field
 */
export function jsonChangeLabel(change: EmployeeJsonFieldChange): string {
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
