/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it, vi } from 'vitest'
import { statusMeta } from './status.ts'

vi.mock('@nextcloud/l10n', () => ({ t: (app: string, text: string) => text }))

describe('statusMeta', () => {
	it('labels every known status', () => {
		for (const status of ['PENDING', 'ESCALATED', 'APPROVED', 'REJECTED', 'CANCELLED', 'WITHDRAWAL_PENDING', 'RECORDED']) {
			const meta = statusMeta(status)
			expect(meta.label).toBeTruthy()
			expect(meta.label).not.toBe(status)
		}
	})

	it('colours a status by its outcome', () => {
		expect(statusMeta('PENDING').variant).toBe('warning')
		expect(statusMeta('WITHDRAWAL_PENDING').variant).toBe('warning')
		expect(statusMeta('APPROVED').variant).toBe('success')
		expect(statusMeta('REJECTED').variant).toBe('error')
		expect(statusMeta('CANCELLED').variant).toBe('tertiary')
		expect(statusMeta('SOMETHING_NEW').variant).toBe('tertiary')
	})

	it('falls back to the raw status for an unknown one', () => {
		expect(statusMeta('SOMETHING_NEW').label).toBe('SOMETHING_NEW')
	})
})
