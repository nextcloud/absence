/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Component } from 'vue'
import type { ChipStatus, RequestStatus } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import ArrowUpBoldCircleOutline from 'vue-material-design-icons/ArrowUpBoldCircleOutline.vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import CircleSmall from 'vue-material-design-icons/CircleSmall.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import HandBackLeftOutline from 'vue-material-design-icons/HandBackLeftOutline.vue'
import UndoVariant from 'vue-material-design-icons/UndoVariant.vue'

/** How a request status shows */
interface StatusMeta {
	label: string
	/** NcChip variant carrying the status colour */
	variant: 'secondary' | 'tertiary' | 'error' | 'warning' | 'success'
	icon: Component
}

/** Every status a request can have, in the order of its life */
export const STATUSES: RequestStatus[] = ['PENDING', 'ESCALATED', 'WITHDRAWAL_PENDING', 'APPROVED', 'REJECTED', 'CANCELLED']

/**
 * Visual metadata for a request status (spec §15.4).
 * `variant` picks the matching NcChip colour; NcChip has no info variant, so a
 * recorded entry uses the primary-tinted secondary one.
 *
 * @param status the status, as the server names it
 */
export function statusMeta(status: ChipStatus | string): StatusMeta {
	switch (status) {
		case 'PENDING':
			return { label: t('absence', 'Pending'), variant: 'warning', icon: ClockOutline }
		case 'ESCALATED':
			return { label: t('absence', 'With HR'), variant: 'warning', icon: ArrowUpBoldCircleOutline }
		case 'APPROVED':
			return { label: t('absence', 'Approved'), variant: 'success', icon: CheckCircleOutline }
		case 'REJECTED':
			return { label: t('absence', 'Declined'), variant: 'error', icon: HandBackLeftOutline }
		case 'CANCELLED':
			return { label: t('absence', 'Cancelled'), variant: 'tertiary', icon: Cancel }
		case 'RECORDED':
			return { label: t('absence', 'Recorded'), variant: 'secondary', icon: FolderOutline }
		case 'WITHDRAWAL_PENDING':
			return { label: t('absence', 'Withdrawal pending'), variant: 'warning', icon: UndoVariant }
		default:
			return { label: status, variant: 'tertiary', icon: CircleSmall }
	}
}
