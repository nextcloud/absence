/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Component } from 'vue'
import type { RequestEventType } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import ArrowUpBoldCircleOutline from 'vue-material-design-icons/ArrowUpBoldCircleOutline.vue'
import CalendarCheckOutline from 'vue-material-design-icons/CalendarCheckOutline.vue'
import CalendarPlusOutline from 'vue-material-design-icons/CalendarPlusOutline.vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import CircleSmall from 'vue-material-design-icons/CircleSmall.vue'
import CommentOutline from 'vue-material-design-icons/CommentOutline.vue'
import HandBackLeftOutline from 'vue-material-design-icons/HandBackLeftOutline.vue'
import PalmTree from 'vue-material-design-icons/PalmTree.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import Thermometer from 'vue-material-design-icons/Thermometer.vue'
import TrayArrowDown from 'vue-material-design-icons/TrayArrowDown.vue'
import UndoVariant from 'vue-material-design-icons/UndoVariant.vue'
import Wheelchair from 'vue-material-design-icons/Wheelchair.vue'
import WrenchOutline from 'vue-material-design-icons/WrenchOutline.vue'

/** How an entry of a request's history shows */
export interface RequestEventMeta {
	label: string
	icon: Component
}

/**
 * The label and icon of an entry of a request's history
 *
 * @param type the event type, as the server names it
 */
export function requestEventMeta(type: RequestEventType): RequestEventMeta {
	const map: Record<string, RequestEventMeta> = {
		request_created: { label: t('absence', 'Requested'), icon: CalendarPlusOutline },
		request_imported: { label: t('absence', 'Imported'), icon: TrayArrowDown },
		request_updated: { label: t('absence', 'Edited'), icon: PencilOutline },
		request_edited_superseding: { label: t('absence', 'Edited (needs re-approval)'), icon: PencilOutline },
		request_hr_edited: { label: t('absence', 'Adjusted by HR'), icon: WrenchOutline },
		request_sick_rescheduled: { label: t('absence', 'End of the sick leave moved'), icon: Thermometer },
		disability_changed: { label: t('absence', 'Disability flag changed'), icon: Wheelchair },
		withdrawal_requested: { label: t('absence', 'Withdrawal requested'), icon: UndoVariant },
		request_cancelled: { label: t('absence', 'Cancelled'), icon: Cancel },
		request_restored: { label: t('absence', 'Vacation again'), icon: PalmTree },
		withdrawal_approved: { label: t('absence', 'Withdrawal approved'), icon: UndoVariant },
		request_approved: { label: t('absence', 'Approved'), icon: CalendarCheckOutline },
		request_rejected: { label: t('absence', 'Declined'), icon: HandBackLeftOutline },
		withdrawal_rejected: { label: t('absence', 'Withdrawal declined'), icon: HandBackLeftOutline },
		request_escalated: { label: t('absence', 'With HR'), icon: ArrowUpBoldCircleOutline },
		comment_added: { label: t('absence', 'Comment'), icon: CommentOutline },
	} satisfies Record<RequestEventType, RequestEventMeta>
	return map[type] || { label: type, icon: CircleSmall }
}
