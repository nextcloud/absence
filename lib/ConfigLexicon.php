<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence;

use OCA\Absence\Service\ConfigService;
use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\ILexicon;
use OCP\Config\Lexicon\Strictness;
use OCP\Config\ValueType;

/**
 * Config lexicon for the absence app: the single declaration of every
 * app-config and user-config key with its type, default and documentation.
 *
 * Please add & manage config keys in this file and keep it up to date!
 *
 * {@see ILexicon}
 */
class ConfigLexicon implements ILexicon {
	// Admin settings (§12).
	public const KEY_HR_GROUP = 'hr_group';
	public const KEY_EMPLOYEES_GROUP = 'employees_group';
	public const KEY_DEFAULT_ENTITLEMENT = 'default_entitlement';
	public const KEY_ESCALATION_WINDOW = 'escalation_window_days';
	public const KEY_REMINDER_LEAD = 'reminder_lead_days';
	public const KEY_CARRYOVER_POLICY = 'carryover_policy';
	public const KEY_CARRYOVER_CAP = 'carryover_cap';
	public const KEY_CARRYOVER_EXPIRY = 'carryover_expiry';
	public const KEY_MAX_CONCURRENT = 'max_concurrent_absences';
	public const KEY_NOTICE_PERIOD = 'notice_period_days';
	public const KEY_CALDAV_PERSONAL = 'caldav_personal';
	public const KEY_CALDAV_SHARED = 'caldav_shared';
	public const KEY_COLLEAGUES_SEE_SICK = 'colleagues_see_sick_leave';
	public const KEY_SICK_SELF_REPORT = 'sick_self_report';
	public const KEY_SICK_REPORT_DAYS_BACK = 'sick_report_days_back';
	public const KEY_SICK_CONFIRM_DAYS = 'sick_confirm_days';
	public const KEY_SICK_FOLLOWUP_DAY = 'sick_followup_day';
	public const KEY_SICK_NOTE_CUTOFF = 'sick_note_cutoff';
	public const KEY_SICK_ALERT_WEEKS = 'sick_alert_weeks';
	public const KEY_HOLIDAYS_EVERYONE = 'holidays_everyone_edits';
	public const KEY_HANDBOOK_URL = 'handbook_url';
	public const KEY_HR_HANDBOOK_URL = 'hr_handbook_url';
	public const KEY_MAIL_QUOTE_TEXT = 'mail_quote_text';
	public const KEY_LEAVE_RETENTION = 'leave_retention_years';
	public const KEY_FORMER_EMPLOYEE_RETENTION = 'former_employee_retention_years';
	public const KEY_WORKING_TIME_APPS = 'working_time_apps';
	public const KEY_PRESENCE_SYNC = 'presence_sync';

	// Internal state.
	public const KEY_LAST_ROLLOVER_YEAR = 'last_rollover_year';
	public const KEY_REMINDER_CUTOFF = 'reminder_cutoff';
	public const KEY_WITHDRAWAL_CUTOFF = 'withdrawal_cutoff';
	public const KEY_ESCALATION_DIGEST_DAY = 'escalation_digest_day';
	public const KEY_CARRYOVER_REMINDER_YEAR = 'carryover_reminder_year';

	// The holiday region code each person sets for themselves (§7.2).
	public const KEY_HOLIDAY_COUNTRY = 'holiday_country';
	public const KEY_HOLIDAY_REGION = 'holiday_region';
	public const KEY_HOLIDAY_REGION_PROPOSED = 'holiday_region_proposed';
	public const KEY_REGION_REMINDED_AT = 'region_reminded_at';
	// The person hides their sick leave from colleagues: "Absent" instead of "Sick" (§8).
	public const KEY_SICK_AS_OUT_OF_OFFICE = 'sick_as_out_of_office';
	public const KEY_CARRYOVER_REMINDED_YEAR = 'carryover_reminded_year';
	public const KEY_SICK_ALERTED_ON = 'sick_alerted_on';

	#[\Override]
	public function getStrictness(): Strictness {
		return Strictness::NOTICE;
	}

	#[\Override]
	public function getAppConfigs(): array {
		return [
			new Entry(self::KEY_HR_GROUP, ValueType::STRING, '',
				'Group whose members have the HR role; empty = nobody until an admin chooses one'),
			new Entry(self::KEY_EMPLOYEES_GROUP, ValueType::STRING, '',
				'Group whose members count as employees; empty = every non-guest account'),
			new Entry(self::KEY_DEFAULT_ENTITLEMENT, ValueType::FLOAT, 28.0,
				'Default annual-leave entitlement in working days (a full-time year)'),
			new Entry(self::KEY_ESCALATION_WINDOW, ValueType::INT, 3,
				'Days before an unanswered pending request is escalated to HR', lazy: true),
			new Entry(self::KEY_REMINDER_LEAD, ValueType::INT, 1,
				'Days before escalation that the manager is reminded of a pending request', lazy: true),
			new Entry(self::KEY_CARRYOVER_POLICY, ValueType::STRING, ConfigService::CARRYOVER_CAPPED,
				'Carry-over policy at year end: none, capped or unlimited', lazy: true),
			new Entry(self::KEY_CARRYOVER_CAP, ValueType::FLOAT, 5.0,
				'Maximum days carried over into the new year (capped policy)', lazy: true),
			new Entry(self::KEY_CARRYOVER_EXPIRY, ValueType::STRING, '',
				'Day (MM-DD) in the new year when carried-over days expire; empty = never', lazy: true),
			new Entry(self::KEY_MAX_CONCURRENT, ValueType::INT, 2,
				'Concurrent team absences above which a coverage warning is shown'),
			new Entry(self::KEY_NOTICE_PERIOD, ValueType::INT, 14,
				'Calendar days of advance notice expected for a leave request; one starting sooner is flagged as short notice to the manager and HR (0 disables the warning)', lazy: true),
			new Entry(self::KEY_CALDAV_PERSONAL, ValueType::BOOL, true,
				'Show approved leave in a read-only personal calendar of each employee', lazy: true),
			new Entry(self::KEY_CALDAV_SHARED, ValueType::BOOL, true,
				'Show approved leave of all employees in a read-only team calendar of each employee and HR member', lazy: true),
			new Entry(self::KEY_HOLIDAYS_EVERYONE, ValueType::BOOL, false,
				'Everyone, not only HR, may add, edit and delete public holidays', lazy: true),
			new Entry(self::KEY_HANDBOOK_URL, ValueType::STRING, '',
				'Link to the handbook for everyone (for example a Collectives page); empty hides it', lazy: true),
			new Entry(self::KEY_HR_HANDBOOK_URL, ValueType::STRING, '',
				'Link to the handbook for HR; empty hides it', lazy: true),
			new Entry(self::KEY_COLLEAGUES_SEE_SICK, ValueType::BOOL, true,
				'Colleagues and other apps may see sick leave as "Sick", unless the person hides theirs; off shows it as "Absent" for everyone', lazy: true),
			new Entry(self::KEY_SICK_SELF_REPORT, ValueType::BOOL, false,
				'Employees may report their own sick leave: it is booked at once, without approval, and their manager and HR are told', lazy: true),
			new Entry(self::KEY_SICK_REPORT_DAYS_BACK, ValueType::INT, 2,
				'How many days back employees may report their own sick leave; older days are recorded by HR', lazy: true),
			new Entry(self::KEY_SICK_ALERT_WEEKS, ValueType::INT, 6,
				'Weeks of sick leave within 12 months after which HR and the manager are told, once a year per person; 0 never tells', lazy: true),
			new Entry(self::KEY_SICK_CONFIRM_DAYS, ValueType::INT, 7,
				'Days after which the manager and HR are asked whether sick leave with no end is still going on, and again as often; 0 never asks', lazy: true),
			new Entry(self::KEY_MAIL_QUOTE_TEXT, ValueType::BOOL, true,
				'Quote reasons, decision comments and comments in emails; off sends the summary and the link to the request only', lazy: true),
			new Entry(self::KEY_LEAVE_RETENTION, ValueType::INT, 0,
				'Full years after its end that a leave request is deleted, with its comments, history and attachments; 0 = never', lazy: true),
			new Entry(self::KEY_FORMER_EMPLOYEE_RETENTION, ValueType::INT, 0,
				'Full years after their contract end date that all Absence data of a former employee is deleted; 0 = never', lazy: true),
			new Entry(self::KEY_WORKING_TIME_APPS, ValueType::STRING, '',
				'Comma-separated ids of the apps that may read the working time percentage of employees; empty shares it with none', lazy: true),
			new Entry(self::KEY_PRESENCE_SYNC, ValueType::BOOL, true,
				'Set the user status and out-of-office of people on approved leave, and their working days in their working hours; off removes the statuses and out-of-office the app set'),
			new Entry(self::KEY_LAST_ROLLOVER_YEAR, ValueType::INT, 0,
				'Internal marker: last year already processed by the rollover job', lazy: true),
			new Entry(self::KEY_REMINDER_CUTOFF, ValueType::INT, 0,
				'Internal marker: creation time (Unix time) up to which the reminder job has reminded pending requests', lazy: true),
			new Entry(self::KEY_WITHDRAWAL_CUTOFF, ValueType::INT, 0,
				'Internal marker: withdrawal time (Unix time) up to which the reminder job has handed unanswered withdrawals to HR', lazy: true),
			new Entry(self::KEY_ESCALATION_DIGEST_DAY, ValueType::STRING, '',
				'Internal marker: last day (YYYY-MM-DD, server time) the daily digest of requests waiting for HR was sent', lazy: true),
			new Entry(self::KEY_SICK_FOLLOWUP_DAY, ValueType::STRING, '',
				'Internal marker: the last day the sick leave follow-ups were sent', lazy: true),
			new Entry(self::KEY_SICK_NOTE_CUTOFF, ValueType::INT, 0,
				'Internal marker: sick leave reported before this time (Unix timestamp, a day ago) was reminded of its doctor\'s note', lazy: true),
			new Entry(self::KEY_CARRYOVER_REMINDER_YEAR, ValueType::INT, 0,
				'Internal marker: last year whose carry-over expiry reminder was sent to those on the company setting', lazy: true),
		];
	}

	#[\Override]
	public function getUserConfigs(): array {
		return [
			new Entry(self::KEY_HOLIDAY_COUNTRY, ValueType::STRING, '',
				'Country code for public-holiday detection in the working-day prefill'),
			new Entry(self::KEY_HOLIDAY_REGION, ValueType::STRING, '',
				'Region/state code refining the public-holiday country'),
			new Entry(self::KEY_HOLIDAY_REGION_PROPOSED, ValueType::STRING, '',
				'A region code the person asked for, waiting for HR to approve it (like DE-BY)', lazy: true),
			new Entry(self::KEY_REGION_REMINDED_AT, ValueType::INT, 0,
				'When HR last reminded the person to set their region code (Unix time)', lazy: true),
			new Entry(self::KEY_SICK_AS_OUT_OF_OFFICE, ValueType::BOOL, false,
				'Hide the person\'s sick leave from colleagues and other apps: "Absent" instead of "Sick" in the status, out-of-office, team timeline and team calendar'),
			new Entry(self::KEY_CARRYOVER_REMINDED_YEAR, ValueType::INT, 0,
				'Internal marker: last year the person was reminded of their carry-over expiring, for a carry-over rule of their own', lazy: true),
			new Entry(self::KEY_SICK_ALERTED_ON, ValueType::STRING, '',
				'Internal marker: the day HR and the manager were last told of the long sick leave of the person', lazy: true),
		];
	}
}
