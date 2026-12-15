/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveTypeLook } from '../stores/leaveTypes.ts'
import type { CoverageEvent, LeaveType, ShownAs } from '../types/index.ts'

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	t: (app: string, text: string, vars: Record<string, string> = {}) => text.replace(/{(\w+)}/g, (_, key: string) => vars[key] ?? key),
	getCanonicalLocale: () => 'en-US',
}))

const { timelineLegend, timelineRows } = await import('./timeline.ts')

const annual = { id: 1, label: 'Vacation', color: '#2e7d32', icon: '🌴' } as LeaveType
const sick = { id: 2, label: 'Sick leave', color: '#c77a1e', icon: '🤒' } as LeaveType

/**
 * The store's lookup: a withheld type shows as colleagues see it.
 *
 * @param event the absence
 */
function look(event: Pick<CoverageEvent, 'typeId' | 'shownAs'>): LeaveTypeLook {
	if (event.typeId !== null) {
		return [annual, sick].find((type) => type.id === event.typeId)!
	}
	return {
		vacation: { label: 'Vacation', color: annual.color, icon: annual.icon },
		sick: { label: 'Sick', color: sick.color, icon: sick.icon },
		absent: { label: 'Absent', color: '#888', icon: '•' },
	}[event.shownAs]
}

/**
 * An approved absence in November 2026.
 *
 * @param uid whose absence
 * @param typeId its leave type
 * @param start first day, 'YYYY-MM-DD'
 * @param end last day
 * @param shownAs what colleagues see
 */
function absence(uid: string, typeId: number | null, start = '2026-11-09', end = '2026-11-11', shownAs: ShownAs = 'absent'): CoverageEvent {
	return { requestId: 1, employeeUid: uid, displayName: uid, typeId, shownAs, status: 'APPROVED', start, end }
}

describe('timelineRows', () => {
	it('lists the whole team, also the people without an absence', () => {
		const rows = timelineRows([absence('bob', 1)], [], 2026, 10, look, [{ uid: 'alice', displayName: 'Alice' }, { uid: 'bob', displayName: 'Bob' }])

		expect(rows.map((row) => [row.uid, row.segments.length])).toEqual([['alice', 0], ['bob', 1]])
	})

	it('keeps uids that are also names of object properties apart', () => {
		const rows = timelineRows([
			absence('constructor', 1),
			absence('__proto__', 1),
			absence('toString', 1),
		], { constructor: [{ date: '2026-11-11', label: 'St. Martin' }] }, 2026, 10, look)

		expect(rows.map((row) => row.uid)).toEqual(['__proto__', 'constructor', 'toString'])
		expect(rows.map((row) => row.segments.length)).toEqual([1, 1, 1])
		expect(rows[1]?.holidays.get('2026-11-11')).toBe('St. Martin')
		expect(rows[2]?.holidays.size).toBe(0)
	})

	it('places an absence by day, clipped to the month', () => {
		const [row] = timelineRows([
			absence('alice', 1, '2026-10-28', '2026-11-02'),
			absence('alice', 1, '2026-11-30', '2026-12-04'),
		], [], 2026, 10, look)

		expect(row?.segments.map(({ first, length }) => ({ first, length }))).toEqual([
			{ first: 0, length: 2 },
			{ first: 29, length: 1 },
		])
	})

	it('clips to the length of the month and leaves out what falls outside it', () => {
		const [row] = timelineRows([
			absence('alice', 1, '2026-02-27', '2026-03-03'),
			absence('alice', 1, '2026-03-02', '2026-03-03'),
			absence('alice', 1, '2026-01-26', '2026-01-30'),
		], [], 2026, 1, look)

		expect(row?.segments.map(({ first, length }) => ({ first, length }))).toEqual([{ first: 26, length: 2 }])
	})

	it('marks an absence that is not approved yet, and says why in the title', () => {
		const [row] = timelineRows([
			absence('alice', 1),
			{ ...absence('alice', 1, '2026-11-16', '2026-11-16'), status: 'PENDING' },
		], [], 2026, 10, look)

		expect(row?.segments.map(({ pending, title }) => ({ pending, title }))).toEqual([
			{ pending: false, title: 'Vacation · Nov 9, 2026 – Nov 11, 2026' },
			{ pending: true, title: 'Vacation · Nov 16, 2026 (Pending)' },
		])
	})

	it('gives the popover the type as shown, the dates and the status until approved', () => {
		const rows = timelineRows([
			absence('alice', 1),
			{ ...absence('alice', 1, '2026-11-16', '2026-11-16'), status: 'PENDING' },
			absence('bob', null, '2026-11-09', '2026-11-11', 'sick'),
			{ ...absence('dave', null), status: 'ESCALATED' },
		], [], 2026, 10, look)

		expect(rows.flatMap((row) => row.segments.map((segment) => segment.details))).toEqual([
			['🌴 Vacation', 'Nov 9, 2026 – Nov 11, 2026'],
			['🌴 Vacation', 'Nov 16, 2026', 'Pending'],
			['🤒 Sick', 'Nov 9, 2026 – Nov 11, 2026'],
			['Absent', 'Nov 9, 2026 – Nov 11, 2026', 'With HR'],
		])
	})

	it('shows a withheld type as Absent, without an icon', () => {
		const [row] = timelineRows([absence('bob', null)], [], 2026, 10, look)

		expect(row?.segments[0]?.icon).toBe('')
		expect(row?.segments[0]?.label).toBe('bob: Absent, Nov 9, 2026 – Nov 11, 2026, Approved')
	})

	it('shows a colleague\'s vacation and sick leave in the colours of their types', () => {
		const rows = timelineRows([
			absence('alice', null, '2026-11-09', '2026-11-11', 'vacation'),
			absence('bob', null, '2026-11-09', '2026-11-11', 'sick'),
		], [], 2026, 10, look)

		expect(rows.map((row) => [row.segments[0]?.icon, row.segments[0]?.color, row.segments[0]?.label])).toEqual([
			['🌴', annual.color, 'alice: Vacation, Nov 9, 2026 – Nov 11, 2026, Approved'],
			['🤒', sick.color, 'bob: Sick, Nov 9, 2026 – Nov 11, 2026, Approved'],
		])
	})
})

describe('timelineLegend', () => {
	it('lists the types on show, then Absent for withheld ones', () => {
		const legend = timelineLegend([absence('bob', null), absence('alice', 2)], [annual, sick], look)

		expect(legend.map(({ label, icon }) => ({ label, icon }))).toEqual([
			{ label: 'Sick leave', icon: '🤒' },
			{ label: 'Absent', icon: '' },
		])
	})

	it('lists Vacation, Sick and Absent for withheld types, once each', () => {
		const legend = timelineLegend([
			absence('dave', null),
			absence('bob', null, undefined, undefined, 'sick'),
			absence('alice', null, undefined, undefined, 'vacation'),
			absence('eve', null, undefined, undefined, 'vacation'),
		], [annual, sick], look)

		expect(legend.map(({ key, label }) => ({ key, label }))).toEqual([
			{ key: 'vacation', label: 'Vacation' },
			{ key: 'sick', label: 'Sick' },
			{ key: 'away', label: 'Absent' },
		])
	})

	it('lists own vacation and a colleague\'s once, as they look the same', () => {
		const legend = timelineLegend([
			absence('robin', 1),
			absence('alice', null, undefined, undefined, 'vacation'),
		], [annual, sick], look)

		expect(legend.map(({ label }) => label)).toEqual(['Vacation'])
	})

	it('keeps a type that only shares its name with another one', () => {
		const ownSick = { id: 3, label: 'Sick', color: '#123456', icon: '🤒' } as LeaveType
		const legend = timelineLegend([
			absence('robin', 3),
			absence('bob', null, undefined, undefined, 'sick'),
		], [annual, sick, ownSick], (event) => event.typeId === 3 ? ownSick : look(event))

		expect(legend.map(({ key }) => key)).toEqual(['3', 'sick'])
	})
})
