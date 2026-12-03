/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { ApiError } from '../types/index.ts'

import { isAxiosError } from '@nextcloud/axios'

/**
 * The message the server answered a failed request with, which is safe to show.
 *
 * @param error what the request threw
 * @return '' when the server sent none, or the request never got an answer
 */
export function serverMessage(error: unknown): string {
	if (!isAxiosError<(Partial<ApiError> & { ocs?: { data?: Partial<ApiError> } }) | undefined>(error)) {
		return ''
	}
	// OCS routes wrap it in their envelope
	const data = error.response?.data
	const message = data?.ocs?.data?.message ?? data?.message
	return typeof message === 'string' ? message : ''
}

/**
 * Whether the server refused the request to this user (403).
 *
 * @param error what the request threw
 */
export function isForbidden(error: unknown): boolean {
	return isAxiosError(error) && error.response?.status === 403
}
