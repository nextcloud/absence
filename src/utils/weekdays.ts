/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { getCanonicalLocale, getFirstDay, t } from '@nextcloud/l10n'

/**
 * Short day names, Monday first, for ISO weekdays 1 to 7.
 */
export function dayNames(): string[] {
	return [t('absence', 'Mon'), t('absence', 'Tue'), t('absence', 'Wed'), t('absence', 'Thu'), t('absence', 'Fri'), t('absence', 'Sat'), t('absence', 'Sun')]
}

/**
 * ISO weekdays (Mon=1) in the order the user's week runs, starting on the
 * first day of the week of their personal settings or locale.
 */
export function weekOrder(): number[] {
	const first = getFirstDay() || 7
	return [0, 1, 2, 3, 4, 5, 6].map((offset) => ((first - 1 + offset) % 7) + 1)
}

/**
 * The weekend of the user's locale as ISO weekdays, Saturday and Sunday
 * where the browser cannot tell.
 */
export function localeWeekend(): Set<number> {
	const intl = new Intl.Locale(getCanonicalLocale())
	const info = typeof intl.getWeekInfo === 'function'
		? intl.getWeekInfo()
		: (intl as Intl.Locale & { weekInfo?: Intl.WeekInfo }).weekInfo
	return new Set(info?.weekend ?? [6, 7])
}

/**
 * Working days the short way, in the order of the user's week: three or more
 * days in a row become a range, so [1, 2, 3, 4] reads "Mon–Thu" and [1, 3, 4]
 * "Mon, Wed, Thu".
 *
 * @param weekdays ISO weekdays, Mon=1
 */
export function formatWeekdays(weekdays: number[]): string {
	const names = dayNames()
	const name = (day: number): string => names[day - 1] ?? ''
	const order = weekOrder()
	const runs: [number, ...number[]][] = []
	for (const day of inWeekOrder([...new Set(weekdays)])) {
		const run = runs.at(-1)
		const last = run?.at(-1)
		if (run && last !== undefined && order.indexOf(last) === order.indexOf(day) - 1) {
			run.push(day)
		} else {
			runs.push([day])
		}
	}
	return runs.flatMap((run) => run.length >= 3
		? [`${name(run[0])}–${name(run[run.length - 1] ?? run[0])}`]
		: run.map(name)).join(', ')
}

/**
 * ISO weekdays in the order of the user's week.
 *
 * @param weekdays ISO weekdays, Mon=1
 */
export function inWeekOrder(weekdays: number[]): number[] {
	const order = weekOrder()
	return [...weekdays].sort((a, b) => order.indexOf(a) - order.indexOf(b))
}
