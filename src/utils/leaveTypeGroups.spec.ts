/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveType } from '../types/index.ts'

import { describe, expect, it } from 'vitest'
import { categoriesOf, parentType, topLevelTypes } from './leaveTypeGroups.ts'

let nextId = 1
function type(key: string, parentKey: string | null = null, enabled = true): LeaveType {
	return {
		id: nextId++,
		key,
		label: key,
		color: '#0082c9',
		icon: '🌴',
		countsAgainstBalance: false,
		requiresApproval: false,
		requiresNote: false,
		requiresReplacement: false,
		employeeRequestable: false,
		hrOnly: parentKey !== null,
		enabled,
		sortOrder: nextId,
		parentKey,
		description: '',
	}
}

// As seeded: what LeaveType::getParentKey() sends for each type
const annual = type('annual')
const sick = type('sick')
const family = type('family')
const maternity = type('maternity', 'family')
const workProhibition = type('work_prohibition', 'sick')
const doctorsNote = type('doctors_note', 'sick')
const parental = type('parental', 'family')
const childSick = type('child_sick', 'sick')
const caregiver = type('caregiver', 'family')
const seeded = [annual, sick, family, maternity, workProhibition, doctorsNote, parental, childSick, caregiver]

describe('leave type groups', () => {
	it('lists sick and family leave with their categories under them', () => {
		expect(topLevelTypes(seeded)).toEqual([annual, sick, family])
		expect(categoriesOf(sick, seeded)).toEqual([workProhibition, doctorsNote, childSick])
		expect(categoriesOf(family, seeded)).toEqual([maternity, parental, caregiver])
		expect(categoriesOf(annual, seeded)).toEqual([])
	})

	it('edits a confidential record under its own parent', () => {
		expect(parentType(caregiver, seeded)).toBe(family)
		expect(parentType(doctorsNote, seeded)).toBe(sick)
		expect(parentType(sick, seeded)).toBeNull()
	})

	it('lists the categories directly when their parent is disabled or missing', () => {
		const disabledFamily = { ...family, enabled: false }
		const types = [annual, sick, disabledFamily, maternity, doctorsNote]

		expect(topLevelTypes(types)).toEqual([annual, sick, disabledFamily, maternity])
		expect(categoriesOf(disabledFamily, types)).toEqual([])
		expect(topLevelTypes([annual, maternity, doctorsNote])).toEqual([annual, maternity, doctorsNote])
	})
})
