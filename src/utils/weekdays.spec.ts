/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type * as L10n from '@nextcloud/l10n'

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const account = { locale: 'de-DE' }
vi.mock('@nextcloud/l10n', async (importOriginal) => ({
	...await importOriginal<typeof L10n>(),
	getCanonicalLocale: () => account.locale,
}))

const { formatWeekdays, inWeekOrder, localeWeekend, weekOrder } = await import('./weekdays.ts')

beforeEach(() => {
	// The first day of the week Nextcloud hands the page, 0 for Sunday
	vi.stubGlobal('firstDay', 1)
	account.locale = 'de-DE'
})

afterEach(() => {
	vi.unstubAllGlobals()
})

describe('formatWeekdays', () => {
	it('writes three or more days in a row as a range', () => {
		expect(formatWeekdays([1, 2, 3, 4, 5])).toBe('Mon–Fri')
		expect(formatWeekdays([4, 1, 2, 3])).toBe('Mon–Thu')
		expect(formatWeekdays([1, 2, 3, 5])).toBe('Mon–Wed, Fri')
	})

	it('lists shorter runs day by day', () => {
		expect(formatWeekdays([1, 3, 4])).toBe('Mon, Wed, Thu')
		expect(formatWeekdays([2])).toBe('Tue')
		expect(formatWeekdays([6, 7])).toBe('Sat, Sun')
	})

	it('follows a week that starts on Sunday', () => {
		vi.stubGlobal('firstDay', 0)

		expect(formatWeekdays([7, 1, 2, 3, 4])).toBe('Sun–Thu')
		expect(formatWeekdays([6, 7])).toBe('Sun, Sat')
		expect(formatWeekdays([1, 2, 3, 4, 5])).toBe('Mon–Fri')
	})
})

describe('weekOrder', () => {
	it('starts on the first day of the user\'s week and keeps ISO numbers', () => {
		expect(weekOrder()).toEqual([1, 2, 3, 4, 5, 6, 7])
		vi.stubGlobal('firstDay', 0)
		expect(weekOrder()).toEqual([7, 1, 2, 3, 4, 5, 6])
		vi.stubGlobal('firstDay', 6)
		expect(weekOrder()).toEqual([6, 7, 1, 2, 3, 4, 5])
	})

	it('sorts ISO weekdays into the week', () => {
		vi.stubGlobal('firstDay', 0)
		expect(inWeekOrder([1, 5, 7])).toEqual([7, 1, 5])
	})
})

describe('localeWeekend', () => {
	it('takes the weekend of the locale', () => {
		expect([...localeWeekend()]).toEqual([6, 7])
		account.locale = 'he-IL'
		expect([...localeWeekend()]).toEqual([5, 6])
	})
})
