/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { crossesNewYear, shareAcrossNewYear } from './yearSplit.ts'

describe('crossesNewYear', () => {
	it.each([
		['2026-12-21', '2027-01-08', true],
		['2026-12-21', '2026-12-31', false],
		['2027-01-04', '2026-12-28', false],
		[null, '2027-01-08', false],
	])('%s to %s: %s', (start, end, expected) => {
		expect(crossesNewYear(start, end)).toBe(expected)
	})
})

describe('shareAcrossNewYear', () => {
	it('keeps everything in the first year while its days last', () => {
		expect(shareAcrossNewYear(12, 10)).toEqual({ kept: 10, moved: 0 })
	})

	it('moves what the first year cannot hold to the next one', () => {
		expect(shareAcrossNewYear(6, 10)).toEqual({ kept: 6, moved: 4 })
	})

	it('moves everything when the first year has nothing left', () => {
		expect(shareAcrossNewYear(-2, 10)).toEqual({ kept: 0, moved: 10 })
	})
})
