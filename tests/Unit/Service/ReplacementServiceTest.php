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

	/** @return array<string, array{list<array{string, string, string}>, string, ?string, ?string}> */
	public static function plans(): array {
		return [
			'one for the whole leave' => [[['kim', '2027-03-01', '2027-03-05']], '2027-03-01', null, null],
			'a handover on the last day' => [[['kim', '2027-03-01', '2027-03-04'], ['lou', '2027-03-05', '2027-03-05']], '2027-03-01', 'lou', '2027-03-05'],
			'a handover on the first of a month' => [[['kim', '2027-02-27', '2027-02-28'], ['lou', '2027-03-01', '2027-03-05']], '2027-02-27', 'lou', '2027-03-01'],
		];
	}

	/** @param list<array{string, string, string}> $expected */
	#[DataProvider('plans')]
	public function testPlanSplitsTheLeaveOnTheHandoverDay(array $expected, string $start, ?string $second, ?string $handover): void {
		$plan = $this->service->plan('robin', $this->annual, $start, '2027-03-05', 'kim', $second, $handover);

		self::assertSame($expected, array_map(static fn (Replacement $r): array => [$r->getReplacementUid(), $r->getFirstDay(), $r->getLastDay()], $plan));
	}

	/** @return array<string, array{?string, ?string, ?string}> */
	public static function refusedPlans(): array {
		return [
			'a second without a first' => [null, 'lou', '2027-03-03'],
			'the same person twice' => ['kim', 'kim', '2027-03-03'],
			'no handover day' => ['kim', 'lou', null],
			'a handover that is no date' => ['kim', 'lou', '2027-02-30'],
			'a handover on the first day' => ['kim', 'lou', '2027-03-01'],
		];
	}

	#[DataProvider('refusedPlans')]
	public function testPlanRefuses(?string $first, ?string $second, ?string $handover): void {
		$this->expectException(ValidationException::class);

		$this->service->plan('robin', $this->annual, '2027-03-01', '2027-03-05', $first, $second, $handover);
	}

	public function testAnEditKeepsWhatItDoesNotSendAndClearsWhatIsEmpty(): void {
		$current = [Replacement::covering('kim', '2027-03-01', '2027-03-02'), Replacement::covering('lou', '2027-03-03', '2027-03-05')];

		self::assertSame(['kim', 'lou', '2027-03-03'], ReplacementService::wanted($current, ['endDate' => '2027-03-06']));
		self::assertSame(['sam', '', '2027-03-03'], ReplacementService::wanted($current, ['replacementUid' => 'sam', 'secondReplacementUid' => '']));
	}

	public function testTheOneCoveringIsTheFirstBeforeTheHandoverAndTheSecondFromIt(): void {
		$replacements = [Replacement::covering('kim', '2027-03-01', '2027-03-02'), Replacement::covering('lou', '2027-03-03', '2027-03-05')];
		$on = static fn (string $day): ?string => ReplacementService::coveringOn($replacements, $day)?->getReplacementUid();

		self::assertSame(['kim', 'kim', 'lou', 'lou'], [$on('2027-02-28'), $on('2027-03-02'), $on('2027-03-03'), $on('2027-03-09')]);
		self::assertNull(ReplacementService::coveringOn([], '2027-03-03'));
	}
}
