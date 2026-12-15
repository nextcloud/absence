/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { CarryOverPolicy, SettingsKey } from '../types/index.ts'

import { t } from '@nextcloud/l10n'

/** The sections of the settings page, in page order. */
export const SETTINGS_SECTIONS = ['who', 'vacation', 'approvals', 'colleagues', 'sick-leave', 'calendar', 'status', 'emails', 'holidays', 'handbooks', 'other-apps', 'retention', 'leave-types'] as const

export type SettingsSection = typeof SETTINGS_SECTIONS[number]

/**
 * The section a `section` query value names, null when it names none.
 *
 * @param value the query value: a string, or a list when repeated
 */
export function sectionFromQuery(value: unknown): SettingsSection | null {
	return SETTINGS_SECTIONS.find((section) => section === value) ?? null
}

/** The sections that hold settings saved from the page */
export type SavedSection = Exclude<SettingsSection, 'leave-types'>

/** A link of the list of sections */
interface SectionLink {
	id: SettingsSection
	label: string
}

/** A choice of the carry-over select */
export interface CarryOverOption {
	id: CarryOverPolicy
	label: string
}

/** A number field of the approvals section */
export interface ApprovalField {
	key: 'escalation_window_days' | 'reminder_lead_days' | 'max_concurrent_absences' | 'notice_period_days'
	label: string
	max: number
	hint?: string
}

/** A number field of the retention section */
export interface RetentionField {
	key: 'leave_retention_years' | 'former_employee_retention_years'
	label: string
	hint: string
}

// ConfigService::MAX_RETENTION_YEARS
export const MAX_RETENTION_YEARS = 30

// The section each setting is shown in, to flash its check once saved
export const SECTION_OF: Record<SettingsKey, SavedSection> = {
	hr_group: 'who',
	employees_group: 'who',
	default_entitlement: 'vacation',
	carryover_policy: 'vacation',
	carryover_cap: 'vacation',
	carryover_expiry: 'vacation',
	escalation_window_days: 'approvals',
	reminder_lead_days: 'approvals',
	max_concurrent_absences: 'approvals',
	notice_period_days: 'approvals',
	caldav_personal: 'calendar',
	caldav_shared: 'calendar',
	colleagues_see_sick_leave: 'colleagues',
	sick_self_report: 'sick-leave',
	sick_report_days_back: 'sick-leave',
	sick_confirm_days: 'sick-leave',
	sick_alert_weeks: 'sick-leave',
	mail_quote_text: 'emails',
	presence_sync: 'status',
	holidays_everyone_edits: 'holidays',
	handbook_url: 'handbooks',
	hr_handbook_url: 'handbooks',
	leave_retention_years: 'retention',
	former_employee_retention_years: 'retention',
	working_time_apps: 'other-apps',
}

/**
 * Whether a string names a setting.
 *
 * @param key the string to check
 */
export function isSettingsKey(key: string): key is SettingsKey {
	return key in SECTION_OF
}

/**
 * The fixed parts of the settings page: the list of sections, the carry-over
 * choices and the number fields of the approvals and retention sections.
 * Built on call, so the translations are there.
 */
export function settingsTables() {
	const carryOverOptions: CarryOverOption[] = [
		{ id: 'none', label: t('absence', 'No carry-over') },
		{ id: 'capped', label: t('absence', 'Up to a limit') },
		{ id: 'unlimited', label: t('absence', 'Unlimited') },
	]

	const approvalFields: ApprovalField[] = [
		{ key: 'escalation_window_days', label: t('absence', 'Escalate to HR after (working days)'), max: 365 },
		{ key: 'reminder_lead_days', label: t('absence', 'Remind the manager (working days before escalation)'), max: 365 },
		{ key: 'max_concurrent_absences', label: t('absence', 'Too many people off at once (per team)'), max: 9999 },
		{ key: 'notice_period_days', label: t('absence', 'Short notice under (days)'), max: 365, hint: t('absence', '0 switches the warning off.') },
	]

	const retentionFields: RetentionField[] = [
		{
			key: 'leave_retention_years',
			label: t('absence', 'Delete leave after (years)'),
			hint: t('absence', 'Counted from the last day of the leave. Its comments, history and attachments go with it.'),
		},
		{
			key: 'former_employee_retention_years',
			label: t('absence', 'Delete former employees after (years)'),
			hint: t('absence', 'Counted from the contract end date. All their leave, days and contract history go, only the contract dates stay. People without an end date are never deleted.'),
		},
	]

	const sections: SectionLink[] = [
		{ id: 'who', label: t('absence', 'Who is who') },
		{ id: 'vacation', label: t('absence', 'Vacation') },
		{ id: 'approvals', label: t('absence', 'Approvals') },
		{ id: 'colleagues', label: t('absence', 'What colleagues see') },
		{ id: 'sick-leave', label: t('absence', 'Sick leave') },
		{ id: 'calendar', label: t('absence', 'Calendar') },
		{ id: 'status', label: t('absence', 'Status and out-of-office') },
		{ id: 'emails', label: t('absence', 'Emails') },
		{ id: 'holidays', label: t('absence', 'Public holidays') },
		{ id: 'handbooks', label: t('absence', 'Handbooks') },
		{ id: 'other-apps', label: t('absence', 'Other apps') },
		{ id: 'retention', label: t('absence', 'Retention') },
		{ id: 'leave-types', label: t('absence', 'Leave types') },
	]

	return { sections, carryOverOptions, approvalFields, retentionFields }
}
