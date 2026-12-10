/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { filterQuery, managerOptions, regionOptions } from './peopleFilter.ts'

describe('managerOptions', () => {
	it('lists each manager once, by name, and leaves out deleted accounts', () => {
		const mia = { uid: 'mia', displayName: 'Mia' }
		const ben = { uid: 'ben', displayName: 'Ben' }
		expect(managerOptions([{ manager: mia }, { manager: null }, { manager: ben }, { manager: mia }, { manager: { uid: '', displayName: '' } }]))
			.toEqual([ben, mia])
	})
})

describe('regionOptions', () => {
	it('puts each country before its regions, also when nobody is in the country alone', () => {
		expect(regionOptions([{ regionCode: 'DE-BY' }, { regionCode: '' }, { regionCode: 'FR' }, { regionCode: 'DE-BE' }, { regionCode: 'DE-BY' }]))
			.toEqual(['DE', 'DE-BE', 'DE-BY', 'FR'])
	})
})

describe('filterQuery', () => {
	it('keeps only what filters something', () => {
		expect(filterQuery({ group: '', manager: null, region: 'DE', typeId: 3, status: undefined })).toEqual({ region: 'DE', typeId: '3' })
	})
})
