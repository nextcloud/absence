/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { canEditEntitlementOf, canOpenProfileOf, canOpenRoute } from './access.ts'

describe('canOpenRoute', () => {
	it('opens ordinary pages to everyone', () => {
		expect(canOpenRoute({}, { isHr: false, isAdmin: false })).toBe(true)
	})

	it('keeps HR pages for HR', () => {
		expect(canOpenRoute({ hr: true }, { isHr: true })).toBe(true)
		expect(canOpenRoute({ hr: true }, { isHr: false })).toBe(false)
		expect(canOpenRoute({ hr: true }, { uid: null })).toBe(false)
	})

	it('lets an admin who is not HR into the settings, and nowhere else in HR', () => {
		const admin = { isHr: false, isAdmin: true }
		expect(canOpenRoute({ hr: true, admin: true }, admin)).toBe(true)
		expect(canOpenRoute({ hr: true }, admin)).toBe(false)
	})

	it('keeps the team list for managers, HR included only when they manage', () => {
		expect(canOpenRoute({ manager: true }, { isManager: true })).toBe(true)
		expect(canOpenRoute({ manager: true }, { isManager: false, isHr: true })).toBe(false)
	})
})

describe('canEditEntitlementOf', () => {
	it('lets HR change somebody else\'s days', () => {
		expect(canEditEntitlementOf({ uid: 'alice', isHr: true }, 'bob')).toBe(true)
	})

	it('leaves the days of an HR member to somebody else from HR', () => {
		expect(canEditEntitlementOf({ uid: 'alice', isHr: true }, 'alice')).toBe(false)
	})

	it('never lets anybody else change days', () => {
		expect(canEditEntitlementOf({ uid: 'alice', isHr: false }, 'bob')).toBe(false)
		expect(canEditEntitlementOf({ uid: null }, 'bob')).toBe(false)
	})
})

describe('canOpenProfileOf', () => {
	it('opens your own profile and, for HR, everybody\'s', () => {
		expect(canOpenProfileOf({ uid: 'kenji' }, 'kenji')).toBe(true)
		expect(canOpenProfileOf({ uid: 'ingrid', isHr: true }, 'kenji')).toBe(true)
	})

	it('opens a report\'s profile to their manager only', () => {
		expect(canOpenProfileOf({ uid: 'daniel', isManager: true }, 'kenji', 'daniel')).toBe(true)
		expect(canOpenProfileOf({ uid: 'daniel', isManager: true }, 'kenji', 'lena')).toBe(false)
		expect(canOpenProfileOf({ uid: 'daniel', isManager: true }, 'kenji')).toBe(false)
	})
})
