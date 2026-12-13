/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { employeeFilters } from './employeeFilters.ts'

const row = { disabled: false, missing: [], partTime: false, startsOrLeaves: false }

describe('employeeFilters.missingContract', () => {
	it.each([
		['no contract period', ['contract'] as const],
		['no start date', ['start'] as const],
		['both', ['contract', 'start'] as const],
	])('keeps a person with %s', (_, missing) => {
		expect(employeeFilters.missingContract({ ...row, missing: [...missing] })).toBe(true)
	})

	it('leaves out a person who only lacks a region', () => {
		expect(employeeFilters.missingContract({ ...row, missing: ['region'] })).toBe(false)
		expect(employeeFilters.missing({ ...row, missing: ['region'] })).toBe(true)
	})

	it('leaves out disabled accounts', () => {
		expect(employeeFilters.missingContract({ ...row, disabled: true, missing: ['contract'] })).toBe(false)
	})
})

describe('employeeFilters.missingVacation', () => {
	it('keeps the people without vacation days stored', () => {
		expect(employeeFilters.missingVacation({ ...row, missing: ['vacation'] })).toBe(true)
		expect(employeeFilters.missingVacation({ ...row, missing: ['region', 'contract'] })).toBe(false)
	})

	it('leaves out disabled accounts', () => {
		expect(employeeFilters.missingVacation({ ...row, disabled: true, missing: ['vacation'] })).toBe(false)
	})
})
