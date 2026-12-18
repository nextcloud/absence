/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Kinds and months of someone's timeline (`ProfileTimelineDialog`, §6.4a).
 */
import type { TimelineEntry } from '../types/index.ts'

import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { figureLabel } from './profileHistory.ts'
import { requestEventMeta } from './requestEvents.ts'

/** A kind of entry one can filter the timeline by */
export interface TimelineTypeOption {
	id: string
	label: string
	icon: string
	count: number
}

/** The entries of one month, newest first */
export interface TimelineMonth {
	/** 'YYYY-MM' */
	key: string
	label: string
	entries: TimelineEntry[]
}

/**
 * What kind of event an entry is: the profile field, the figure of the
 * vacation days, or the event of the request
 *
 * @param entry the entry
 */
export function timelineType(entry: TimelineEntry): string {
	if (entry.kind === 'profile') {
		return entry.change.field
	}
	return entry.kind === 'vacation' ? entry.figure : entry.eventType
}

/**
 * The label and icon of a kind of event
 *
 * @param type a profile field, a vacation figure or a request event type
 */
export function timelineTypeMeta(type: string): { label: string, icon: string } {
	switch (type) {
		case 'contract': return { label: t('absence', 'Contract'), icon: '🗂️' }
		case 'region': return { label: t('absence', 'Public holiday region'), icon: '📍' }
		case 'manager': return { label: t('absence', 'Manager'), icon: '👥' }
		case 'carryover': return { label: t('absence', 'Carry-over rule'), icon: '🔁' }
		case 'base_days': return { label: figureLabel(type), icon: '📅' }
		case 'carry_over_days': return { label: figureLabel(type), icon: '⏩' }
		case 'manual_adjustment': return { label: figureLabel(type), icon: '➕' }
		default: return requestEventMeta(type as Parameters<typeof requestEventMeta>[0])
	}
}

/**
 * The kinds of event the entries have, with how many of each, by label
 *
 * @param entries the timeline
 */
export function timelineTypeOptions(entries: TimelineEntry[]): TimelineTypeOption[] {
	const counts = new Map<string, number>()
	for (const entry of entries) {
		const type = timelineType(entry)
		counts.set(type, (counts.get(type) ?? 0) + 1)
	}
	return [...counts].map(([id, count]) => ({ id, count, ...timelineTypeMeta(id) }))
		.sort((a, b) => a.label.localeCompare(b.label, getCanonicalLocale()))
}

/**
 * The entries of the chosen kinds, month by month, newest first
 *
 * @param entries the timeline, newest first
 * @param types the kinds to keep, all of them when empty
 */
export function timelineByMonth(entries: TimelineEntry[], types: string[]): TimelineMonth[] {
	const months: TimelineMonth[] = []
	for (const entry of entries) {
		if (types.length && !types.includes(timelineType(entry))) {
			continue
		}
		const key = entry.createdAt.slice(0, 7)
		let month = months.at(-1)
		if (month?.key !== key) {
			const label = new Date(`${key}-01T12:00:00`).toLocaleDateString(getCanonicalLocale(), { month: 'long', year: 'numeric' })
			month = { key, label, entries: [] }
			months.push(month)
		}
		month.entries.push(entry)
	}
	return months
}
