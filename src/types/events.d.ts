/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The events the views talk through, on the Nextcloud event bus.
declare module '@nextcloud/event-bus' {
	interface NextcloudEvents {
		/** Something changed: every open list reloads */
		'absence:refresh': undefined
		/** A request was sent: throw the confetti */
		'absence:celebrate': undefined
	}
}

export {}
