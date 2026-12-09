<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Migration;

use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Migration\SeedCompensatoryLeaveType;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class SeedCompensatoryLeaveTypeTest extends TestCase {
	/**
	 * @param list<LeaveType> $existing
	 * @return list<LeaveType> what the step inserted
	 */
	private function seed(array $existing): array {
		$mapper = $this->createMock(LeaveTypeMapper::class);
		$mapper->method('findAll')->willReturn($existing);
		$inserted = [];
		$mapper->method('insert')->willReturnCallback(static function (LeaveType $type) use (&$inserted): LeaveType {
			$inserted[] = $type;
			return $type;
		});
		(new SeedCompensatoryLeaveType($mapper))->run($this->createMock(IOutput::class));
		return $inserted;
	}

	private function type(string $key, int $sortOrder): LeaveType {
		$type = new LeaveType();
		$type->setKey($key);
		$type->setSortOrder($sortOrder);
		return $type;
	}

	public function testAddsATypeOffTheBalanceThatAsksWhatItMakesUpFor(): void {
		$inserted = $this->seed([$this->type('annual', 0), $this->type('caregiver', 9)]);

		self::assertCount(1, $inserted);
		$type = $inserted[0];
		self::assertSame('compensatory', $type->getKey());
		self::assertFalse($type->getCountsAgainstBalance());
		self::assertTrue($type->getRequiresNote());
		self::assertTrue($type->getRequiresApproval());
		self::assertTrue($type->getEmployeeRequestable());
		// after the existing types
		self::assertSame(10, $type->getSortOrder());
	}

	public function testLeavesAnExistingOneAlone(): void {
		// every update runs the step: a type HR renamed or disabled stays as it is
		$own = $this->type('compensatory', 3);
		$own->setLabel('Freizeitausgleich');
		$own->setEnabled(false);

		self::assertSame([], $this->seed([$this->type('annual', 0), $own]));
	}
}
