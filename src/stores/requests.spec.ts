/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { RequestCreateData } from '../types/index.ts'

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = {
	getSession: vi.fn(),
	listRequests: vi.fn(),
	getMyBalance: vi.fn(),
	createRequest: vi.fn(),
	approveRequest: vi.fn(),
	cancelRequest: vi.fn(),
}
const showError = vi.fn()
const showSuccess = vi.fn()

vi.mock('../services/api.ts', () => ({ default: api }))
vi.mock('../services/logger.ts', () => ({ logger: { error: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showError, showSuccess }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn((app: string, key: string, fallback: unknown) => fallback) }))
vi.mock('@nextcloud/l10n', () => ({ t: (app: string, text: string) => text }))

const { useRequestsStore } = await import('./requests.ts')
const { useSessionStore } = await import('./session.ts')

describe('requests store', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		setActivePinia(createPinia())
	})

	it('keeps the list and says so when a load fails', async () => {
		const store = useRequestsStore()
		api.listRequests.mockResolvedValueOnce([{ id: 1 }])
		await store.loadRequests({ scope: 'mine' })
		expect(store.requests).toEqual([{ id: 1 }])

		api.listRequests.mockRejectedValueOnce(new Error('offline'))
		await store.loadRequests({ scope: 'mine' })
		expect(store.requests).toEqual([{ id: 1 }])
		expect(store.loading).toBe(false)
		expect(showError).toHaveBeenCalledWith('Could not load requests')
	})

	it('does not reject when the balance cannot be read', async () => {
		const store = useRequestsStore()
		api.getMyBalance.mockRejectedValueOnce(new Error('offline'))
		await expect(store.loadMyBalance()).resolves.toBeUndefined()
		expect(store.balance).toEqual({ balances: [] })
		expect(showError).toHaveBeenCalledWith('Could not load your balance')
	})

	it('says a request is on its way, and leave booked at once is recorded', async () => {
		const store = useRequestsStore()
		api.getSession.mockResolvedValue({ uid: 'alice' })
		api.createRequest.mockResolvedValueOnce({ id: 4, status: 'PENDING' })
		await store.createRequest({} as RequestCreateData)
		expect(showSuccess).toHaveBeenLastCalledWith('On its way ✈️')

		api.createRequest.mockResolvedValueOnce({ id: 5, status: 'APPROVED' })
		await store.createRequest({} as RequestCreateData)
		expect(showSuccess).toHaveBeenLastCalledWith('Recorded')
	})

	it('refreshes the session counts after a decision', async () => {
		const store = useRequestsStore()
		api.approveRequest.mockResolvedValueOnce({ id: 3, status: 'APPROVED' })
		api.getSession.mockResolvedValueOnce({ uid: 'manager', pendingApprovals: 0 })
		await store.approveRequest(3, null, '2026-01-01T00:00:00+00:00')
		expect(useSessionStore().session).toEqual({ uid: 'manager', pendingApprovals: 0 })
	})

	it('cancels quietly, leaving the feedback to the sidebar', async () => {
		const store = useRequestsStore()
		api.cancelRequest.mockResolvedValueOnce({ id: 4, status: 'CANCELLED' })
		api.getSession.mockResolvedValueOnce({ uid: 'alice', pendingApprovals: 0 })
		await expect(store.cancelRequest(4)).resolves.toEqual({ id: 4, status: 'CANCELLED' })
		expect(showSuccess).not.toHaveBeenCalled()
		expect(useSessionStore().session).toEqual({ uid: 'alice', pendingApprovals: 0 })
	})

	it('keeps the session when refreshing it fails', async () => {
		const session = useSessionStore()
		api.getSession.mockRejectedValueOnce(new Error('offline'))
		await session.refreshSession()
		expect(session.session).toEqual({ uid: null })
	})

	it('asks the sidebar for the focus only when the selection says so', () => {
		const store = useRequestsStore()
		store.select(4, true)
		expect(store.selectedId).toBe(4)
		expect(store.focusSidebar).toBe(true)

		store.select(5)
		expect(store.focusSidebar).toBe(false)

		// Nothing selected, nothing to focus
		store.select(null, true)
		expect(store.selectedId).toBeNull()
		expect(store.focusSidebar).toBe(false)
	})

	it('closes the sidebar when a profile of somebody else opens', () => {
		const store = useRequestsStore()
		store.select(7)
		store.shows('robin')

		store.openedProfileOf('robin')
		expect(store.selectedId).toBe(7)

		store.openedProfileOf('sam')
		expect(store.selectedId).toBeNull()
	})

	it('keeps a sidebar that has not loaded its request yet', () => {
		const store = useRequestsStore()
		store.select(7)

		store.openedProfileOf('sam')
		expect(store.selectedId).toBe(7)
	})
})
