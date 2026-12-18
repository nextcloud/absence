<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence;

/**
 * The shapes the OCS API answers with, for psalm and the OpenAPI description
 * (`composer run openapi`).
 *
 * @psalm-type AbsenceError = array{message: string}
 *
 * @psalm-type AbsencePersonalSettings = array{
 *     workWeekdays: string,
 *     holidayCountry: string,
 *     holidayRegion: string,
 *     proposedRegion: string,
 *     sickAsOutOfOffice: bool,
 * }
 *
 * @psalm-type AbsenceSession = array{
 *     uid: string,
 *     workWeekdays: string,
 *     holidayCountry: string,
 *     holidayRegion: string,
 *     displayName: string,
 *     isHr: bool,
 *     configured: bool,
 *     isEmployee: bool,
 *     canEditHolidays: bool,
 *     holidaysEveryoneEdits: bool,
 *     isAdmin: bool,
 *     handbookUrl: string,
 *     hrHandbookUrl: string,
 *     isManager: bool,
 *     managerUid: ?string,
 *     managerName: ?string,
 *     pendingApprovals: int,
 *     escalatedCount: int,
 *     maxAttachmentBytes: int,
 *     canReportSick: bool,
 *     sickReports: list<AbsenceUserRef>,
 *     sickReportDaysBack: int,
 * }
 *
 * @psalm-type AbsenceAttachment = array{
 *     id: int,
 *     requestId: int,
 *     uploaderUid: ?string,
 *     name: string,
 *     mime: string,
 *     size: int,
 *     createdAt: ?string,
 * }
 *
 * @psalm-type AbsenceAttachmentDeleted = array{deleted: true}
 *
 * @psalm-type AbsenceReplacement = array{
 *     uid: string,
 *     displayName: string,
 *     firstDay: string,
 *     lastDay: string,
 * }
 *
 * @psalm-type AbsenceRequestDecision = array{
 *     waitingSince: ?string,
 *     availableAfter: ?float,
 *     othersOff: list<string>,
 * }
 *
 * @psalm-type AbsenceRequest = array{
 *     id: int,
 *     employeeUid: string,
 *     managerUid: ?string,
 *     typeId: ?int,
 *     startDate: string,
 *     endDate: string,
 *     workingDays: float,
 *     status: string,
 *     reason: ?string,
 *     replacementUid: ?string,
 *     decidedBy: ?string,
 *     decidedAt: ?string,
 *     decisionComment: ?string,
 *     escalated: bool,
 *     disability: ?bool,
 *     supersedesId: ?int,
 *     createdAt: ?string,
 *     updatedAt: ?string,
 *     openEnded: bool,
 *     employeeName: string,
 *     replacementName?: string,
 *     replacements: list<AbsenceReplacement>,
 *     decidedByName?: string,
 * }
 *
 * @psalm-type AbsenceRequestListItem = array{
 *     id: int,
 *     employeeUid: string,
 *     managerUid: ?string,
 *     typeId: ?int,
 *     startDate: string,
 *     endDate: string,
 *     workingDays: float,
 *     status: string,
 *     reason: ?string,
 *     replacementUid: ?string,
 *     decidedBy: ?string,
 *     decidedAt: ?string,
 *     decisionComment: ?string,
 *     escalated: bool,
 *     disability: ?bool,
 *     supersedesId: ?int,
 *     createdAt: ?string,
 *     updatedAt: ?string,
 *     openEnded: bool,
 *     employeeName: string,
 *     replacementName?: string,
 *     replacements: list<AbsenceReplacement>,
 *     decidedByName?: string,
 *     decision?: AbsenceRequestDecision,
 * }
 *
 * @psalm-type AbsenceRequestCommentRecord = array{
 *     id: int,
 *     requestId: int,
 *     authorUid: string,
 *     body: string,
 *     createdAt: ?string,
 * }
 *
 * @psalm-type AbsenceRequestComment = array{
 *     id: int,
 *     requestId: int,
 *     authorUid: string,
 *     body: string,
 *     createdAt: ?string,
 *     authorName: ?string,
 * }
 *
 * @psalm-type AbsenceRequestEvent = array{
 *     id: int,
 *     requestId: int,
 *     actorUid: ?string,
 *     eventType: string,
 *     detail: ?string,
 *     createdAt: ?string,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceRequestBalance = array{
 *     year: int,
 *     entitlement: float,
 *     used: float,
 *     pending: float,
 *     remaining: float,
 *     available: float,
 *     nextYear: float,
 *     following: ?AbsenceRequestYearBalance,
 * }
 *
 * @psalm-type AbsenceRequestYearBalance = array{
 *     year: int,
 *     used: float,
 *     pending: float,
 *     available: float,
 * }
 *
 * @psalm-type AbsenceShortNotice = array{
 *     days: int,
 *     noticePeriod: int,
 * }
 *
 * @psalm-type AbsenceCoverageEvent = array{
 *     requestId: int,
 *     employeeUid: string,
 *     displayName: string,
 *     typeId: ?int,
 *     shownAs: 'vacation'|'sick'|'absent',
 *     status: string,
 *     start: string,
 *     end: string,
 * }
 *
 * @psalm-type AbsenceRequestCoverage = array{
 *     events: list<AbsenceCoverageEvent>,
 *     byDate: array<string, int>|\stdClass,
 *     maxConcurrent: int,
 *     threshold: int,
 *     conflict: bool,
 *     projectedPeak: int,
 * }
 *
 * @psalm-type AbsenceRequestDetail = array{
 *     id: int,
 *     employeeUid: string,
 *     managerUid: ?string,
 *     typeId: ?int,
 *     startDate: string,
 *     endDate: string,
 *     workingDays: float,
 *     status: string,
 *     reason: ?string,
 *     replacementUid: ?string,
 *     decidedBy: ?string,
 *     decidedAt: ?string,
 *     decisionComment: ?string,
 *     escalated: bool,
 *     disability: ?bool,
 *     supersedesId: ?int,
 *     createdAt: ?string,
 *     updatedAt: ?string,
 *     openEnded: bool,
 *     employeeName: string,
 *     replacementName?: string,
 *     replacements: list<AbsenceReplacement>,
 *     decidedByName?: string,
 *     comments: list<AbsenceRequestComment>,
 *     history: list<AbsenceRequestEvent>,
 *     canDecide: bool,
 *     canModify: bool,
 *     attachments: list<AbsenceAttachment>,
 *     canAttach: bool,
 *     noteProvided: ?bool,
 *     balance: ?AbsenceRequestBalance,
 *     countedDays: ?int,
 *     coverage?: AbsenceRequestCoverage,
 *     shortNotice: ?AbsenceShortNotice,
 *     managerAway: ?array{name: string, until: string},
 * }
 *
 * @psalm-type AbsenceSickToday = array{
 *     requestId: int,
 *     employeeUid: string,
 *     employeeName: string,
 *     typeId: int,
 *     startDate: string,
 *     endDate: string,
 *     openEnded: bool,
 *     hasNote: bool,
 * }
 *
 * @psalm-type AbsenceUserRef = array{uid: string, displayName: string}
 *
 * @psalm-type AbsenceGroup = array{id: string, displayName: string}
 *
 * @psalm-type AbsenceApp = array{id: string, name: string}
 *
 * @psalm-type AbsenceAway = array{away: ?bool}
 *
 * @psalm-type AbsenceCovering = array{
 *     employeeUid: string,
 *     displayName: string,
 *     firstDay: string,
 *     lastDay: string,
 * }
 *
 * @psalm-type AbsenceBalanceRow = array{
 *     year: int,
 *     typeId: int,
 *     typeKey: string,
 *     typeLabel: string,
 *     typeColor: string,
 *     typeIcon: string,
 *     sortOrder: int,
 *     countsAgainstBalance: bool,
 *     entitlementId: ?int,
 *     baseDays: float,
 *     carryOverDays: float,
 *     manualAdjustment: float,
 *     entitlement: ?float,
 *     used: float,
 *     pending: float,
 *     remaining: ?float,
 *     available: ?float,
 *     carryOverExpiring: float,
 *     carryOverExpiryDate: ?string,
 *     usedByMonth?: list<float>,
 * }
 *
 * @psalm-type AbsenceVacationYear = array{
 *     year: int,
 *     baseDays: float,
 *     carriedIn: float,
 *     expired: float,
 *     adjustment: float,
 *     adjustments: list<array{days: float, note: ?string, date: string}>,
 *     used: float,
 *     pending: float,
 *     left: ?float,
 * }
 *
 * @psalm-type AbsenceEmployeeBalance = array{
 *     employeeUid: string,
 *     balances: list<AbsenceBalanceRow>,
 * }
 *
 * @psalm-type AbsenceEmployeeBalanceRow = array{
 *     year: int,
 *     typeId: int,
 *     typeKey: string,
 *     typeLabel: string,
 *     typeColor: string,
 *     typeIcon: string,
 *     sortOrder: int,
 *     countsAgainstBalance: bool,
 *     entitlementId: ?int,
 *     baseDays: float,
 *     carryOverDays: float,
 *     manualAdjustment: float,
 *     entitlement: ?float,
 *     used: float,
 *     pending: float,
 *     remaining: ?float,
 *     available: ?float,
 *     carryOverExpiring: float,
 *     carryOverExpiryDate: ?string,
 *     usedByMonth?: list<float>,
 *     employeeUid: string,
 *     displayName: string,
 * }
 *
 * @psalm-type AbsenceEntitlement = array{
 *     id: int,
 *     employeeUid: string,
 *     year: int,
 *     typeId: int,
 *     baseDays: float,
 *     carryOverDays: float,
 *     manualAdjustment: float,
 *     entitlement: float,
 * }
 *
 * @psalm-type AbsenceEntitlementEvent = array{
 *     id: int,
 *     entitlementId: int,
 *     employeeUid: string,
 *     actorUid: ?string,
 *     field: string,
 *     oldValue: float,
 *     newValue: float,
 *     delta: float,
 *     note: ?string,
 *     createdAt: ?string,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceEntitlementBulkResult = array{affected: int, ownSkipped: bool}
 *
 * @psalm-type AbsenceDefaultPreviewRow = array{
 *     uid: string,
 *     displayName: string,
 *     current: float,
 *     proposed: float,
 *     adjustment: float,
 *     setByHand: bool,
 *     daysPerWeek: float,
 *     start: ?string,
 *     end: ?string,
 * }
 *
 * @psalm-type AbsenceDefaultPreview = array{
 *     year: int,
 *     rows: list<AbsenceDefaultPreviewRow>,
 *     unchanged: int,
 *     ownSkipped: bool,
 * }
 *
 * @psalm-type AbsenceNextYear = array{
 *     year: int,
 *     baseDays: float,
 *     carryOverDays: float,
 *     days: float,
 * }
 *
 * @psalm-type AbsenceProRata = array{
 *     days: float,
 *     fullDays: float,
 *     months: int,
 *     daysPerWeek: float,
 * }
 *
 * @psalm-type AbsenceContractPeriod = array{
 *     from: string,
 *     weekdays: list<int>,
 *     percent: ?int,
 * }
 *
 * @psalm-type AbsenceContract = array{
 *     start: ?string,
 *     end: ?string,
 *     periods: list<AbsenceContractPeriod>,
 * }
 *
 * @psalm-type AbsenceProfileContractChange = array{
 *     field: 'contract',
 *     actor: ?string,
 *     before: AbsenceContract,
 *     after: AbsenceContract,
 *     createdAt: string,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceProfileRegionChange = array{
 *     field: 'region',
 *     actor: ?string,
 *     before: string,
 *     after: string,
 *     createdAt: string,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceProfileManagerChange = array{
 *     field: 'manager',
 *     actor: ?string,
 *     before: list<AbsenceUserRef>,
 *     after: list<AbsenceUserRef>,
 *     createdAt: string,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceCarryOverRule = array{
 *     policy: 'none'|'capped'|'unlimited',
 *     cap: float,
 *     expiry: string,
 * }
 *
 * @psalm-type AbsenceCarryOverRuleOverride = array{
 *     policy: 'none'|'capped'|'unlimited',
 *     cap: ?float,
 *     expiry: string,
 * }
 *
 * @psalm-type AbsenceCarryOverOverride = array{
 *     policy: 'none'|'capped'|'unlimited',
 *     cap: ?float,
 *     expiry: string,
 *     from: int,
 * }
 *
 * @psalm-type AbsenceProfileCarryOver = array{
 *     override: ?AbsenceCarryOverOverride,
 *     company: AbsenceCarryOverRule,
 *     nextRollover: int,
 * }
 *
 * @psalm-type AbsenceProfileCarryOverChange = array{
 *     field: 'carryover',
 *     actor: ?string,
 *     before: ?AbsenceCarryOverOverride,
 *     after: ?AbsenceCarryOverOverride,
 *     createdAt: string,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceProfileEntitlementFigure = array{
 *     year: int,
 *     typeId: int,
 *     typeLabel: string,
 *     figure: 'base_days'|'carry_over_days'|'manual_adjustment',
 *     days: float,
 * }
 *
 * @psalm-type AbsenceProfileEntitlementChange = array{
 *     field: 'entitlement',
 *     actor: ?string,
 *     before: AbsenceProfileEntitlementFigure,
 *     after: AbsenceProfileEntitlementFigure,
 *     createdAt: string,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceProfileChange = AbsenceProfileContractChange|AbsenceProfileRegionChange|AbsenceProfileManagerChange|AbsenceProfileCarryOverChange|AbsenceProfileEntitlementChange
 *
 * @psalm-type AbsenceTimelineProfileEntry = array{
 *     kind: 'profile',
 *     createdAt: string,
 *     actor: ?string,
 *     actorName: ?string,
 *     change: AbsenceProfileChange,
 * }
 *
 * @psalm-type AbsenceTimelineVacationEntry = array{
 *     kind: 'vacation',
 *     createdAt: string,
 *     actor: ?string,
 *     actorName: ?string,
 *     year: int,
 *     typeId: int,
 *     typeLabel: string,
 *     figure: 'base_days'|'carry_over_days'|'manual_adjustment',
 *     oldValue: float,
 *     newValue: float,
 *     note: ?string,
 * }
 *
 * @psalm-type AbsenceTimelineRequestEntry = array{
 *     kind: 'request',
 *     createdAt: string,
 *     actor: ?string,
 *     actorName: ?string,
 *     requestId: int,
 *     eventType: string,
 *     typeLabel: string,
 *     sickness: bool,
 *     startDate: string,
 *     endDate: string,
 *     detail: ?string,
 * }
 *
 * @psalm-type AbsenceTimelineEntry = AbsenceTimelineProfileEntry|AbsenceTimelineVacationEntry|AbsenceTimelineRequestEntry
 *
 * @psalm-type AbsenceRegionSuggestion = array{
 *     code: string,
 *     from: 'locale'|'timezone'|'both',
 * }
 *
 * @psalm-type AbsenceProfile = array{
 *     uid: string,
 *     displayName: string,
 *     self: bool,
 *     canEditContract: bool,
 *     canAdjust: bool,
 *     manager: ?AbsenceUserRef,
 *     timezone: string,
 *     contacts: bool,
 *     regionCode: string,
 *     proposedRegion: string,
 *     suggestedRegion: ?AbsenceRegionSuggestion,
 *     sickAsOutOfOffice: ?bool,
 *     holidays: array{
 *         year: int,
 *         count: int,
 *         upcoming: list<array{date: string, label: string}>,
 *         remaining: int,
 *     },
 *     contract: AbsenceContract,
 *     carryOver: AbsenceProfileCarryOver,
 *     sick: ?array{year: int, days: float, times: int},
 *     nextLeave: ?array{id: int, startDate: string, endDate: string, workingDays: float},
 *     history: ?list<AbsenceProfileChange>,
 * }
 *
 * @psalm-type AbsenceEmployeeRow = array{
 *     uid: string,
 *     displayName: string,
 *     regionCode: string,
 *     proposedRegion: string,
 *     suggestedRegion: ?AbsenceRegionSuggestion,
 *     regionIncomplete: bool,
 *     disabled: bool,
 *     contract: AbsenceContract,
 *     current: ?AbsenceContractPeriod,
 *     manager: ?AbsenceUserRef,
 *     annual: ?AbsenceBalanceRow,
 *     balances: list<AbsenceBalanceRow>,
 *     sickDays: float,
 *     missing: list<'region'|'contract'|'start'|'vacation'>,
 *     partTime: bool,
 *     startsOrLeaves: bool,
 * }
 *
 * @psalm-type AbsenceEmployeeList = array{
 *     year: int,
 *     employeesGroup: string,
 *     employeesGroupName: string,
 *     contacts: bool,
 *     rows: list<AbsenceEmployeeRow>,
 * }
 *
 * @psalm-type AbsenceEmployeesJsonExport = array{json: string, count: int}
 *
 * @psalm-type AbsenceEmployeesJsonChange = array{
 *     user: string,
 *     name: string,
 *     line: ?int,
 *     fields: list<array{field: 'region'|'start'|'end', before: ?string, after: ?string}|array{field: 'contract', before: list<AbsenceContractPeriod>, after: list<AbsenceContractPeriod>}|array{field: 'vacation'|'adjustment', year: int, before: float, after: float, note?: string, stored?: bool}|array{field: 'carryOver', before: ?AbsenceCarryOverRuleOverride, after: ?AbsenceCarryOverRuleOverride}>,
 * }
 *
 * @psalm-type AbsenceMatchCandidate = array{
 *     uid: string,
 *     displayName: string,
 *     score: float,
 * }
 *
 * @psalm-type AbsenceNameMatch = array{
 *     line: string,
 *     status: 'exact'|'close'|'ambiguous'|'missing',
 *     candidates: list<AbsenceMatchCandidate>,
 * }
 *
 * @psalm-type AbsenceBatchChanges = array{
 *     allowance?: array{year: int, days: int},
 *     adjustment?: array{year: int, days: int, note: string, proRata: bool},
 *     region?: string,
 *     carryOver?: array{policy: 'company'|'none'|'capped'|'unlimited', cap?: ?float, expiry?: string},
 * }
 *
 * @psalm-type AbsenceEmployeesJsonPlan = array{
 *     changes: list<AbsenceEmployeesJsonChange>,
 *     unchanged: int,
 *     errors: list<array{line: ?int, entry: ?int, message: string}>,
 *     fingerprint: ?string,
 * }
 *
 * @psalm-type AbsenceRegionReminderPerson = array{
 *     uid: string,
 *     name: string,
 *     code: string,
 *     example: ?string,
 *     remindedAt: ?string,
 * }
 *
 * @psalm-type AbsenceRegionReminder = array{
 *     send: list<AbsenceRegionReminderPerson>,
 *     recent: list<AbsenceRegionReminderPerson>,
 * }
 *
 * @psalm-type AbsenceLeaveType = array{
 *     id: int,
 *     key: string,
 *     label: string,
 *     color: string,
 *     icon: string,
 *     countsAgainstBalance: bool,
 *     requiresApproval: bool,
 *     requiresNote: bool,
 *     requiresReplacement: bool,
 *     employeeRequestable: bool,
 *     hrOnly: bool,
 *     enabled: bool,
 *     sortOrder: int,
 *     parentKey: ?string,
 *     description: string,
 * }
 *
 * @psalm-type AbsenceHoliday = array{
 *     id: int,
 *     region: string,
 *     date: string,
 *     label: string,
 *     recurring: bool,
 *     createdBy: ?string,
 *     updatedBy: ?string,
 * }
 *
 * @psalm-type AbsenceHolidayListed = array{
 *     id: int,
 *     region: string,
 *     date: string,
 *     label: string,
 *     recurring: bool,
 *     createdBy: ?string,
 *     updatedBy: ?string,
 *     createdByName: ?string,
 *     updatedByName: ?string,
 * }
 *
 * @psalm-type AbsenceHolidayDescription = array{
 *     label: string,
 *     date: string,
 *     region: string,
 *     recurring: bool,
 * }
 *
 * @psalm-type AbsenceHolidayAddedChange = array{
 *     action: 'added'|'deleted',
 *     actorUid: ?string,
 *     at: string,
 *     detail: AbsenceHolidayDescription,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceHolidayChangedChange = array{
 *     action: 'changed',
 *     actorUid: ?string,
 *     at: string,
 *     detail: array{before: AbsenceHolidayDescription, after: AbsenceHolidayDescription},
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceHolidayImportedChange = array{
 *     action: 'imported',
 *     actorUid: ?string,
 *     at: string,
 *     detail: array{count: int},
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceHolidayEditorsChange = array{
 *     action: 'everyone_edits'|'hr_edits',
 *     actorUid: ?string,
 *     at: string,
 *     detail: list<empty>,
 *     actorName: ?string,
 * }
 *
 * @psalm-type AbsenceHolidayImport = array{
 *     new: list<AbsenceHolidayDescription>,
 *     existing: int,
 * }
 *
 * @psalm-type AbsenceSettingsValues = array{
 *     hr_group: string,
 *     employees_group: string,
 *     default_entitlement: float,
 *     escalation_window_days: int,
 *     reminder_lead_days: int,
 *     carryover_policy: string,
 *     carryover_cap: float,
 *     carryover_expiry: string,
 *     max_concurrent_absences: int,
 *     notice_period_days: int,
 *     caldav_personal: bool,
 *     caldav_shared: bool,
 *     holidays_everyone_edits: bool,
 *     colleagues_see_sick_leave: bool,
 *     sick_self_report: bool,
 *     sick_report_days_back: int,
 *     sick_confirm_days: int,
 *     sick_alert_weeks: int,
 *     mail_quote_text: bool,
 *     handbook_url: string,
 *     hr_handbook_url: string,
 *     leave_retention_years: int,
 *     former_employee_retention_years: int,
 *     working_time_apps: string,
 *     presence_sync: bool,
 * }
 *
 * @psalm-type AbsenceSettings = array{
 *     values: AbsenceSettingsValues,
 *     groups: list<AbsenceGroup>,
 *     employeesCount: ?int,
 *     apps: list<AbsenceApp>,
 * }
 *
 * @psalm-type AbsenceEmployeesPreview = array{
 *     leaving: array{count: int, names: list<string>},
 *     joining: array{count: int, names: list<string>},
 * }
 *
 * @psalm-type AbsenceCoverage = array{
 *     events: list<AbsenceCoverageEvent>,
 *     byDate: array<string, int>|\stdClass,
 *     maxConcurrent: int,
 *     threshold: int,
 *     conflict: bool,
 * }
 *
 * @psalm-type AbsenceCalendar = array{
 *     events: list<AbsenceCoverageEvent>,
 *     people: list<array{uid: string, displayName: string}>,
 *     holidays: array<string, list<array{date: string, label: string}>>|\stdClass,
 * }
 *
 * @psalm-type AbsenceTrends = array{
 *     byMonth: array<string, float>|\stdClass,
 *     byType: list<array{typeId: int, typeLabel: string, typeColor: string, typeIcon: string, days: float}>,
 *     total: float,
 * }
 *
 * @psalm-type AbsenceSickLeaveReport = array{
 *     year: int,
 *     types: list<array{id: int, key: string, label: string, color: string, icon: string}>,
 *     rows: list<array{employeeUid: string, displayName: string, days: float, episodes: int, longestEpisode: float, lastDate: ?string}>,
 *     totals: array{employees: int, affected: int, days: float, episodes: int},
 * }
 *
 * @psalm-type AbsenceUtilizationRate = array{used: float, entitlement: float, rate: float}
 *
 * @psalm-type AbsenceInsights = array{
 *     year: int,
 *     approval: array{
 *         decided: int,
 *         medianHours: ?float,
 *         p95Hours: ?float,
 *         escalationRate: float,
 *         escalatedCount: int,
 *         needingDecision: int,
 *         perManager: list<array{managerUid: string, name: string, decided: int, escalated: int, medianHours: ?float}>,
 *     },
 *     sickLeave: list<array{employeeUid: string, name: string, absences: int, days: float}>,
 *     utilization: array{
 *         company: AbsenceUtilizationRate,
 *         perTeam: list<array{name: string, used: float, entitlement: float, rate: float}>,
 *         neglected: list<array{employeeUid: string, name: string, lastLeaveDate: ?string, daysSince: ?int}>,
 *     },
 *     liability: array{
 *         outstanding: float,
 *         carryOverExposure: float,
 *         expiryDate: ?string,
 *         perTeam: list<array{name: string, outstanding: float, carryOverExposure: float}>,
 *     },
 * }
 *
 * @psalm-type AbsenceLeaveImport = array{
 *     entries: int,
 *     days: float,
 *     skipped: int,
 *     people: list<array{uid: string, name: string, entries: int, days: float, skipped: int}>,
 *     errors: list<array{entry: int, user: string, message: string}>,
 * }
 */
class ResponseDefinitions {
}
