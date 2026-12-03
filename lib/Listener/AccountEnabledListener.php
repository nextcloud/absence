<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Listener;

use OCA\Absence\Service\EmployeeDirectory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserChangedEvent;

/**
 * An account enabled or disabled while the process runs, as in a cron run that
 * goes through many jobs, changes who the active employees are (§2.2): the
 * directory reads the disabled accounts again.
 *
 * @template-implements IEventListener<UserChangedEvent>
 */
class AccountEnabledListener implements IEventListener {
	public function __construct(
		private EmployeeDirectory $directory,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof UserChangedEvent && $event->getFeature() === 'enabled') {
			$this->directory->forgetDisabled();
		}
	}
}
