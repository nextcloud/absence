/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { LeaveRequest } from '../types/index.ts'

/** Which requests a list shows: the ones in force, or only the cancelled ones */
export type RequestListView = 'active' | 'cancelled'

/**
 * The requests of a view, in their order.
 *
 * @param requests the requests, in the order to show them
 * @param view the view
 */
export function shownRequests<T extends Pick<LeaveRequest, 'status'>>(requests: T[], view: RequestListView): T[] {
	return requests.filter((request) => (request.status === 'CANCELLED') === (view === 'cancelled'))
}
