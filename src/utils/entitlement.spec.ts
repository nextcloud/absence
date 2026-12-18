import type { EntitlementForm } from './entitlement.ts'

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { entitlementOutcome, entitlementPayload, proRataAdjustment } from './entitlement.ts'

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

describe('proRataAdjustment', () => {
	it('takes a joiner\'s missing months off as an adjustment, leaving the base alone', () => {
		expect(proRataAdjustment(3, 30, 0)).toBe(-27)
	})

	it('offers nothing once the cut is in, or for a full year', () => {
		expect(proRataAdjustment(3, 30, -27)).toBe(0)
		expect(proRataAdjustment(15, 30, -17)).toBe(0)
		expect(proRataAdjustment(30, 30, 0)).toBe(0)
	})

	it('keeps an adjustment for another reason out of the cut', () => {
		expect(proRataAdjustment(3, 30, 2)).toBe(-27)
		expect(proRataAdjustment(30, 30, 2)).toBe(0)
	})

	it('offers what is left of a cut made in part', () => {
		expect(proRataAdjustment(3, 30, -10)).toBe(-17)
	})

	it('adds days when the base is below what the contract gives', () => {
		expect(proRataAdjustment(30, 24, 0)).toBe(6)
		expect(proRataAdjustment(30, 24, -2)).toBe(6)
	})
})

describe('entitlementOutcome', () => {
	const form = (baseDays: string | number, adjustmentDelta: string | number): EntitlementForm => ({ baseDays, adjustmentDelta, adjustmentNote: '' })

	it('adds the adjustment to what the year gives and leaves', () => {
		expect(entitlementOutcome(form(30, -2), 30, 30, 24)).toEqual({ entitlement: 28, available: 22 })
	})

	it('adds a change of the base days too', () => {
		expect(entitlementOutcome(form(25, 1), 30, 32, 32)).toEqual({ entitlement: 28, available: 28 })
	})

	it('says nothing while nothing changes the figures', () => {
		expect(entitlementOutcome(form(30, ''), 30, 30, 24)).toBeNull()
		expect(entitlementOutcome(form(28, 2), 30, 30, 24)).toBeNull()
		expect(entitlementOutcome(form(30, 'x'), 30, 30, 24)).toBeNull()
	})

	it('says nothing for a type that counts against nothing', () => {
		expect(entitlementOutcome(form(30, 2), 30, null, null)).toBeNull()
	})
})
