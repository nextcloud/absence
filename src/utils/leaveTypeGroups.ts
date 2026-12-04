/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveType } from '../types/index.ts'

/**
 * The type a confidential one is recorded under (§5.7), or null when it is
 * listed on its own: it names no parent, or its parent is not there or
 * disabled.
 *
 * @param type the type to place
 * @param types the types on offer
 */
export function parentType(type: LeaveType, types: LeaveType[]): LeaveType | null {
	if (type.parentKey === null) {
		return null
	}
	return types.find((parent) => parent.key === type.parentKey && parent.enabled) ?? null
}

/**
 * The types picked directly, without those recorded under a parent.
 *
 * @param types the types on offer
 */
export function topLevelTypes(types: LeaveType[]): LeaveType[] {
	return types.filter((type) => parentType(type, types) === null)
}

/**
 * The types recorded under a parent, in the order of the offer.
 *
 * @param parent sick or family leave, usually
 * @param types the types on offer
 */
export function categoriesOf(parent: LeaveType, types: LeaveType[]): LeaveType[] {
	return types.filter((type) => parentType(type, types)?.id === parent.id)
}
