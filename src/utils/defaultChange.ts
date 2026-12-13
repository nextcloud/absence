/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { DefaultPreviewRow } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { formatDate } from './dates.ts'
import { formatNumber } from './locale.ts'

const FULL_WEEK = 5

/**
 * What a person's contract looks like in the year: "Full time" or the days a
 * week they work, and the start or end of the contract when it falls in it.
 *
 * @param row the person
 * @param year the year the new default counts from
 */
export function describeContract(row: Pick<DefaultPreviewRow, 'daysPerWeek' | 'start' | 'end'>, year: number): string {
	const parts = [row.daysPerWeek >= FULL_WEEK
		? t('absence', 'Full time')
		: n('absence', '{count} day a week', '{count} days a week', row.daysPerWeek, { count: formatNumber(row.daysPerWeek) })]
	const inYear = (iso: string | null): iso is string => iso !== null && iso.startsWith(`${year}-`)
	if (inYear(row.start)) {
		parts.push(t('absence', 'joins {date}', { date: formatDate(row.start) }))
	}
	if (inYear(row.end)) {
		parts.push(t('absence', 'contract ends {date}', { date: formatDate(row.end) }))
	}
	return parts.join(', ')
}

/**
 * The people a new default changes as the dialog lists them: the ones on the
 * old default first, then the ones whose days were set by hand.
 *
 * @param rows the preview's rows
 */
export function splitByHand(rows: DefaultPreviewRow[]): { onDefault: DefaultPreviewRow[], byHand: DefaultPreviewRow[] } {
	return {
		onDefault: rows.filter((row) => !row.setByHand),
		byHand: rows.filter((row) => row.setByHand),
	}
}
