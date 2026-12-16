/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { BatchForm } from './batch.ts'

import { describe, expect, it } from 'vitest'
import { batchChanges, matchedPeople, matchFit, pastedLines } from './batch.ts'

const off: BatchForm = {
	allowance: { on: false, year: 2026, days: 30 },
	adjustment: { on: false, year: 2026, days: '', note: '', proRata: true },
	region: { on: false, code: '' },
	carryOver: { on: false, policy: 'company', cap: '', expiry: '' },
}

describe('pastedLines', () => {
	it('keeps the first cell of each row, without blanks or repeats', () => {
		expect(pastedLines('Amira Haddad\tSales\r\n\n  bruno@example.com \namira haddad\nChloé Martin')).toEqual(['Amira Haddad', 'bruno@example.com', 'Chloé Martin'])
	})
})

describe('matchedPeople', () => {
	const amira = { uid: 'amira', displayName: 'Amira Haddad', score: 1 }
	const karimB = { uid: 'karimb', displayName: 'Karim Benali', score: 0.95 }
	const karimS = { uid: 'karims', displayName: 'Karim Sahin', score: 0.95 }

	it('takes the exact and close ones and the candidate picked, each once', () => {
		const matches = [
			{ line: 'Amira Haddad', status: 'exact' as const, candidates: [amira] },
			{ line: 'A. Hadad', status: 'close' as const, candidates: [amira] },
			{ line: 'Karim', status: 'ambiguous' as const, candidates: [karimB, karimS] },
			{ line: 'Jonas', status: 'missing' as const, candidates: [] },
		]
		expect(matchedPeople(matches, {})).toEqual([amira])
		expect(matchedPeople(matches, { Karim: 'karims' })).toEqual([amira, karimS])
	})

	it('leaves out a close one set aside', () => {
		expect(matchedPeople([{ line: 'K. Benali', status: 'close' as const, candidates: [karimB] }], { 'K. Benali': '' })).toEqual([])
	})
})

describe('batchChanges', () => {
	it('is null while no card is on, or one is not filled in', () => {
		expect(batchChanges(off)).toBeNull()
		expect(batchChanges({ ...off, adjustment: { ...off.adjustment, on: true, days: 2 } })).toBeNull()
		expect(batchChanges({ ...off, adjustment: { ...off.adjustment, on: true, days: 0, note: 'Event' } })).toBeNull()
		expect(batchChanges({ ...off, region: { on: true, code: '' } })).toBeNull()
		expect(batchChanges({ ...off, carryOver: { on: true, policy: 'capped', cap: '', expiry: '03-31' } })).toBeNull()
	})

	it('sends the cards that are on', () => {
		expect(batchChanges({
			...off,
			adjustment: { on: true, year: 2026, days: '2', note: ' Community Conference ', proRata: true },
			region: { on: true, code: 'DE-BE' },
		})).toEqual({
			adjustment: { year: 2026, days: 2, note: 'Community Conference', proRata: true },
			region: 'DE-BE',
		})
		expect(batchChanges({ ...off, allowance: { on: true, year: 2027, days: '32' } })).toEqual({ allowance: { year: 2027, days: 32 } })
	})

	it('sends only what the carry-over rule uses', () => {
		const rule = (policy: BatchForm['carryOver']['policy']) => batchChanges({ ...off, carryOver: { on: true, policy, cap: '5', expiry: '03-31' } })?.carryOver
		expect(rule('company')).toEqual({ policy: 'company' })
		expect(rule('none')).toEqual({ policy: 'none', cap: null, expiry: '' })
		expect(rule('capped')).toEqual({ policy: 'capped', cap: 5, expiry: '03-31' })
		expect(rule('unlimited')).toEqual({ policy: 'unlimited', cap: null, expiry: '03-31' })
	})
})

describe('matchFit', () => {
	const person = (score: number) => ({ uid: 'p' + score, displayName: 'P', score })

	it('gives the best percentage only when the line does not fit fully', () => {
		expect(matchFit({ line: 'D. Okafor', status: 'close', candidates: [person(0.946)] })).toBe(95)
		expect(matchFit({ line: 'Karim', status: 'ambiguous', candidates: [person(0.9), person(0.92)] })).toBe(92)
		expect(matchFit({ line: 'Amira Haddad', status: 'exact', candidates: [person(1)] })).toBeNull()
		expect(matchFit({ line: 'Jonas', status: 'missing', candidates: [] })).toBeNull()
	})
})
