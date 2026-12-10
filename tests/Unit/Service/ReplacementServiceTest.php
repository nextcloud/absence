<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\ReplacementMapper;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\ReplacementService;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReplacementServiceTest extends TestCase {
	private ReplacementService $service;
	private LeaveType $annual;

	protected function setUp(): void {
		$employees = $this->createMock(EmployeeDirectory::class);
		$employees->method('canonicalUid')->willReturnArgument(0);
		$employees->method('isActive')->willReturn(true);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$this->service = new ReplacementService($this->createMock(ReplacementMapper::class), $employees, $this->createMock(IUserManager::class), $l);
		$this->annual = new LeaveType();
		$this->annual->setRequiresReplacement(true);
	}

	/** @return array<string, array{list<array{string, string, string}>, string, list<array{uid: string, firstDay: ?string}>}> */
	public static function plans(): array {
		return [
			'one for the whole leave' => [[['kim', '2027-03-01', '2027-03-05']], '2027-03-01', [['uid' => 'kim', 'firstDay' => null]]],
			'the last one for the last day' => [[['kim', '2027-03-01', '2027-03-04'], ['lou', '2027-03-05', '2027-03-05']], '2027-03-01',
				[['uid' => 'kim', 'firstDay' => null], ['uid' => 'lou', 'firstDay' => '2027-03-05']]],
			'three, over a month end' => [[['kim', '2027-02-26', '2027-02-28'], ['lou', '2027-03-01', '2027-03-02'], ['kim', '2027-03-03', '2027-03-05']], '2027-02-26',
				[['uid' => 'kim', 'firstDay' => null], ['uid' => 'lou', 'firstDay' => '2027-03-01'], ['uid' => 'kim', 'firstDay' => '2027-03-03']]],
		];
	}

	/**
	 * @param list<array{string, string, string}> $expected
	 * @param list<array{uid: string, firstDay: ?string}> $wanted
	 */
	#[DataProvider('plans')]
	public function testEachCoversUntilTheNextTakesOver(array $expected, string $start, array $wanted): void {
		$plan = $this->service->plan('robin', $this->annual, $start, '2027-03-05', $wanted);

		self::assertSame($expected, array_map(static fn (Replacement $r): array => [$r->getReplacementUid(), $r->getFirstDay(), $r->getLastDay()], $plan));
	}

	/** @return array<string, array{list<array{uid: string, firstDay: ?string}>}> */
	public static function refusedPlans(): array {
		$kim = ['uid' => 'kim', 'firstDay' => null];
		return [
			'a row without a person' => [[['uid' => '', 'firstDay' => null], ['uid' => 'lou', 'firstDay' => '2027-03-03']]],
			'the same person twice in a row' => [[$kim, ['uid' => 'kim', 'firstDay' => '2027-03-03']]],
			'no day to take over' => [[$kim, ['uid' => 'lou', 'firstDay' => null]]],
			'a day that is no date' => [[$kim, ['uid' => 'lou', 'firstDay' => '2027-02-30']]],
			'taking over on the first day' => [[$kim, ['uid' => 'lou', 'firstDay' => '2027-03-01']]],
			'taking over before the one before' => [[$kim, ['uid' => 'lou', 'firstDay' => '2027-03-04'], ['uid' => 'sam', 'firstDay' => '2027-03-03']]],
		];
	}

	/** @param list<array{uid: string, firstDay: ?string}> $wanted */
	#[DataProvider('refusedPlans')]
	public function testPlanRefuses(array $wanted): void {
		$this->expectException(ValidationException::class);

		$this->service->plan('robin', $this->annual, '2027-03-01', '2027-03-05', $wanted);
	}

	public function testAnEditKeepsWhoCoversUnlessItSendsThemAgain(): void {
		$current = [Replacement::covering('kim', '2027-03-01', '2027-03-02'), Replacement::covering('lou', '2027-03-03', '2027-03-05')];

		self::assertSame([['uid' => 'kim', 'firstDay' => '2027-03-01'], ['uid' => 'lou', 'firstDay' => '2027-03-03']], $this->service->wanted($current, ['endDate' => '2027-03-06']));
		self::assertSame([['uid' => 'sam', 'firstDay' => null]], $this->service->wanted($current, ['replacementUid' => 'sam']));
		self::assertSame([], $this->service->wanted($current, ['replacements' => []]));
	}

	public function testTheOneCoveringIsWhoeverHasTakenOverByThen(): void {
		$replacements = [Replacement::covering('kim', '2027-03-01', '2027-03-02'), Replacement::covering('lou', '2027-03-03', '2027-03-05')];
		$on = static fn (string $day): ?string => ReplacementService::coveringOn($replacements, $day)?->getReplacementUid();

		self::assertSame(['kim', 'kim', 'lou', 'lou'], [$on('2027-02-28'), $on('2027-03-02'), $on('2027-03-03'), $on('2027-03-09')]);
		self::assertNull(ReplacementService::coveringOn([], '2027-03-03'));
	}
}
