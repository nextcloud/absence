<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\AuditLog\Operation;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Lines for the admin audit log that only go out once the change they describe
 * is saved. A service that saves inside someone else's transaction, like the
 * employees JSON apply (§6.4), cannot know whether it will be committed: its
 * lines wait for {@see flush()} after the outer commit, and {@see discard()}
 * drops them when it is rolled back.
 */
class AuditLog {
	/** @var list<CriticalActionPerformedEvent> */
	private array $pending = [];

	public function __construct(
		private IDBConnection $db,
		private IEventDispatcher $dispatcher,
	) {
	}

	/**
	 * @param array<string, string|int> $parameters named, non-null scalar parameters
	 */
	public function record(Operation $operation, string $message, array $parameters): void {
		$this->pending[] = $operation->event($message, $parameters);
		if (!$this->db->inTransaction()) {
			$this->flush();
		}
	}

	/** Sends the waiting lines, once the transaction they belong to is committed */
	public function flush(): void {
		$events = $this->pending;
		$this->pending = [];
		foreach ($events as $event) {
			$this->dispatcher->dispatchTyped($event);
		}
	}

	/** Drops the waiting lines of a transaction that was rolled back */
	public function discard(): void {
		$this->pending = [];
	}
}
