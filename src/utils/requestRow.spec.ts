/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { rowDetails } from './requestRow.ts'

describe('rowDetails', () => {
	it('gives the working days of leave taken from the balance', () => {
		expect(rowDetails(4, true)).toEqual(['4 working days'])
		expect(rowDetails(4, true, 12.04)).toEqual(['4 working days', '12 available after'])
	})

	it('leaves them out where nothing is taken from the balance', () => {
		expect(rowDetails(1, false, 12)).toEqual([])
		expect(rowDetails(1, undefined)).toEqual([])
	})
})
