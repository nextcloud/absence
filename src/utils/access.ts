/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { RouteMeta } from 'vue-router'

// What a route asks of the person opening it
declare module 'vue-router' {
	interface RouteMeta {
		/** For HR only */
		hr?: boolean
		/** Also open to admins, who set the app up before HR exists */
		admin?: boolean
		/** For people with direct reports */
		manager?: boolean
	}
}

/** The part of the session that decides which pages are open */
interface AccessRoles {
	/** Null without a signed-in user */
	uid?: string | null
	isHr?: boolean
	isAdmin?: boolean
	isManager?: boolean
}

/**
 * Whether a route is open to this session. HR pages are for HR, and the
 * settings are also for admins, who set the app up before HR exists.
 *
 * @param meta the route's meta
 * @param session the current session
 */
export function canOpenRoute(meta: RouteMeta, session: AccessRoles): boolean {
	if (meta.manager && !session.isManager) {
		return false
	}
	if (!meta.hr) {
		return true
	}
	return !!session.isHr || (!!meta.admin && !!session.isAdmin)
}

/**
 * Whether this session may change someone's entitlement, and the contract and
 * carry-over rule it follows from: HR may, except their own, which somebody
 * else from HR changes (§5.5).
 *
 * @param session the current session
 * @param uid whose entitlement it is
 */
export function canEditEntitlementOf(session: AccessRoles, uid: string): boolean {
	return !!session.isHr && session.uid !== uid
}

/**
 * Whether this session may open someone's profile, as the server decides it:
 * their own, HR, and the manager of the person (§15.2).
 *
 * @param session the current session
 * @param uid whose profile it is
 * @param managerUid the person's manager, when the page knows it
 */
export function canOpenProfileOf(session: AccessRoles, uid: string, managerUid: string | null = null): boolean {
	return !!session.isHr || session.uid === uid || (managerUid !== null && session.uid === managerUid)
}
