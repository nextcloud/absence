/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveType } from '../types/index.ts'

import { toIso } from './dates.ts'

/** The sick leave type's key, as LeaveType::SICK_KEY */
export const SICK_KEY = 'sick'

/**
 * What the person can report: sick leave itself first, then its categories
 * they may see (child sick leave and so on), in the order HR set.
 *
 * @param types the leave types the person knows
 */
export function reportableSickTypes(types: LeaveType[]): LeaveType[] {
	const sick = types.find((type) => type.key === SICK_KEY && type.enabled)
	if (!sick) {
		return []
	}
	const categories = types
		.filter((type) => type.enabled && type.parentKey === SICK_KEY && !type.hrOnly)
		.sort((a, b) => a.sortOrder - b.sortOrder)
	return [sick, ...categories]
}

/**
 * The first day a report may start: today, or a few days back.
 *
 * @param today the person's today
 * @param daysBack how many days back the setting allows
 */
export function earliestSickDay(today: Date, daysBack: number): string {
	const earliest = new Date(today.getFullYear(), today.getMonth(), today.getDate() - Math.max(0, daysBack))
	return toIso(earliest)
}

/** Whether the person has their doctor's note at hand, or brings it later */
export type NoteChoice = 'now' | 'later'

/**
 * Whether the doctor's note part of the report is done: the person said when
 * they bring it, and attached it when they said they have it.
 *
 * @param choice what the person picked, null before they pick
 * @param hasFile whether a file is attached
 */
export function noteChoiceDone(choice: NoteChoice | null, hasFile: boolean): boolean {
	return choice === 'later' || (choice === 'now' && hasFile)
}
