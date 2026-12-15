/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { requestRoute, waitingFor } from './decision.ts'

describe('waitingFor', () => {
	const now = new Date(2026, 10, 17, 9, 0)

	it('counts calendar days, not 24-hour periods', () => {
		expect(waitingFor(new Date(2026, 10, 16, 23, 0).toISOString(), now)).toBe('Waiting 1 day')
		expect(waitingFor(new Date(2026, 10, 15, 10, 0).toISOString(), now)).toBe('Waiting 2 days')
	})

	it('says when the request came in today', () => {
		expect(waitingFor(new Date(2026, 10, 17, 8, 0).toISOString(), now)).toBe('Requested today')
	})
})

describe('requestRoute', () => {
	const request = (employeeUid: string, managerUid: string | null = 'dave') => ({ employeeUid, managerUid })
	const manager = { uid: 'dave', isHr: false }
	const hr = { uid: 'eve', isHr: true }

	it('opens the viewer\'s own request over their profile', () => {
		expect(requestRoute(request('dave', 'eve'), manager)).toEqual({ name: 'profile' })
		expect(requestRoute(request('eve', null), hr)).toEqual({ name: 'profile' })
	})

	it('opens a request of a report over their profile', () => {
		expect(requestRoute(request('alice'), manager)).toEqual({ name: 'profile-of', params: { uid: 'alice' } })
	})

	it('opens anybody\'s request over their profile for HR', () => {
		expect(requestRoute(request('frank', 'grace'), hr)).toEqual({ name: 'profile-of', params: { uid: 'frank' } })
	})

	it('opens a request over the Team view for a viewer who may not see the profile', () => {
		expect(requestRoute(request('bob'), { uid: 'alice', isHr: false })).toEqual({ name: 'team' })
	})
})
