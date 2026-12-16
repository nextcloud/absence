/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { n } from '@nextcloud/l10n'

/**
 * The parts of a request row's date line after its dates. The working days
 * only for a type that counts against the balance: next to sick leave or a
 * compensatory day off they read as days taken from the allowance. Unknown or
 * withheld types count as not counting.
 *
 * @param workingDays the working days of the request
 * @param countsAgainstBalance whether its type counts against the balance
 * @param availableAfter what the balance has left once it is approved, on a decision queue
 */
export function rowDetails(workingDays: number, countsAgainstBalance: boolean | undefined, availableAfter?: number | null): string[] {
	if (!countsAgainstBalance) {
		return []
	}
	const parts = [n('absence', '%n working day', '%n working days', workingDays)]
	if (availableAfter !== undefined && availableAfter !== null) {
		parts.push(n('absence', '%n available after', '%n available after', Math.round(availableAfter * 10) / 10))
	}
	return parts
}
