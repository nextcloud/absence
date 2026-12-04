<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Listener;

use OCA\Absence\Event\LeaveRequestChangedEvent;
use OCA\Absence\Service\PresenceService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Updates the status of the person whose leave changed at once (§10.1), rather
 * than on the next run of the job.
 *
 * @template-implements IEventListener<LeaveRequestChangedEvent>
 */
class LeaveChangedPresenceListener implements IEventListener {
	public function __construct(
		private PresenceService $presence,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof LeaveRequestChangedEvent) {
			return;
		}
		$this->presence->reconcile($event->getAbsence()->userId);
	}
}
