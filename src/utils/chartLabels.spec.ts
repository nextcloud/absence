/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { labelStep } from './chartLabels.ts'

const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

describe('labelStep', () => {
	it.each([
		['every month when there is room', months, 50, 1],
		['every other month when they would run into each other', months, 20, 2],
		['every third month when even closer', months, 12, 3],
		['fewer of longer labels', ['2024', '2025', '2026'], 30, 2],
		['fewer of longer month names', ['sept.', 'oct.'], 30, 2],
	])('labels %s', (_case, labels, spacing, step) => {
		expect(labelStep(labels, spacing)).toBe(step)
	})

	it('labels a single point', () => {
		expect(labelStep(['Jan'], 0)).toBe(1)
	})
})
