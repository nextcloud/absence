/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow, CarryOverRuleValues } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { formatDate } from './dates.ts'
import { formatNumber, locale } from './locale.ts'

/**
 * The line that tells whose balance this is that carried-over days are about
 * to expire (§6.2), or '' when the row has nothing to lose.
 *
 * @param row the balance row
 */
export function carryOverExpiryNotice(row: Pick<BalanceRow, 'carryOverExpiring' | 'carryOverExpiryDate'>): string {
	if (!(row.carryOverExpiring > 0) || !row.carryOverExpiryDate) {
		return ''
	}
	return n(
		'absence',
		'{count} carried-over day expires on {date}',
		'{count} carried-over days expire on {date}',
		// half a day is still one day to the plural rules, 1.5 are several
		Math.ceil(row.carryOverExpiring),
		{ count: formatNumber(row.carryOverExpiring), date: formatDate(row.carryOverExpiryDate) },
	)
}

/**
 * A carry-over expiry day as the account locale writes it, like "31 March".
 *
 * @param expiry 'MM-DD'
 */
export function formatMonthDay(expiry: string): string {
	const [month, day] = expiry.split('-').map(Number)
	// a leap year, so 02-29 is a day
	return new Date(2000, (month ?? 1) - 1, day ?? 1).toLocaleDateString(locale(), { month: 'long', day: 'numeric' })
}

/**
 * The days an expiry day can take in a month: 29 in February, which the
 * server moves to the 28th outside leap years (§6.2).
 *
 * @param month 1 for January
 */
export function expiryDaysIn(month: number): number {
	// a leap year
	return new Date(2000, month, 0).getDate()
}

/**
 * The month and day of an expiry day, or null for none.
 *
 * @param expiry 'MM-DD', or '' for never
 */
export function parseMonthDay(expiry: string): { month: number, day: number } | null {
	const match = /^(\d{2})-(\d{2})$/.exec(expiry)
	const month = Number(match?.[1])
	const day = Number(match?.[2])
	return month >= 1 && month <= 12 && day >= 1 && day <= expiryDaysIn(month) ? { month, day } : null
}

/**
 * An expiry day as the API takes it. A day the month does not have, or none,
 * becomes the month's last.
 *
 * @param month 1 for January, null for never
 * @param day the day of the month
 * @return 'MM-DD', or '' for never
 */
export function toMonthDay(month: number | null, day: number | null): string {
	if (month === null) {
		return ''
	}
	const last = expiryDaysIn(month)
	return `${String(month).padStart(2, '0')}-${String(Math.min(day ?? last, last)).padStart(2, '0')}`
}

/**
 * A carry-over rule (§6.2) in words, like "Up to 5 days, expiring on 31 March".
 *
 * @param rule the company setting or a person's own rule
 */
export function describeCarryOverRule(rule: CarryOverRuleValues): string {
	if (rule.policy === 'none') {
		return t('absence', 'No carry-over')
	}
	const date = rule.expiry ? formatMonthDay(rule.expiry) : ''
	if (rule.policy === 'unlimited') {
		return date
			? t('absence', 'All remaining days, expiring on {date}', { date })
			: t('absence', 'All remaining days, kept all year')
	}
	const cap = rule.cap ?? 0
	return date
		? n('absence', 'Up to {days} day, expiring on {date}', 'Up to {days} days, expiring on {date}', cap, { days: formatNumber(cap), date })
		: n('absence', 'Up to {days} day, kept all year', 'Up to {days} days, kept all year', cap, { days: formatNumber(cap) })
}
