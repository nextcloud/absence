/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { requestSteps } from './requestSteps.ts'

describe('requestSteps', () => {
	it('stops at the review while the request waits for a decision', () => {
		const { steps, current } = requestSteps('PENDING')
		expect(current).toBe('review')
		expect(steps.map((step) => step.label)).toEqual(['Requested', 'In review', 'Approval'])
	})

	it('names HR as the reviewer of an escalated request', () => {
		const { steps, current } = requestSteps('ESCALATED')
		expect(current).toBe('review')
		expect(steps[1]?.label).toBe('With HR')
	})

	it('reaches the outcome once decided, named after it', () => {
		expect(requestSteps('APPROVED')).toMatchObject({ current: 'outcome', steps: [{}, { label: 'Reviewed' }, { label: 'Approved' }] })
		expect(requestSteps('REJECTED').steps[2]?.label).toBe('Declined')
		expect(requestSteps('CANCELLED').steps[2]?.label).toBe('Cancelled')
	})

	it('shows a withdrawal in progress as the outcome', () => {
		expect(requestSteps('WITHDRAWAL_PENDING')).toMatchObject({ current: 'outcome', steps: [{}, { label: 'Reviewed' }, { label: 'Withdrawing' }] })
	})
})
