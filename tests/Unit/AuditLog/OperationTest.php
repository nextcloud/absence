<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\AuditLog;

use OCA\Absence\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OperationTest extends TestCase {
	/** @return iterable<string, array{Operation}> */
	public static function operations(): iterable {
		foreach (Operation::cases() as $operation) {
			yield $operation->value => [$operation];
		}
	}

	#[DataProvider('operations')]
	public function testTheIdentifierIsAppEntityAction(Operation $operation): void {
		self::assertMatchesRegularExpression('/^[a-z][a-z0-9_-]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
	}

	public function testTheEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::LeaveTypeCreated->event('Absence leave type %s created by %s', ['leaveTypeId' => '4', 'actor' => 'hr']);

		self::assertSame('Absence leave type %s created by %s', $event->getLogMessage());
		self::assertSame(['leaveTypeId' => '4', 'actor' => 'hr'], $event->getParameters());
		self::assertSame('Absence leave type 4 created by hr', vsprintf($event->getLogMessage(), $event->getParameters()));
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			self::assertSame('absence.leave_type.created', $event->getOperation());
		}
	}

	public function testNullParametersAreLoggedAsEmptyStrings(): void {
		$event = Operation::LeaveTypeCreated->event('%s by %s', ['actor' => null, 'count' => 3]);

		self::assertSame(['actor' => '', 'count' => 3], $event->getParameters());
	}
}
