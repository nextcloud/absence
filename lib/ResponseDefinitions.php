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
 * @psalm-type AbsenceRequestRecord = array{
 *     id: int,
 *     employeeUid: string,
 *     managerUid: ?string,
 *     typeId: int,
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
 *     disability: bool,
 *     supersedesId: ?int,
 *     createdAt: ?string,
 *     updatedAt: ?string,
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
 *     employeeName: string,
 *     replacementName?: string,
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
 *     employeeName: string,
 *     replacementName?: string,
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
 *     employeeName: string,
 *     replacementName?: string,
 *     decidedByName?: string,
 *     comments: list<AbsenceRequestComment>,
 *     history: list<AbsenceRequestEvent>,
 *     canDecide: bool,
 *     canModify: bool,
 *     attachments: list<AbsenceAttachment>,
 *     canAttach: bool,
 *     balance: ?AbsenceRequestBalance,
 *     coverage?: AbsenceRequestCoverage,
 *     shortNotice: ?AbsenceShortNotice,
 * }
 */
class ResponseDefinitions {
}
