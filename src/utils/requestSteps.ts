/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { NcStepperStep } from '@nextcloud/vue/components/NcStepper'
import type { RequestStatus } from '../types/index.ts'

import { t } from '@nextcloud/l10n'

/**
 * The progress of a request: requested, then its review, then its outcome.
 *
 * @param status the status of the request
 */
export function requestSteps(status: RequestStatus): { steps: NcStepperStep[], current: string } {
	const inReview = status === 'PENDING' || status === 'ESCALATED'
	const outcomes: Partial<Record<RequestStatus, string>> = {
		APPROVED: t('absence', 'Approved'),
		REJECTED: t('absence', 'Declined'),
		CANCELLED: t('absence', 'Cancelled'),
		WITHDRAWAL_PENDING: t('absence', 'Withdrawing'),
	}
	return {
		steps: [
			{ id: 'requested', label: t('absence', 'Requested') },
			{ id: 'review', label: status === 'ESCALATED' ? t('absence', 'With HR') : (inReview ? t('absence', 'In review') : t('absence', 'Reviewed')) },
			{ id: 'outcome', label: outcomes[status] ?? t('absence', 'Approval') },
		],
		current: inReview ? 'review' : 'outcome',
	}
}
