<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Db;

use OCA\Absence\Db\LeaveType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LeaveTypeTest extends TestCase {
	#[DataProvider('parents')]
	public function testAConfidentialTypeNestsUnderItsParent(string $key, bool $hrOnly, ?string $parentKey): void {
		$type = new LeaveType();
		$type->setKey($key);
		$type->setHrOnly($hrOnly);

		self::assertSame($parentKey, $type->getParentKey());
		self::assertSame($parentKey, $type->jsonSerialize()['parentKey']);
	}

	/**
	 * @return array<string, array{string, bool, ?string}>
	 */
	public static function parents(): array {
		return [
			'doctors note' => ['doctors_note', true, 'sick'],
			'child sick leave' => ['child_sick', true, 'sick'],
			'work prohibition' => ['work_prohibition', true, 'sick'],
			'maternity leave' => ['maternity', true, 'family'],
			'parental leave' => ['parental', true, 'family'],
			'caregiver leave' => ['caregiver', true, 'family'],
			// HR's own confidential types stay where they were before family leave
			'a confidential type HR added' => ['sabbatical', true, 'sick'],
			// only confidential types are categories, and a parent never nests
			'maternity leave made public' => ['maternity', false, null],
			'sick leave' => ['sick', false, null],
			'confidential sick leave' => ['sick', true, null],
			'confidential family leave' => ['family', true, null],
			'annual leave' => ['annual', false, null],
		];
	}
}
