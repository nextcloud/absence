/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { ReplacementDraft } from './replacements.ts'

import { describe, expect, it } from 'vitest'
import { coveredDays, nextTakeOver, replacementsFit } from './replacements.ts'

const kim = { uid: 'kim', displayName: 'Kim' }
const lou = { uid: 'lou', displayName: 'Lou' }
function row(person: typeof kim | null, firstDay: string | null = null): ReplacementDraft {
	return { person, firstDay }
}

describe('coveredDays', () => {
	it('hands over the day before the next one takes over, the last one to the end', () => {
		expect(coveredDays('2027-02-26', '2027-03-05', [row(kim), row(lou, '2027-03-01'), row(kim, '2027-03-04')])).toEqual([
			{ first: '2027-02-26', last: '2027-02-28' },
			{ first: '2027-03-01', last: '2027-03-03' },
			{ first: '2027-03-04', last: '2027-03-05' },
		])
	})

	it('has no days for a row out of order, nor for the one before it', () => {
		expect(coveredDays('2027-03-01', '2027-03-05', [row(kim), row(lou, '2027-03-01')])).toEqual([null, null])
		expect(coveredDays('2027-03-01', '2027-03-05', [row(kim), row(lou, '2027-03-06')])).toEqual([null, null])
		expect(coveredDays('2027-03-01', '2027-03-05', [row(kim), row(lou, '2027-03-03'), row(kim, null)])).toEqual([{ first: '2027-03-01', last: '2027-03-02' }, null, null])
	})
})

describe('replacementsFit', () => {
	it('takes days in order and a different person on each next row', () => {
		expect(replacementsFit('2027-03-01', '2027-03-05', [row(kim), row(lou, '2027-03-03'), row(kim, '2027-03-05')])).toBe(true)
	})

	it.each([
		['a row without a person', [row(kim), row(null, '2027-03-03')]],
		['the same person twice in a row', [row(kim), row(kim, '2027-03-03')]],
		['a row without a day', [row(kim), row(lou)]],
	])('refuses %s', (_case, drafts) => {
		expect(replacementsFit('2027-03-01', '2027-03-05', drafts)).toBe(false)
	})
})

describe('nextTakeOver', () => {
	it('offers the day after the last one took over, while the leave lasts', () => {
		expect(nextTakeOver('2027-02-27', '2027-03-05', [row(kim)])).toBe('2027-02-28')
		expect(nextTakeOver('2027-02-27', '2027-03-05', [row(kim), row(lou, '2027-02-28')])).toBe('2027-03-01')
		expect(nextTakeOver('2027-03-05', '2027-03-05', [row(kim)])).toBeNull()
	})
})
