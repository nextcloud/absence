/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it, vi } from 'vitest'

const axios = vi.hoisted(() => ({
	get: vi.fn<(url: string) => Promise<unknown>>(async () => ({ data: { ocs: { data: 'answer' } } })),
}))
vi.mock('@nextcloud/axios', () => ({ default: axios }))
vi.mock('@nextcloud/router', () => ({ generateOcsUrl: (path: string) => '/ocs/v2.php' + path }))

const { default: api } = await import('./api.ts')

describe('api', () => {
	it('keeps a user id with a slash in one path segment, and unwraps the OCS envelope', async () => {
		await expect(api.getProfile('team/robin kim')).resolves.toBe('answer')
		await api.isAway('team/robin kim', '2026-03-02', '2026-03-06')

		expect(axios.get.mock.calls.map(([url]) => url)).toEqual([
			'/ocs/v2.php/apps/absence/api/v1/profiles/team%2Frobin%20kim',
			'/ocs/v2.php/apps/absence/api/v1/employees/team%2Frobin%20kim/away',
		])
	})
})
