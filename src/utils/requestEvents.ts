/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { RequestEventType } from '../types/index.ts'

import { t } from '@nextcloud/l10n'

/** How an entry of a request's history shows */
export interface RequestEventMeta {
	label: string
	icon: string
}

/**
 * The label and icon of an entry of a request's history
 *
 * @param type the event type, as the server names it
 */
export function requestEventMeta(type: RequestEventType): RequestEventMeta {
	const map: Record<string, RequestEventMeta> = {
		request_created: { label: t('absence', 'Requested'), icon: '📝' },
		request_imported: { label: t('absence', 'Imported'), icon: '📥' },
		request_updated: { label: t('absence', 'Edited'), icon: '✏️' },
		request_edited_superseding: { label: t('absence', 'Edited (needs re-approval)'), icon: '✏️' },
		request_hr_edited: { label: t('absence', 'Adjusted by HR'), icon: '🛠️' },
		request_sick_rescheduled: { label: t('absence', 'End of the sick leave moved'), icon: '🤒' },
		disability_changed: { label: t('absence', 'Disability flag changed'), icon: '♿' },
		withdrawal_requested: { label: t('absence', 'Withdrawal requested'), icon: '↩️' },
		request_cancelled: { label: t('absence', 'Cancelled'), icon: '🚫' },
		request_restored: { label: t('absence', 'Vacation again'), icon: '🌴' },
		withdrawal_approved: { label: t('absence', 'Withdrawal approved'), icon: '↩️' },
		request_approved: { label: t('absence', 'Approved'), icon: '✅' },
		request_rejected: { label: t('absence', 'Declined'), icon: '✋' },
		withdrawal_rejected: { label: t('absence', 'Withdrawal declined'), icon: '✋' },
		request_escalated: { label: t('absence', 'With HR'), icon: '⏫' },
		comment_added: { label: t('absence', 'Comment'), icon: '💬' },
	} satisfies Record<RequestEventType, RequestEventMeta>
	return map[type] || { label: type, icon: '•' }
}
