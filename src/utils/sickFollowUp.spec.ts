/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { isSickLeaveType, sickFollowUps } from './sickFollowUp.ts'

const sick = { key: 'sick', parentKey: null }
const request = { status: 'APPROVED' as const, employeeUid: 'emp', managerUid: 'boss', openEnded: true }

describe('isSickLeaveType', () => {
	it.each([
		[sick, true],
		[{ key: 'child_sick', parentKey: 'sick' }, true],
		[{ key: 'annual', parentKey: null }, false],
		[{ key: 'maternity', parentKey: 'family' }, false],
		[null, false],
	])('tells sick leave and its categories apart: %o', (type, expected) => {
		expect(isSickLeaveType(type)).toBe(expected)
	})
})

describe('sickFollowUps', () => {
	it.each([
		['the person', { uid: 'emp' }, { back: true, extend: true, confirm: false }],
		['their manager', { uid: 'boss' }, { back: true, extend: true, confirm: true }],
		['HR', { uid: 'hr', isHr: true }, { back: true, extend: true, confirm: true }],
		['a colleague', { uid: 'colleague' }, { back: false, extend: false, confirm: false }],
	])('lets %s do what the server allows', (_, session, expected) => {
		expect(sickFollowUps(request, sick, session)).toEqual(expected)
	})

	it('asks nobody to confirm sick leave that has an end date, nor say they are back from it', () => {
		const dated = sickFollowUps({ ...request, openEnded: false }, sick, { uid: 'boss' })
		expect([dated.confirm, dated.back, dated.extend]).toEqual([false, false, true])
	})

	it('lets HR not confirm their own sick leave', () => {
		expect(sickFollowUps({ ...request, employeeUid: 'hr' }, sick, { uid: 'hr', isHr: true }).confirm).toBe(false)
	})

	it('offers nothing on other leave, or on sick leave no longer in force', () => {
		expect(sickFollowUps(request, { key: 'annual', parentKey: null }, { uid: 'emp' }).back).toBe(false)
		expect(sickFollowUps({ ...request, status: 'CANCELLED' }, sick, { uid: 'emp' }).back).toBe(false)
	})
})
