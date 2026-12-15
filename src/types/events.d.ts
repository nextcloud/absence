/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { UserRef } from './common.ts'

// The window events the views and the app shell talk through.
declare global {
	interface WindowEventMap {
		/** Something changed: every open list reloads */
		'absence:refresh': CustomEvent<undefined>
		/**
		 * A request was approved or declined from the sidebar. Cancelable: the view
		 * that lists it calls preventDefault() when it takes the sidebar on itself.
		 */
		'absence:decided': CustomEvent<number>
		/** A request was sent: throw the confetti */
		'absence:celebrate': CustomEvent<undefined>
		/** Open the form for a new request */
		'absence:open-new': CustomEvent<undefined>
		/** Open the form HR records an absence with, for this person when there is one */
		'absence:open-record': CustomEvent<UserRef | undefined>
	}
}
