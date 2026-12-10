<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\Service\AuditLog;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class AuditLogTest extends TestCase {
	/** @var list<string> */
	private array $sent = [];

	private function log(bool $inTransaction): AuditLog {
		$db = $this->createMock(IDBConnection::class);
		$db->method('inTransaction')->willReturn($inTransaction);
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
			$this->sent[] = vsprintf($event->getLogMessage(), $event->getParameters());
		});
		return new AuditLog($db, $dispatcher);
	}

	public function testALineGoesOutAtOnceOutsideATransaction(): void {
		$this->log(false)->record(Operation::ConfigUpdated, 'Saved %s', ['key' => 'a']);

		self::assertSame(['Saved a'], $this->sent);
	}

	public function testInsideATransactionLinesWaitForTheCommit(): void {
		$log = $this->log(true);
		$log->record(Operation::ConfigUpdated, 'Saved %s', ['key' => 'a']);
		$log->record(Operation::ConfigUpdated, 'Saved %s', ['key' => 'b']);
		self::assertSame([], $this->sent);

		$log->flush();

		self::assertSame(['Saved a', 'Saved b'], $this->sent);
	}

	public function testARollbackDropsThem(): void {
		$log = $this->log(true);
		$log->record(Operation::ConfigUpdated, 'Saved %s', ['key' => 'a']);

		$log->discard();
		$log->flush();

		self::assertSame([], $this->sent);
	}
}
