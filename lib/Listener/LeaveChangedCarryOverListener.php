<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Listener;

use OCA\Absence\Event\LeaveRequestChangedEvent;
use OCA\Absence\Service\EntitlementService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Leave of last year changes what is left of it, and so what was carried into
 * this year (§6.2): recompute it at once.
 *
 * @template-implements IEventListener<LeaveRequestChangedEvent>
 */
class LeaveChangedCarryOverListener implements IEventListener {
	public function __construct(
		private EntitlementService $entitlements,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof LeaveRequestChangedEvent) {
			return;
		}
		// Leave counts in the year it starts in, an edit could move it out of one
		$years = [(int)substr($event->getAbsence()->startDate, 0, 4)];
		$previous = $event->getPreviousAbsence();
		if ($previous !== null) {
			$years[] = (int)substr($previous->startDate, 0, 4);
		}
		foreach (array_unique($years) as $year) {
			$this->entitlements->refreshCarryOver($event->getAbsence()->userId, $year);
		}
	}
}
