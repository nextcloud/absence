import type { BalanceRow, ProRataSuggestion } from '../types/index.ts'
import type { EntitlementForm } from './entitlement.ts'

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { entitlementPayload, proRataChange } from './entitlement.ts'

const form = (values: Partial<EntitlementForm>): EntitlementForm => ({ baseDays: '30', adjustmentDelta: '', adjustmentNote: '', ...values })

describe('entitlementPayload', () => {
	it('refuses emptied or non-numeric base days instead of reading them as zero', () => {
		expect(entitlementPayload(form({ baseDays: '' }), 30)).toBeNull()
		expect(entitlementPayload(form({ baseDays: '  ' }), 30)).toBeNull()
		expect(entitlementPayload(form({ baseDays: 'abc' }), 30)).toBeNull()
	})

	it('leaves unchanged base days out, typed or untouched', () => {
		expect(entitlementPayload(form({ baseDays: '30' }), 30)).toEqual({ adjustmentNote: '' })
		expect(entitlementPayload(form({ baseDays: 30 }), 30)).toEqual({ adjustmentNote: '' })
	})

	it('sends changed base days, zero included', () => {
		expect(entitlementPayload(form({ baseDays: '28' }), 30)).toEqual({ adjustmentNote: '', baseDays: 28 })
		expect(entitlementPayload(form({ baseDays: '0' }), 30)).toEqual({ adjustmentNote: '', baseDays: 0 })
	})

	it('refuses half days, in the base days or the adjustment', () => {
		expect(entitlementPayload(form({ baseDays: '28.5' }), 30)).toBeNull()
		expect(entitlementPayload(form({ adjustmentDelta: '1.5', adjustmentNote: 'Wedding' }), 30)).toBeNull()
	})

	it('keeps half days stored before when the base days are left as they are', () => {
		expect(entitlementPayload(form({ baseDays: 27.5 }), 27.5)).toEqual({ adjustmentNote: '' })
	})

	it('sends an adjustment on its own, without the base days', () => {
		expect(entitlementPayload(form({ adjustmentDelta: '-2', adjustmentNote: 'Unpaid days' }), 30))
			.toEqual({ adjustmentNote: 'Unpaid days', adjustmentDelta: -2 })
	})
})

describe('proRataChange', () => {
	const fourDays: ProRataSuggestion = { days: 23, fullDays: 28, months: 12, daysPerWeek: 4 }
	const row = (baseDays: number) => ({ baseDays }) as BalanceRow

	it('points to a figure that differs from the stored days', () => {
		expect(proRataChange(fourDays, row(28))).toBe(fourDays)
	})

	it('stays quiet when the days already match', () => {
		expect(proRataChange(fourDays, row(23))).toBeNull()
	})

	it('needs both a figure and a vacation row', () => {
		expect(proRataChange(null, row(28))).toBeNull()
		expect(proRataChange(fourDays, null)).toBeNull()
	})
})
