/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { ChipStatus, RequestStatus } from '../types/index.ts'

import { t } from '@nextcloud/l10n'

/** How a request status shows */
interface StatusMeta {
	label: string
	/** NcChip variant carrying the status colour */
	variant: 'secondary' | 'tertiary' | 'error' | 'warning' | 'success'
	icon: string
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
			return { label: t('absence', 'Pending'), variant: 'warning', icon: '⏳' }
		case 'ESCALATED':
			return { label: t('absence', 'With HR'), variant: 'warning', icon: '⏫' }
		case 'APPROVED':
			return { label: t('absence', 'Approved'), variant: 'success', icon: '✅' }
		case 'REJECTED':
			return { label: t('absence', 'Declined'), variant: 'error', icon: '✋' }
		case 'CANCELLED':
			return { label: t('absence', 'Cancelled'), variant: 'tertiary', icon: '🚫' }
		case 'RECORDED':
			return { label: t('absence', 'Recorded'), variant: 'secondary', icon: '🗂️' }
		case 'WITHDRAWAL_PENDING':
			return { label: t('absence', 'Withdrawal pending'), variant: 'warning', icon: '↩️' }
		default:
			return { label: status, variant: 'tertiary', icon: '•' }
	}
}
