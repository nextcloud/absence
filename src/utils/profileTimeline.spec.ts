/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { TimelineEntry } from '../types/index.ts'

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	getLanguage: () => 'en',
	t: (_app: string, text: string, vars: Record<string, string> = {}) => text.replace(/{(\w+)}/g, (_, key: string) => vars[key] ?? key),
	n: (_app: string, singular: string, plural: string, count: number, vars: Record<string, string> = {}) => (count === 1 ? singular : plural).replace(/{(\w+)}/g, (_, key: string) => vars[key] ?? key),
}))

const { timelineByMonth, timelineCategory, timelineRail, timelineSentence } = await import('./profileTimeline.ts')

const base = { actor: 'hr', actorName: 'Robin HR' }
const adjustment = (createdAt: string): TimelineEntry => ({ ...base, kind: 'vacation', createdAt, year: 2026, typeId: 1, typeLabel: 'Vacation', figure: 'manual_adjustment', oldValue: -12, newValue: -11, note: null })
const request = (createdAt: string, sickness = false): TimelineEntry => ({ ...base, kind: 'request', createdAt, requestId: 7, eventType: 'request_approved', typeLabel: sickness ? 'Sick leave' : 'Vacation', sickness, startDate: '2026-08-03', endDate: '2026-08-03', detail: null })
const contract = { start: '2026-01-01', end: null, periods: [] }
function profile(createdAt: string, field: 'region' | 'contract'): TimelineEntry {
	return {
		...base,
		kind: 'profile',
		createdAt,
		change: field === 'region'
			? { field, actor: 'hr', actorName: 'Robin HR', createdAt, before: 'DE', after: 'DE-BY' }
			: { field, actor: 'hr', actorName: 'Robin HR', createdAt, before: contract, after: contract },
	}
}

const entries = [adjustment('2026-12-02T09:00:00+00:00'), request('2026-12-01T09:00:00+00:00'), request('2026-11-20T09:00:00+00:00', true), profile('2026-03-05T09:00:00+00:00', 'contract')]

describe('timelineCategory', () => {
	it('files each entry under the filter HR think of it by', () => {
		expect([...entries, profile('2026-03-01T09:00:00+00:00', 'region')].map(timelineCategory)).toEqual(['days', 'absences', 'sickness', 'contract', 'profile'])
	})
})

describe('timelineSentence', () => {
	it('says an adjustment with its year and both totals', () => {
		expect(timelineSentence(adjustment('2026-12-02T09:00:00+00:00'))).toBe('Adjusted 2026 from -12 to -11 days')
	})
})

describe('timelineByMonth', () => {
	it('groups the entries by the month they happened in, keeping their order', () => {
		const months = timelineByMonth(entries, null)
		expect(months.map((month) => [month.key, month.label, month.entries.length])).toEqual([
			['2026-12', 'December 2026', 2],
			['2026-11', 'November 2026', 1],
			['2026-03', 'March 2026', 1],
		])
	})

	it('keeps only the chosen category, and drops the months left empty', () => {
		const months = timelineByMonth(entries, 'sickness')
		expect(months.map((month) => [month.key, month.entries.length])).toEqual([['2026-11', 1]])
	})
})

describe('timelineRail', () => {
	it('lists every month of the year with its count, empty ones at 0', () => {
		const rail = timelineRail(timelineByMonth(entries, null), 2026)
		expect(rail).toHaveLength(12)
		expect(rail.filter((month) => month.count).map((month) => [month.key, month.label, month.count])).toEqual([
			['2026-03', 'Mar', 1],
			['2026-11', 'Nov', 1],
			['2026-12', 'Dec', 2],
		])
	})
})
