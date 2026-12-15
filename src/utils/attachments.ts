/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The `accept` list of an attachment file input: the types the server takes
 * (AttachmentService::ALLOWED_TYPES), by type and by extension, since not
 * every browser knows the type of a HEIC file.
 */
export const ATTACHMENT_ACCEPT = [
	'application/pdf',
	'.pdf',
	'image/jpeg',
	'.jpg',
	'.jpeg',
	'image/png',
	'.png',
	'image/heic',
	'image/heif',
	'.heic',
	'.heif',
	'image/webp',
	'.webp',
].join(',')
