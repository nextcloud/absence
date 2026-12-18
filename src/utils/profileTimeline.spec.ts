/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { TimelineEntry } from '../types/index.ts'

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	t: (_app: string, text: string) => text,
	n: (_app: string, singular: string, plural: string, count: number) => (count === 1 ? singular : plural),
}))

const { timelineByMonth, timelineTypeOptions } = await import('./profileTimeline.ts')

const base = { actor: 'hr', actorName: 'Robin HR' }
const adjustment = (createdAt: string): TimelineEntry => ({ ...base, kind: 'vacation', createdAt, year: 2026, typeId: 1, typeLabel: 'Vacation', figure: 'manual_adjustment', oldValue: 0, newValue: 2, note: null })
const approved = (createdAt: string): TimelineEntry => ({ ...base, kind: 'request', createdAt, requestId: 7, eventType: 'request_approved', typeLabel: 'Vacation', startDate: '2026-08-03', endDate: '2026-08-14', detail: null })
const region = (createdAt: string): TimelineEntry => ({ ...base, kind: 'profile', createdAt, change: { field: 'region', actor: 'hr', actorName: 'Robin HR', createdAt, before: 'DE', after: 'DE-BY' } })

const entries = [adjustment('2026-12-02T09:00:00+00:00'), approved('2026-12-01T09:00:00+00:00'), adjustment('2026-11-20T09:00:00+00:00'), region('2026-03-05T09:00:00+00:00')]

describe('timelineTypeOptions', () => {
	it('offers each kind of event there is once, with its count, by label', () => {
		expect(timelineTypeOptions(entries).map(({ id, count }) => [id, count])).toEqual([
			['manual_adjustment', 2],
			['request_approved', 1],
			['region', 1],
		])
	})
})

describe('timelineByMonth', () => {
	it('groups the entries by the month they happened in, keeping their order', () => {
		const months = timelineByMonth(entries, [])
		expect(months.map((month) => [month.key, month.label, month.entries.length])).toEqual([
			['2026-12', 'December 2026', 2],
			['2026-11', 'November 2026', 1],
			['2026-03', 'March 2026', 1],
		])
	})

	it('keeps only the chosen kinds, and drops the months left empty', () => {
		const months = timelineByMonth(entries, ['manual_adjustment'])
		expect(months.map((month) => [month.key, month.entries.length])).toEqual([['2026-12', 1], ['2026-11', 1]])
	})
})
