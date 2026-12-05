/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

const { SECTION_OF, SETTINGS_SECTIONS, isSettingsKey, sectionFromQuery, settingsTables } = await import('./settingsSections.ts')

describe('sectionFromQuery', () => {
	it('reads a known section', () => {
		expect(sectionFromQuery('vacation')).toBe('vacation')
		expect(sectionFromQuery('leave-types')).toBe('leave-types')
	})

	it('ignores what is not a section', () => {
		expect(sectionFromQuery(undefined)).toBeNull()
		expect(sectionFromQuery('')).toBeNull()
		expect(sectionFromQuery('nope')).toBeNull()
		expect(sectionFromQuery('toString')).toBeNull()
		expect(sectionFromQuery(['vacation'])).toBeNull()
	})
})

describe('settingsTables', () => {
	it('links the sections in page order, and files every setting under one of them', () => {
		expect(settingsTables().sections.map(({ id }) => id)).toEqual([...SETTINGS_SECTIONS])
		expect(Object.values(SECTION_OF).every((section) => SETTINGS_SECTIONS.includes(section))).toBe(true)
	})
})

describe('isSettingsKey', () => {
	it('knows the settings and nothing else', () => {
		expect(isSettingsKey('hr_group')).toBe(true)
		expect(isSettingsKey('nope')).toBe(false)
	})
})
