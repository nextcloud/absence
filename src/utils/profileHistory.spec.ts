/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { ProfileEntitlementChange } from '../types/index.ts'

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	getFirstDay: () => 1,
	getDayNamesMin: () => ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
	n: (_app: string, singular: string, plural: string, count: number, vars: Record<string, string>) => (count === 1 ? singular : plural)
		.replace(/\{(\w+)\}/g, (_match: string, key: string) => vars[key] ?? ''),
	t: (_app: string, text: string, vars: Record<string, string> = {}) => text.replace(/\{(\w+)\}/g, (_match: string, key: string) => vars[key] ?? ''),
}))

const { describeProfileChange } = await import('./profileHistory.ts')

/**
 * @param figure the figure that moved
 * @param before days before
 * @param after days after
 * @param typeLabel the leave type's label
 */
function change(figure: ProfileEntitlementChange['after']['figure'], before: number, after: number, typeLabel = 'Vacation'): ProfileEntitlementChange {
	const base = { year: 2026, typeId: 1, typeLabel, figure }
	return { field: 'entitlement', actor: 'hr', actorName: 'Robin HR', createdAt: '2026-12-01T10:00:00+00:00', before: { ...base, days: before }, after: { ...base, days: after } }
}

describe('describeProfileChange', () => {
	it('tells which figure of which year moved, from what to what', () => {
		expect(describeProfileChange(change('manual_adjustment', 0, 2))).toBe('Vacation 2026, Adjustment: 0 → 2 days')
		expect(describeProfileChange(change('base_days', 28, 30))).toBe('Vacation 2026, Base days: 28 → 30 days')
	})

	it('counts in the singular for one day', () => {
		expect(describeProfileChange(change('carry_over_days', 3, 1))).toBe('Vacation 2026, Carry-over: 3 → 1 day')
	})

	it('names a leave type that is gone as leave', () => {
		expect(describeProfileChange(change('manual_adjustment', 1, 0.5, ''))).toBe('Leave 2026, Adjustment: 1 → 0.5 days')
	})
})
