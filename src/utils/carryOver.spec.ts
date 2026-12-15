/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	n: (_app: string, singular: string, plural: string, count: number, vars: Record<string, string>) => (count === 1 ? singular : plural)
		.replace(/\{(\w+)\}/g, (_match: string, key: string) => vars[key] ?? ''),
	t: (_app: string, text: string, vars: Record<string, string> = {}) => text.replace(/\{(\w+)\}/g, (_match: string, key: string) => vars[key] ?? ''),
}))

const { carryOverExpiryNotice, describeCarryOverRule, expiryDaysIn, parseMonthDay, toMonthDay } = await import('./carryOver.ts')

describe('carryOverExpiryNotice', () => {
	it('says how many days expire and when, in the account locale', () => {
		expect(carryOverExpiryNotice({ carryOverExpiring: 3, carryOverExpiryDate: '2032-03-31' }))
			.toBe('3 carried-over days expire on 31 Mar 2032')
	})

	it('uses the singular for one day and for half a day', () => {
		expect(carryOverExpiryNotice({ carryOverExpiring: 1, carryOverExpiryDate: '2032-03-31' }))
			.toBe('1 carried-over day expires on 31 Mar 2032')
		expect(carryOverExpiryNotice({ carryOverExpiring: 0.5, carryOverExpiryDate: '2032-03-31' }))
			.toBe('0.5 carried-over day expires on 31 Mar 2032')
	})

	it('uses the plural for one and a half days', () => {
		expect(carryOverExpiryNotice({ carryOverExpiring: 1.5, carryOverExpiryDate: '2032-03-31' }))
			.toBe('1.5 carried-over days expire on 31 Mar 2032')
	})

	it('says nothing when no days are at risk or no date is set', () => {
		expect(carryOverExpiryNotice({ carryOverExpiring: 0, carryOverExpiryDate: null })).toBe('')
		expect(carryOverExpiryNotice({ carryOverExpiring: 0, carryOverExpiryDate: '2032-03-31' })).toBe('')
		expect(carryOverExpiryNotice({ carryOverExpiring: 2, carryOverExpiryDate: null })).toBe('')
	})
})

describe('describeCarryOverRule', () => {
	it('names the limit and the expiry day without a year', () => {
		expect(describeCarryOverRule({ policy: 'capped', cap: 5, expiry: '03-31' })).toBe('Up to 5 days, expiring on 31 March')
		expect(describeCarryOverRule({ policy: 'capped', cap: 1, expiry: '' })).toBe('Up to 1 day, kept all year')
	})

	it('reads 29 February as a day', () => {
		expect(describeCarryOverRule({ policy: 'unlimited', cap: null, expiry: '02-29' })).toBe('All remaining days, expiring on 29 February')
	})

	it('leaves out limit and expiry where the policy has none', () => {
		expect(describeCarryOverRule({ policy: 'unlimited', cap: null, expiry: '' })).toBe('All remaining days, kept all year')
		expect(describeCarryOverRule({ policy: 'none', cap: 5, expiry: '03-31' })).toBe('No carry-over')
	})
})

describe('expiry day', () => {
	it('offers the days of each month, the 29th of February included', () => {
		expect([1, 2, 3, 4, 6, 9, 11, 12].map(expiryDaysIn)).toEqual([31, 29, 31, 30, 30, 30, 30, 31])
	})

	it('reads the month and day the API sends', () => {
		expect(parseMonthDay('03-31')).toEqual({ month: 3, day: 31 })
		expect(parseMonthDay('02-29')).toEqual({ month: 2, day: 29 })
		expect(parseMonthDay('')).toBeNull()
	})

	it('reads no day from what is not one', () => {
		expect(parseMonthDay('31.03')).toBeNull()
		expect(parseMonthDay('04-31')).toBeNull()
		expect(parseMonthDay('13-01')).toBeNull()
		expect(parseMonthDay('3-31')).toBeNull()
	})

	it('writes the day the way the API takes it', () => {
		expect(toMonthDay(3, 31)).toBe('03-31')
		expect(toMonthDay(12, 1)).toBe('12-01')
		expect(toMonthDay(null, 15)).toBe('')
	})

	it('moves a day the month does not have to its last, and takes the last without one', () => {
		expect(toMonthDay(4, 31)).toBe('04-30')
		expect(toMonthDay(2, 31)).toBe('02-29')
		expect(toMonthDay(6, null)).toBe('06-30')
	})
})
