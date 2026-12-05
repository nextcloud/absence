/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { ChipStatus, CoverageEvent, InitialState, LeaveRequest, LeaveType, ShownAs } from '../types/index.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import api from '../services/api.ts'

/** How a leave type shows: the stored type, or a stand-in for a withheld or unknown one */
export type LeaveTypeLook = Pick<LeaveType, 'label' | 'color' | 'icon'> & Partial<LeaveType>

/** The part of a request that tells whether HR recorded it */
type Typed = Pick<LeaveRequest, 'typeId'>

/** The leave type whose colour and emoji "Vacation" and "Sick" take, by key */
const SHOWN_AS_KEYS = { vacation: 'annual', sick: 'sick' } as const

export const useLeaveTypesStore = defineStore('leaveTypes', () => {
	const leaveTypes = ref<LeaveType[]>(loadState<InitialState['leaveTypes'] | null>('absence', 'leaveTypes', []) || [])

	const enabledLeaveTypes = computed(() => leaveTypes.value.filter((type) => type.enabled))

	/** Types an employee may self-request (excludes HR-recorded types like sick leave). */
	const requestableLeaveTypes = computed(() => leaveTypes.value.filter((type) => type.enabled && type.employeeRequestable))

	/**
	 * @param id the id of a leave type, null when the server withheld it
	 */
	function leaveType(id: number | null | undefined): LeaveTypeLook {
	// A null/undefined id means the server withheld the leave type (neutral
	// shared-calendar visibility): show a generic "Absent" marker, not "Unknown".
	// The marker has to say nothing about *why* somebody is away. A palm tree here
	// was not neutral — it read as a holiday, so a colleague on sick leave was
	// shown sunbathing. Withholding the reason and then inventing a cheerful one
	// is worse than either revealing it or saying nothing.
		if (id === null || id === undefined) {
			return { label: t('absence', 'Absent'), color: '#888', icon: '•' }
		}
		return leaveTypes.value.find((type) => type.id === id) || { label: t('absence', 'Unknown'), color: '#888', icon: '❔' }
	}

	/**
	 * How colleagues see an absence: "Vacation" in the colours of the type keyed
	 * annual, "Sick" in those of the type keyed sick, else a neutral "Absent".
	 *
	 * @param shownAs what the server says colleagues see
	 */
	function shownAsLook(shownAs: ShownAs): LeaveTypeLook {
		if (shownAs === 'absent') {
			return leaveType(null)
		}
		const type = leaveTypes.value.find((candidate) => candidate.key === SHOWN_AS_KEYS[shownAs])
		return {
			label: shownAs === 'vacation' ? t('absence', 'Vacation') : t('absence', 'Sick'),
			color: type?.color ?? '#888',
			icon: type?.icon ?? '',
		}
	}

	/**
	 * How an absence of the timeline shows: its leave type, or what colleagues
	 * see when the server withheld the type.
	 *
	 * @param event the absence
	 */
	function eventLook(event: Pick<CoverageEvent, 'typeId' | 'shownAs'>): LeaveTypeLook {
		return event.typeId === null ? shownAsLook(event.shownAs) : leaveType(event.typeId)
	}

	/**
	 * True when the type is recorded by HR (e.g. sick leave), not self-requested.
	 *
	 * @param request the request to look at
	 */
	function isHrRecorded(request: Typed): boolean {
		// A withheld type (null: the server kept a confidential category to
		// itself) is by definition HR-recorded — confidential types cannot be
		// self-requested.
		if (request.typeId === null || request.typeId === undefined) {
			return true
		}
		return leaveType(request.typeId).employeeRequestable === false
	}

	/**
	 * The status a request's chip shows. HR-recorded leave (sick) has no approval,
	 * so once booked it reads "Recorded" rather than "Approved".
	 *
	 * @param request the request to look at
	 */
	function displayStatus(request: Typed & Pick<LeaveRequest, 'status'>): ChipStatus {
		return isHrRecorded(request) && request.status === 'APPROVED' ? 'RECORDED' : request.status
	}

	/**
	 * Reads every leave type again, the disabled ones included.
	 */
	async function loadLeaveTypes(): Promise<void> {
		leaveTypes.value = await api.listLeaveTypes(false)
	}

	return { leaveTypes, enabledLeaveTypes, requestableLeaveTypes, leaveType, eventLook, isHrRecorded, displayStatus, loadLeaveTypes }
})
