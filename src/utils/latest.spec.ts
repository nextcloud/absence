/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { latestOnly } from './latest.ts'

describe('latestOnly', () => {
	it('keeps the answer of a load until a newer one overtakes it', () => {
		const start = latestOnly()
		const first = start()
		expect(first()).toBe(true)
		const second = start()
		expect(first()).toBe(false)
		expect(second()).toBe(true)
	})

	it('counts each guard on its own', () => {
		const startA = latestOnly()
		const startB = latestOnly()
		const a = startA()
		startB()
		expect(a()).toBe(true)
	})
})
