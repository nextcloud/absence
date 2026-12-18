/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { CarryOverOverride, ProfileChange, ProfileEntitlementFigure } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { describeCarryOverRule } from './carryOver.ts'
import { formatDate } from './dates.ts'
import { formatNumber } from './locale.ts'
import { namesOrNobody } from './people.ts'
import { dayNames, inWeekOrder } from './weekdays.ts'

/**
 * The short names of a working pattern's days
 *
 * @param weekdays ISO weekdays, Mon=1
 */
export function weekdayNames(weekdays: number[]): string {
	const names = dayNames()
	return inWeekOrder(weekdays).map((day) => names[day - 1]).join(', ')
}

/**
 * The figure of someone's vacation days a change moved, in words
 *
 * @param figure the base days, the carry-over or the adjustment
 */
export function figureLabel(figure: ProfileEntitlementFigure['figure']): string {
	return {
		base_days: t('absence', 'Base days'),
		carry_over_days: t('absence', 'Carry-over'),
		manual_adjustment: t('absence', 'Adjustment'),
	}[figure]
}

/**
 * One change of someone's contract, carry-over rule, region code, manager or
 * vacation days, in words
 *
 * @param change the change
 */
export function describeProfileChange(change: ProfileChange): string {
	if (change.field === 'manager') {
		return t('absence', 'Manager {before} → {after}', { before: namesOrNobody(change.before), after: namesOrNobody(change.after) }, undefined, { escape: false, sanitize: false })
	}
	if (change.field === 'carryover') {
		const rule = (value: CarryOverOverride | null) => (value ? describeCarryOverRule(value) : t('absence', 'company setting'))
		return t('absence', 'Carry-over: {before} → {after}', { before: rule(change.before), after: rule(change.after) })
	}
	if (change.field === 'region') {
		return t('absence', 'Region code {before} → {after}', { before: change.before || t('absence', 'none'), after: change.after || t('absence', 'none') })
	}
	if (change.field === 'entitlement') {
		const vars = {
			figure: figureLabel(change.after.figure),
			type: change.after.typeLabel || t('absence', 'Leave'),
			year: change.after.year,
			before: formatNumber(change.before.days),
			after: formatNumber(change.after.days),
		}
		return n('absence', '{type} {year}, {figure}: {before} → {after} day', '{type} {year}, {figure}: {before} → {after} days', change.after.days, vars, { escape: false, sanitize: false })
	}
	const latest = change.after.periods.at(-1)
	if (!latest) {
		return t('absence', 'Contract changed')
	}
	const days = weekdayNames(latest.weekdays)
	const date = formatDate(latest.from)
	return latest.percent === null
		? t('absence', 'Contract: {days} from {date}', { days, date })
		: t('absence', 'Contract: {days}, {percent}% from {date}', { days, percent: latest.percent, date })
}
