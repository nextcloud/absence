<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * The operations the app writes to the admin audit log, as `app.entity.action`.
 */
enum Operation: string {
	case RequestCreated = 'absence.request.created';
	case RequestUpdated = 'absence.request.updated';
	case RequestResubmitted = 'absence.request.resubmitted';
	case RequestHrEdited = 'absence.request.hr_edited';
	case RequestApproved = 'absence.request.approved';
	case RequestRejected = 'absence.request.rejected';
	case RequestEscalated = 'absence.request.escalated';
	case RequestCancelled = 'absence.request.cancelled';
	case RequestRestored = 'absence.request.restored';
	case RequestRescheduled = 'absence.request.rescheduled';
	case WithdrawalRequested = 'absence.withdrawal.requested';
	case WithdrawalApproved = 'absence.withdrawal.approved';
	case WithdrawalRejected = 'absence.withdrawal.rejected';
	case CommentAdded = 'absence.comment.added';
	case AttachmentAdded = 'absence.attachment.added';
	case AttachmentRemoved = 'absence.attachment.removed';
	case AttachmentDownloaded = 'absence.attachment.downloaded';
	case RequestsExported = 'absence.requests.exported';
	case BalancesExported = 'absence.balances.exported';
	case RequestsImported = 'absence.requests.imported';
	case LeaveTypeCreated = 'absence.leave_type.created';
	case LeaveTypeUpdated = 'absence.leave_type.updated';
	case LeaveTypeDisabled = 'absence.leave_type.disabled';
	case EntitlementUpdated = 'absence.entitlement.updated';
	case EntitlementsUpdated = 'absence.entitlements.updated';
	case DefaultEntitlementApplied = 'absence.default_entitlement.applied';
	case CarryOverApplied = 'absence.carryover.applied';
	case CarryOverExpired = 'absence.carryover.expired';
	case ContractUpdated = 'absence.contract.updated';
	case CarryOverRuleUpdated = 'absence.carryover_rule.updated';
	case ManagerUpdated = 'absence.manager.updated';
	case RegionUpdated = 'absence.region.updated';
	case RegionChangeApproved = 'absence.region_change.approved';
	case RegionChangeRejected = 'absence.region_change.rejected';
	case RegionReminderSent = 'absence.region_reminder.sent';
	case HolidayAdded = 'absence.holiday.added';
	case HolidayUpdated = 'absence.holiday.updated';
	case HolidayDeleted = 'absence.holiday.deleted';
	case HolidaysImported = 'absence.holidays.imported';
	case HolidayEditorsUpdated = 'absence.holiday_editors.updated';
	case ConfigUpdated = 'absence.config.updated';
	case GroupCreated = 'absence.group.created';
	case WorkingTimeRead = 'absence.working_time.read';
	case RetentionApplied = 'absence.retention.applied';
	case UserDataPurged = 'absence.user_data.purged';

	/**
	 * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
	 * Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $this->value;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
