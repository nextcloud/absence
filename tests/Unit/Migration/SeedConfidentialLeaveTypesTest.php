<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Migration;

use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Migration\SeedConfidentialLeaveTypes;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class SeedConfidentialLeaveTypesTest extends TestCase {
	private function existingType(string $key, int $sortOrder = 0): LeaveType {
		$type = new LeaveType();
		$type->setKey($key);
		$type->setSortOrder($sortOrder);
		return $type;
	}

	public function testSeedsTheConfidentialTypesAsHrOnlyAndFamilyLeaveLikeSickLeave(): void {
		$mapper = $this->createMock(LeaveTypeMapper::class);
		$mapper->method('findAll')->willReturn([$this->existingType('annual', 0), $this->existingType('sick', 1)]);
		$inserted = [];
		$mapper->method('insert')->willReturnCallback(static function (LeaveType $t) use (&$inserted): LeaveType {
			$inserted[] = $t;
			return $t;
		});

		(new SeedConfidentialLeaveTypes($mapper))->run($this->createMock(IOutput::class));

		self::assertSame(['family', 'maternity', 'work_prohibition', 'doctors_note', 'parental', 'child_sick', 'caregiver'], array_map(
			static fn (LeaveType $t): string => $t->getKey(),
			$inserted,
		));
		foreach ($inserted as $type) {
			// Family leave is the parent, shown like sick leave, and what is nested
			// under it is HR-only; the categories of sick leave are seen by the
			// person and their manager too.
			self::assertSame(in_array($type->getKey(), ['maternity', 'parental', 'caregiver'], true), $type->getHrOnly());
			self::assertFalse($type->getEmployeeRequestable());
			self::assertFalse($type->getRequiresApproval());
			self::assertFalse($type->getCountsAgainstBalance());
		}
		$workProhibition = $inserted[2];
		self::assertSame(['Work prohibition (pregnancy)', '🤰', SeedConfidentialLeaveTypes::WORK_PROHIBITION_DESCRIPTION], [$workProhibition->getLabel(), $workProhibition->getIcon(), $workProhibition->getDescription()]);
		// Appended after the existing types, not interleaved.
		self::assertSame([2, 3, 4, 5, 6, 7, 8], array_map(
			static fn (LeaveType $t): int => $t->getSortOrder(),
			$inserted,
		));
	}

	public function testIsIdempotentPerKey(): void {
		// Re-running (every upgrade does) must not duplicate, and must not
		// recreate or change a type HR deliberately customised or disabled. An
		// install from before family leave only receives what is missing.
		$maternity = $this->existingType('maternity', 0);
		$maternity->setLabel('Mutterschutz');
		$maternity->setEnabled(false);
		$mapper = $this->createMock(LeaveTypeMapper::class);
		$mapper->method('findAll')->willReturn([
			$maternity,
			$this->existingType('work_prohibition', 1),
			$this->existingType('doctors_note', 2),
			$this->existingType('parental', 3),
			$this->existingType('child_sick', 4),
		]);
		$mapper->expects(self::never())->method('update');
		$inserted = [];
		$mapper->method('insert')->willReturnCallback(static function (LeaveType $t) use (&$inserted): LeaveType {
			$inserted[] = $t;
			return $t;
		});

		(new SeedConfidentialLeaveTypes($mapper))->run($this->createMock(IOutput::class));

		// Only the types still missing are created, after the existing ones.
		self::assertSame(['family' => 5, 'caregiver' => 6], array_combine(
			array_map(static fn (LeaveType $t): string => $t->getKey(), $inserted),
			array_map(static fn (LeaveType $t): int => $t->getSortOrder(), $inserted),
		));
		self::assertSame(['Mutterschutz', false], [$maternity->getLabel(), $maternity->getEnabled()]);
	}
}
