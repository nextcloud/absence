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
 */
class ResponseDefinitions {
}
