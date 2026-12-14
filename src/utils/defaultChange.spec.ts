/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { DefaultPreviewRow } from '../types/index.ts'

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	n: (_app: string, singular: string, plural: string, count: number, vars: Record<string, string>) => (count === 1 ? singular : plural)
		.replace(/\{(\w+)\}/g, (_match: string, key: string) => vars[key] ?? ''),
	t: (_app: string, text: string, vars: Record<string, string> = {}) => text.replace(/\{(\w+)\}/g, (_match: string, key: string) => vars[key] ?? ''),
}))

const { describeContract, splitByHand } = await import('./defaultChange.ts')

function row(uid: string, values: Partial<DefaultPreviewRow> = {}): DefaultPreviewRow {
	return {
		uid,
		displayName: uid,
		current: 28,
		proposed: 30,
		adjustment: 0,
		setByHand: false,
		daysPerWeek: 5,
		start: null,
		end: null,
		...values,
	}
}

describe('describeContract', () => {
	it('says full time for five days a week', () => {
		expect(describeContract(row('ana'), 2027)).toBe('Full time')
	})

	it('gives the days a week otherwise, with a decimal only when there is one', () => {
		expect(describeContract(row('ana', { daysPerWeek: 4 }), 2027)).toBe('4 days a week')
		expect(describeContract(row('ana', { daysPerWeek: 2.5 }), 2027)).toBe('2.5 days a week')
		expect(describeContract(row('ana', { daysPerWeek: 1 }), 2027)).toBe('1 day a week')
	})

	it('names a start or an end that falls in the year', () => {
		expect(describeContract(row('ana', { start: '2027-04-01' }), 2027)).toBe('Full time, joins 1 Apr 2027')
		expect(describeContract(row('ana', { daysPerWeek: 3, start: '2027-04-01', end: '2027-09-30' }), 2027))
			.toBe('3 days a week, joins 1 Apr 2027, contract ends 30 Sept 2027')
	})

	it('leaves out a start or an end in another year', () => {
		expect(describeContract(row('ana', { start: '2020-01-01', end: '2030-12-31' }), 2027)).toBe('Full time')
	})
})

describe('splitByHand', () => {
	const rows = [row('ana'), row('ben', { setByHand: true }), row('cleo')]

	it('lists the days set by hand after the others, keeping the order', () => {
		const { onDefault, byHand } = splitByHand(rows)
		expect(onDefault.map((r) => r.uid)).toEqual(['ana', 'cleo'])
		expect(byHand.map((r) => r.uid)).toEqual(['ben'])
	})
})
