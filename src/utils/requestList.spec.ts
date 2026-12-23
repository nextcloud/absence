/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveRequest } from '../types/index.ts'

import { describe, expect, it } from 'vitest'
import { shownRequests } from './requestList.ts'

describe('shownRequests', () => {
	const requests = [
		{ id: 1, status: 'APPROVED' },
		{ id: 2, status: 'CANCELLED' },
		{ id: 3, status: 'PENDING' },
		{ id: 4, status: 'WITHDRAWAL_PENDING' },
	] as LeaveRequest[]

	it('lists the requests in force without the cancelled ones, in order', () => {
		expect(shownRequests(requests, 'active').map((request) => request.id)).toEqual([1, 3, 4])
	})

	it('lists only the cancelled requests in the cancelled view', () => {
		expect(shownRequests(requests, 'cancelled').map((request) => request.id)).toEqual([2])
	})
})
