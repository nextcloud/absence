/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Kinds and months of someone's timeline (`ProfileTimelineDialog`, §6.4a).
 */
import type { Component } from 'vue'
import type { TimelineEntry } from '../types/index.ts'

import { getCanonicalLocale, n, t } from '@nextcloud/l10n'
import AccountSupervisorOutline from 'vue-material-design-icons/AccountSupervisorOutline.vue'
import BriefcaseOutline from 'vue-material-design-icons/BriefcaseOutline.vue'
import CalendarEditOutline from 'vue-material-design-icons/CalendarEditOutline.vue'
import CalendarSync from 'vue-material-design-icons/CalendarSync.vue'
import CircleSmall from 'vue-material-design-icons/CircleSmall.vue'
import MapMarkerOutline from 'vue-material-design-icons/MapMarkerOutline.vue'
import MinusCircleOutline from 'vue-material-design-icons/MinusCircleOutline.vue'
import PlusCircleOutline from 'vue-material-design-icons/PlusCircleOutline.vue'
import { formatRange } from './dates.ts'
import { formatNumber } from './locale.ts'
import { describeProfileChange } from './profileHistory.ts'
import { requestEventMeta } from './requestEvents.ts'

const profileIcons: Record<string, Component> = {
	contract: BriefcaseOutline,
	region: MapMarkerOutline,
	manager: AccountSupervisorOutline,
	carryover: CalendarSync,
	entitlement: CalendarEditOutline,
}

/** The entries of one month, newest first */
export interface TimelineMonth {
	/** 'YYYY-MM' */
	key: string
	label: string
	entries: TimelineEntry[]
}

/** What HR filter the timeline by */
export type TimelineCategory = 'absences' | 'sickness' | 'days' | 'contract' | 'profile'

/** The filters, in the order they are offered */
export function timelineCategories(): { id: TimelineCategory, label: string }[] {
	return [
		{ id: 'absences', label: t('absence', 'Absences') },
		{ id: 'sickness', label: t('absence', 'Sickness') },
		{ id: 'days', label: t('absence', 'Vacation days') },
		{ id: 'contract', label: t('absence', 'Contract') },
		{ id: 'profile', label: t('absence', 'Profile') },
	]
}

/**
 * The filter an entry falls under
 *
 * @param entry the entry
 */
export function timelineCategory(entry: TimelineEntry): TimelineCategory {
	if (entry.kind === 'profile') {
		if (entry.change.field === 'entitlement') {
			return 'days'
		}
		return entry.change.field === 'contract' ? 'contract' : 'profile'
	}
	if (entry.kind === 'vacation') {
		return 'days'
	}
	return entry.sickness ? 'sickness' : 'absences'
}

/**
 * The icon of an entry
 *
 * @param entry the entry
 */
export function timelineIcon(entry: TimelineEntry): Component {
	if (entry.kind === 'profile') {
		return profileIcons[entry.change.field] ?? CircleSmall
	}
	if (entry.kind === 'vacation') {
		return entry.newValue < entry.oldValue ? MinusCircleOutline : PlusCircleOutline
	}
	return requestEventMeta(entry.eventType).icon
}

/**
 * What happened, as one sentence
 *
 * @param entry the entry
 */
export function timelineSentence(entry: TimelineEntry): string {
	const options = { escape: false, sanitize: false }
	if (entry.kind === 'profile') {
		return describeProfileChange(entry.change)
	}
	if (entry.kind === 'vacation') {
		const values = { year: String(entry.year), before: formatNumber(entry.oldValue), after: formatNumber(entry.newValue) }
		switch (entry.figure) {
			case 'base_days': return n('absence', 'Base days of {year} changed from {before} to {after} day', 'Base days of {year} changed from {before} to {after} days', entry.newValue, values, options)
			case 'carry_over_days': return n('absence', 'Carry-over into {year} changed from {before} to {after} day', 'Carry-over into {year} changed from {before} to {after} days', entry.newValue, values, options)
			default: return n('absence', 'Adjusted {year} from {before} to {after} day', 'Adjusted {year} from {before} to {after} days', entry.newValue, values, options)
		}
	}
	return t('absence', '{event}: {type}, {dates}', {
		event: requestEventMeta(entry.eventType).label,
		type: entry.typeLabel || t('absence', 'Leave'),
		dates: formatRange(entry.startDate, entry.endDate),
	}, undefined, options)
}

/**
 * The entries of a category, month by month, newest first
 *
 * @param entries the timeline, newest first
 * @param category the category to keep, all of them when null
 */
export function timelineByMonth(entries: TimelineEntry[], category: TimelineCategory | null): TimelineMonth[] {
	const months: TimelineMonth[] = []
	for (const entry of entries) {
		if (category !== null && timelineCategory(entry) !== category) {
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

/** A month of the year in the month rail */
export interface TimelineRailMonth {
	/** 'YYYY-MM' */
	key: string
	/** Short name, like 'Dec' */
	label: string
	count: number
}

/**
 * Every month of the year, oldest first, with how many entries each has
 *
 * @param months the months with entries
 * @param year the year shown
 */
export function timelineRail(months: TimelineMonth[], year: number): TimelineRailMonth[] {
	const counts = new Map(months.map((month) => [month.key, month.entries.length]))
	return Array.from({ length: 12 }, (_, index) => {
		const key = `${year}-${String(index + 1).padStart(2, '0')}`
		const label = new Date(`${key}-01T12:00:00`).toLocaleDateString(getCanonicalLocale(), { month: 'short' })
		return { key, label, count: counts.get(key) ?? 0 }
	})
}
