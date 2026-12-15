/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { ATTACHMENT_ACCEPT } from './attachments.ts'

describe('ATTACHMENT_ACCEPT', () => {
	const accepted = ATTACHMENT_ACCEPT.split(',')

	it('offers PDF and the usual photo formats', () => {
		expect(accepted).toEqual(expect.arrayContaining(['application/pdf', 'image/jpeg', 'image/png', 'image/heic', 'image/webp', '.heic']))
	})

	it('offers no wildcard, so no SVG picture', () => {
		expect(accepted.filter((type) => type.includes('*') || type.includes('svg'))).toEqual([])
	})
})
