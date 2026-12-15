/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { RequestStatus } from '../types/index.ts'

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

const { canCancel, canEditStatus, cancelLabel, cancelOutcome, cancelQuestion, isDecidable, isHrOverride, isModifiable, isTakenLeaveOfOwn } = await import('./requestActions.ts')

describe('cancel button', () => {
	it('is not offered on a withdrawal waiting for a decision, except to HR', () => {
		expect(canCancel('WITHDRAWAL_PENDING', false)).toBe(false)
		expect(canCancel('WITHDRAWAL_PENDING', true)).toBe(true)
		expect(canCancel('PENDING', false)).toBe(true)
		expect(canCancel('APPROVED', false)).toBe(true)
		expect(canCancel('CANCELLED', true)).toBe(false)
	})
})

describe('request actions by status', () => {
	it.each<[RequestStatus, boolean, boolean, boolean]>([
		['PENDING', true, true, true],
		['ESCALATED', true, true, true],
		['WITHDRAWAL_PENDING', true, true, false],
		['APPROVED', false, true, true],
		['REJECTED', false, false, false],
		['CANCELLED', false, false, false],
	])('%s: decidable %s, modifiable %s, editable %s', (status, decidable, modifiable, editable) => {
		expect(isDecidable(status)).toBe(decidable)
		expect(isModifiable(status)).toBe(modifiable)
		expect(canEditStatus(status)).toBe(editable)
	})
})

describe('isHrOverride', () => {
	const hr = { uid: 'kim', isHr: true }

	it('lets HR cancel somebody else\'s leave, or their own HR-recorded leave, outright', () => {
		expect(isHrOverride(hr, 'robin', false)).toBe(true)
		expect(isHrOverride(hr, 'kim', true)).toBe(true)
	})

	it('leaves HR\'s own requested leave and everybody outside HR to the usual steps', () => {
		expect(isHrOverride(hr, 'kim', false)).toBe(false)
		expect(isHrOverride({ uid: 'sam', isHr: false }, 'robin', true)).toBe(false)
		expect(isHrOverride({ uid: null }, 'robin', true)).toBe(false)
	})
})

describe('cancelLabel', () => {
	it('asks for a withdrawal of approved leave, unless HR cancels it outright', () => {
		expect(cancelLabel('APPROVED', false)).toBe('Request withdrawal')
		expect(cancelLabel('APPROVED', true)).toBe('Cancel absence')
		expect(cancelLabel('PENDING', true)).toBe('Cancel absence')
		expect(cancelLabel('PENDING', false)).toBe('Cancel request')
	})
})

describe('isTakenLeaveOfOwn', () => {
	const leave = { status: 'APPROVED' as RequestStatus, endDate: '2026-12-14', employeeUid: 'kim' }

	it('locks approved leave of one\'s own once its last day has passed', () => {
		expect(isTakenLeaveOfOwn(leave, 'kim', '2026-12-15')).toBe(true)
	})

	it('keeps leave open on its last day, before it is approved and for somebody else', () => {
		expect(isTakenLeaveOfOwn(leave, 'kim', '2026-12-14')).toBe(false)
		expect(isTakenLeaveOfOwn({ ...leave, status: 'PENDING' }, 'kim', '2026-12-15')).toBe(false)
		expect(isTakenLeaveOfOwn(leave, 'hana', '2026-12-15')).toBe(false)
	})
})

describe('cancelQuestion', () => {
	it('asks the employee before their own request is cancelled or their approved leave withdrawn', () => {
		expect(cancelQuestion('PENDING', false, 'Robin')).toBe('Cancel this request? Your manager is told.')
		expect(cancelQuestion('ESCALATED', false, 'Robin')).toBe('Cancel this request? Your manager is told.')
		expect(cancelQuestion('APPROVED', false, 'Robin')).toBe('Withdraw this leave? Your manager is asked to agree, and it stays booked until then.')
	})

	it('names the employee when HR cancels outright', () => {
		expect(cancelQuestion('APPROVED', true, 'Robin')).toContain('Cancel this absence for {employee}?')
	})
})

describe('cancelOutcome', () => {
	it('says what happened, from the status the request is in now', () => {
		expect(cancelOutcome('CANCELLED', false, 'Robin')).toBe('Cancelled. Your manager is told.')
		expect(cancelOutcome('CANCELLED', true, 'Robin')).toBe('Cancelled. {employee} is notified.')
		expect(cancelOutcome('WITHDRAWAL_PENDING', false, 'Robin')).toBe('Withdrawal requested. The leave stays booked until it is approved.')
	})

	it('says nothing when the request did not change as asked', () => {
		expect(cancelOutcome('PENDING', false, 'Robin')).toBe('')
		expect(cancelOutcome('APPROVED', true, 'Robin')).toBe('')
	})
})
