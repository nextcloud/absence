/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BalanceRow, CoverageEvent } from '../types/index.ts'

import { describe, expect, it } from 'vitest'
import { availablePercent, balanceRowFor, canSubmitRequest, colleaguesOff, coverageTight, projectedAvailable, wouldGoNegative } from './requestForm.ts'

const row = (typeId: number, year: number, entitlement: number | null, available: number | null) => ({ typeId, year, entitlement, available }) as BalanceRow

describe('balanceRowFor', () => {
	const balances = [row(1, 2027, 30, 30), row(1, 2026, 30, 12), row(2, 2026, null, null)]

	it('takes the row of the type in the year the leave starts, not the newest', () => {
		expect(balanceRowFor(balances, 1, '2026-12-28')).toBe(balances[1])
	})

	it('has none for a year without a row or a type without an entitlement', () => {
		expect(balanceRowFor(balances, 1, '2028-01-03')).toBeNull()
		expect(balanceRowFor(balances, 2, '2026-03-02')).toBeNull()
	})
})

describe('projectedAvailable', () => {
	it('takes the days off what is free, to one decimal', () => {
		expect(projectedAvailable({ available: 12 }, 2.5)).toBe(9.5)
		expect(projectedAvailable({ available: 0.3 }, 0.1)).toBe(0.2)
		expect(projectedAvailable({ available: null }, 2)).toBe(-2)
	})
})

describe('wouldGoNegative', () => {
	it('warns when a type counting against the balance takes more than is free', () => {
		expect(wouldGoNegative({ available: 3 }, true, 4)).toBe(true)
		expect(wouldGoNegative({ available: 3 }, true, 3)).toBe(false)
	})

	it('never warns for a type that counts against nothing, or without a balance', () => {
		expect(wouldGoNegative({ available: 3 }, false, 4)).toBe(false)
		expect(wouldGoNegative(null, true, 4)).toBe(false)
	})
})

describe('availablePercent', () => {
	it('is the share of the entitlement still free, kept between 0 and 100', () => {
		expect(availablePercent({ entitlement: 20 }, 5)).toBe(25)
		expect(availablePercent({ entitlement: 20 }, -3)).toBe(0)
		expect(availablePercent({ entitlement: 20 }, 25)).toBe(100)
	})

	it('is 0 without an entitlement', () => {
		expect(availablePercent({ entitlement: 0 }, 5)).toBe(0)
		expect(availablePercent({ entitlement: null }, 5)).toBe(0)
	})
})

describe('canSubmitRequest', () => {
	const complete = {
		type: { requiresNote: false },
		startIso: '2026-03-02',
		endIso: '2026-03-06',
		workingDays: 5,
		hrMode: false,
		employee: null,
		replacementRequired: false,
		replacement: null,
		secondReplacement: null,
		handoverIso: null,
		reason: '',
	}

	it('sends a form with a type, both dates and some working days', () => {
		expect(canSubmitRequest(complete)).toBe(true)
	})

	it.each([
		['without a type', { type: null }],
		['without a start', { startIso: null }],
		['without an end', { endIso: '' }],
		['without working days', { workingDays: 0 }],
		['for HR without the employee', { hrMode: true }],
		['without a required replacement', { replacementRequired: true }],
		['with only spaces for a required note', { type: { requiresNote: true }, reason: '  ' }],
		['with a second replacement but no handover day', { secondReplacement: { uid: 'eve' } }],
		['with a handover on the first day', { secondReplacement: { uid: 'eve' }, handoverIso: '2026-03-02' }],
		['with a handover after the last day', { secondReplacement: { uid: 'eve' }, handoverIso: '2026-03-07' }],
	])('holds it back %s', (_case, change) => {
		expect(canSubmitRequest({ ...complete, ...change })).toBe(false)
	})

	it('sends what HR, a replacement or a note completes', () => {
		expect(canSubmitRequest({ ...complete, hrMode: true, employee: { uid: 'kim' } })).toBe(true)
		expect(canSubmitRequest({ ...complete, replacementRequired: true, replacement: { uid: 'sam' } })).toBe(true)
		expect(canSubmitRequest({ ...complete, type: { requiresNote: true }, reason: 'Moving house' })).toBe(true)
		expect(canSubmitRequest({ ...complete, secondReplacement: { uid: 'eve' }, handoverIso: '2026-03-06' })).toBe(true)
	})
})

describe('colleaguesOff', () => {
	const event = (requestId: number, employeeUid: string) => ({ requestId, employeeUid, displayName: employeeUid.toUpperCase() }) as CoverageEvent

	it('names each colleague once, leaving out the requester and the request being edited', () => {
		const coverage = { events: [event(1, 'kim'), event(2, 'kim'), event(3, 'robin'), event(4, 'sam'), event(5, 'alice')] }
		expect(colleaguesOff(coverage, 'robin', 4)).toEqual(['KIM', 'ALICE'])
		expect(colleaguesOff(coverage, 'robin', null)).toEqual(['KIM', 'SAM', 'ALICE'])
	})

	it('names nobody before the coverage loaded', () => {
		expect(colleaguesOff(null, 'robin', null)).toEqual([])
	})
})

describe('coverageTight', () => {
	it('is tight when one more absence reaches the limit', () => {
		expect(coverageTight({ maxConcurrent: 2, threshold: 3 })).toBe(true)
		expect(coverageTight({ maxConcurrent: 1, threshold: 3 })).toBe(false)
	})

	it('is never tight without a limit or before the coverage loaded', () => {
		expect(coverageTight({ maxConcurrent: 5, threshold: 0 })).toBe(false)
		expect(coverageTight(null)).toBe(false)
	})
})
