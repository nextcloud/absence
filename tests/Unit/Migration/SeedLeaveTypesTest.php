<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Migration;

use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Migration\SeedLeaveTypes;
use OCP\AppFramework\Db\Entity;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class SeedLeaveTypesTest extends TestCase {
	public function testANewInstallCallsTheAnnualTypeVacation(): void {
		$mapper = $this->createMock(LeaveTypeMapper::class);
		$mapper->method('countAll')->willReturn(0);
		$labels = [];
		$mapper->method('insert')->willReturnCallback(static function (Entity $type) use (&$labels): Entity {
			self::assertInstanceOf(LeaveType::class, $type);
			$labels[$type->getKey()] = $type->getLabel();
			return $type;
		});

		(new SeedLeaveTypes($mapper))->run($this->createMock(IOutput::class));

		self::assertSame(['annual' => 'Vacation', 'sick' => 'Sick leave', 'unpaid' => 'Unpaid leave', 'special' => 'Special leave'], $labels);
	}
}
