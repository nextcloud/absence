/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Rows and legend of the month timeline (`TeamTimeline`, §15.2).
 */
import type { LeaveTypeLook } from '../stores/leaveTypes.ts'
import type { CoverageEvent, JsonMap, LeaveType, PersonHoliday, ShownAs } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { readableTextColor } from './colors.ts'
import { formatRange } from './dates.ts'
import { labelsByDate } from './holidays.ts'
import { statusMeta } from './status.ts'

/** How an absence shows: its leave type, or what colleagues see when the server withheld it */
type LookUp = (event: Pick<CoverageEvent, 'typeId' | 'shownAs'>) => LeaveTypeLook

/** One absence pill on a person's track */
export interface TimelineSegment {
	requestId: number
	/** Its first day in the month, 0 for the 1st */
	first: number
	/** How many days of the month it covers */
	length: number
	color: string
	textColor: string
	icon: string
	pending: boolean
	title: string
	label: string
	/** The lines of its popover under the person's name: the type as shown, the dates and, until approved, the status */
	details: string[]
}

/** One person with their absences of the month */
export interface TimelineRow {
	uid: string
	name: string
	segments: TimelineSegment[]
	/** Their own public holidays of the month: 'YYYY-MM-DD' to its name */
	holidays: Map<string, string>
}

/** One entry of the legend under the timeline */
interface TimelineLegendItem {
	key: string
	label: string
	color: string
	icon: string
}

const DAY_MS = 86400000

const SHOWN_AS_ORDER: ShownAs[] = ['vacation', 'sick', 'absent']

/**
 * The look of an absence on the timeline: "Absent" has no icon.
 *
 * @param event the absence
 * @param look the leave type store's lookup
 */
function segmentLook(event: Pick<CoverageEvent, 'typeId' | 'shownAs'>, look: LookUp): LeaveTypeLook {
	if (event.typeId === null && event.shownAs === 'absent') {
		return { ...look(event), icon: '' }
	}
	return look(event)
}

/**
 * One row per person, sorted by name, with the absences that fall in the month:
 * the people given, and whoever else has an absence.
 *
 * @param events the absences of the month
 * @param holidays each person's public holidays, by uid
 * @param year the year shown
 * @param month the month shown, 0 for January
 * @param look the leave type store's lookup
 * @param people the people to list also without an absence
 */
export function timelineRows(events: CoverageEvent[], holidays: JsonMap<PersonHoliday[]>, year: number, month: number, look: LookUp, people: { uid: string, displayName: string }[] = []): TimelineRow[] {
	const byUid = new Map<string, TimelineRow>()
	const monthStart = new Date(year, month, 1).getTime()
	const lastIndex = new Date(year, month + 1, 0).getDate() - 1
	const holidaysByUid = new Map(Array.isArray(holidays) ? [] : Object.entries(holidays))
	for (const person of people) {
		byUid.set(person.uid, { uid: person.uid, name: person.displayName, segments: [], holidays: labelsByDate(holidaysByUid.get(person.uid) ?? []) })
	}
	for (const ev of events) {
		let row = byUid.get(ev.employeeUid)
		if (row === undefined) {
			row = {
				uid: ev.employeeUid,
				name: ev.displayName,
				segments: [],
				holidays: labelsByDate(holidaysByUid.get(ev.employeeUid) ?? []),
			}
			byUid.set(ev.employeeUid, row)
		}
		const startIdx = Math.max(0, Math.round((new Date(ev.start + 'T00:00:00').getTime() - monthStart) / DAY_MS))
		const endIdx = Math.min(lastIndex, Math.round((new Date(ev.end + 'T00:00:00').getTime() - monthStart) / DAY_MS))
		if (endIdx < 0 || startIdx > lastIndex) {
			continue
		}
		const type = segmentLook(ev, look)
		const dates = formatRange(ev.start, ev.end)
		const status = statusMeta(ev.status).label
		const pending = ev.status !== 'APPROVED'
		row.segments.push({
			requestId: ev.requestId,
			first: startIdx,
			length: endIdx - startIdx + 1,
			color: type.color,
			textColor: readableTextColor(type.color),
			icon: type.icon,
			pending,
			title: `${type.label} · ${dates}${pending ? ' (' + status + ')' : ''}`,
			// What a screen reader gets instead of position, colour and stripes
			label: t('absence', '{person}: {type}, {dates}, {status}', { person: ev.displayName, type: type.label, dates, status }, undefined, { escape: false, sanitize: false }),
			details: [type.icon ? `${type.icon} ${type.label}` : type.label, dates, ...(pending ? [status] : [])],
		})
	}
	return [...byUid.values()].sort((a, b) => a.name.localeCompare(b.name))
}

/**
 * The leave types on show, in the order of the type list, then "Vacation",
 * "Sick" and "Absent" for absences whose type was withheld. An entry that
 * looks the same as one before it is left out: the type keyed annual is
 * called "Vacation" too.
 *
 * @param events the absences of the month
 * @param types every leave type
 * @param look the leave type store's lookup
 */
export function timelineLegend(events: CoverageEvent[], types: LeaveType[], look: LookUp): TimelineLegendItem[] {
	const ids = new Set(events.map((ev) => ev.typeId))
	const items = types.filter((type) => ids.has(type.id))
		.map((type) => ({ key: String(type.id), label: type.label, color: type.color, icon: type.icon }))
	const shown = new Set(events.filter((ev) => ev.typeId === null).map((ev) => ev.shownAs))
	for (const shownAs of SHOWN_AS_ORDER) {
		if (shown.has(shownAs)) {
			const { label, color, icon } = segmentLook({ typeId: null, shownAs }, look)
			items.push({ key: shownAs === 'absent' ? 'away' : shownAs, label, color, icon })
		}
	}
	return items.filter((item, index) => items.findIndex((other) => other.label === item.label && other.color === item.color && other.icon === item.icon) === index)
}
