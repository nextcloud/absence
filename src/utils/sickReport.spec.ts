/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveType } from '../types/index.ts'

import { describe, expect, it } from 'vitest'
import { earliestSickDay, noteChoiceDone, reportableSickTypes } from './sickReport.ts'

function type(key: string, parentKey: string | null, sortOrder: number, extra: Partial<LeaveType> = {}): LeaveType {
	return {
		id: sortOrder,
		key,
		label: key,
		color: '#0082c9',
		icon: '🤒',
		countsAgainstBalance: false,
		requiresApproval: false,
		requiresNote: false,
		requiresReplacement: false,
		employeeRequestable: false,
		hrOnly: false,
		enabled: true,
		sortOrder,
		parentKey,
		description: '',
		...extra,
	}
}

describe('reportableSickTypes', () => {
	it('lists sick leave first, then its visible categories in HR\'s order', () => {
		const types = [
			type('annual', null, 1),
			type('work_prohibition', 'sick', 9),
			type('sick', null, 5),
			type('child_sick', 'sick', 7),
			type('maternity', 'family', 3, { hrOnly: true }),
		]
		expect(reportableSickTypes(types).map((t) => t.key)).toEqual(['sick', 'child_sick', 'work_prohibition'])
	})

	it('leaves out disabled and confidential categories', () => {
		const types = [type('sick', null, 1), type('child_sick', 'sick', 2, { enabled: false }), type('doctors_note', 'sick', 3, { hrOnly: true })]
		expect(reportableSickTypes(types).map((t) => t.key)).toEqual(['sick'])
	})

	it('offers nothing without an enabled sick leave type', () => {
		expect(reportableSickTypes([type('sick', null, 1, { enabled: false }), type('child_sick', 'sick', 2)])).toEqual([])
	})
})

describe('earliestSickDay', () => {
	it.each([
		[2, '2026-12-05'],
		[0, '2026-12-07'],
		[-1, '2026-12-07'],
		[10, '2026-11-27'],
	])('goes %i days back from 7 December', (daysBack, expected) => {
		expect(earliestSickDay(new Date(2026, 11, 7, 9, 30), daysBack)).toBe(expected)
	})
})

describe('noteChoiceDone', () => {
	it('waits until the person says when they bring the note', () => {
		expect(noteChoiceDone(null, false)).toBe(false)
		expect(noteChoiceDone(null, true)).toBe(false)
	})

	it('needs the file from who says they have it', () => {
		expect(noteChoiceDone('now', false)).toBe(false)
		expect(noteChoiceDone('now', true)).toBe(true)
	})

	it('lets who brings it later report without one', () => {
		expect(noteChoiceDone('later', false)).toBe(true)
	})
})
