<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\ManagerResolver;
use OCA\Absence\Service\PeopleFilter;
use PHPUnit\Framework\TestCase;

class PeopleFilterTest extends TestCase {
	private PeopleFilter $filter;

	protected function setUp(): void {
		parent::setUp();
		$employees = $this->createMock(EmployeeDirectory::class);
		$employees->method('listInGroup')->willReturnMap([['devs', ['ana', 'ben', 'cleo']], ['nobody-here', []]]);
		$managers = $this->createMock(ManagerResolver::class);
		$managers->method('getDirectReports')->willReturnMap([['mia', ['ben', 'cleo', 'dan']], ['someone-without-reports', []]]);
		$config = $this->createMock(ConfigService::class);
		$config->method('getRegionCodes')->willReturn(['ana' => 'DE-BY', 'ben' => 'DE', 'cleo' => 'FR', 'dan' => 'DE-BE', 'eve' => 'DEN']);
		$this->filter = new PeopleFilter($employees, $managers, $config);
	}

	/**
	 * @param array{group?: ?string, manager?: ?string, region?: ?string} $filter
	 * @return ?list<string>
	 */
	private function uids(array $filter): ?array {
		$uids = $this->filter->uids($filter);
		return $uids === null ? null : array_keys($uids);
	}

	public function testNothingAskedKeepsEverybody(): void {
		self::assertNull($this->uids([]));
		self::assertNull($this->uids(['group' => '', 'manager' => null, 'region' => ' ']));
	}

	public function testACountryKeepsItsRegionsAndOnlyThem(): void {
		self::assertSame(['ana', 'ben', 'dan'], $this->uids(['region' => 'de']));
		self::assertSame(['ana'], $this->uids(['region' => 'DE-BY']));
	}

	public function testEveryFilterGivenNarrowsTheOthers(): void {
		self::assertSame(['ben', 'cleo'], $this->uids(['group' => 'devs', 'manager' => 'mia']));
		self::assertSame(['ben'], $this->uids(['group' => 'devs', 'manager' => 'mia', 'region' => 'DE']));
	}

	public function testAFilterThatMatchesNobodyKeepsNobody(): void {
		self::assertSame([], $this->uids(['group' => 'nobody-here']));
		self::assertSame([], $this->uids(['manager' => 'someone-without-reports']));
	}
}
