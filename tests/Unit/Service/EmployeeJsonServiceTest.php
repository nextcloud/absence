<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\EntitlementMapper;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\AuditLog;
use OCA\Absence\Service\BalanceService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeJsonService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\EntitlementService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class EmployeeJsonServiceTest extends TestCase {
	use L10nMockTrait;

	private const ENTRIES = [
		['user' => 'robin', 'name' => 'Robin Sämple', 'region' => 'DE-BY', 'start' => '2024-03-01', 'end' => null, 'contract' => [
			['from' => '2024-03-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100],
			['from' => '2026-07-01', 'weekdays' => [1, 2, 3, 4], 'percent' => null],
		]],
		['user' => 'sam@example.com', 'name' => 'Sam "the [brace]" Example', 'region' => null, 'start' => null, 'end' => null, 'contract' => []],
	];

	public function testTheTextReadsBackAsTheSameList(): void {
		$text = EmployeeJsonService::format(self::ENTRIES);

		self::assertSame(self::ENTRIES, json_decode($text, true, 8, JSON_THROW_ON_ERROR));
		self::assertStringContainsString("\t\t\t{ \"from\": \"2026-07-01\", \"weekdays\": [1, 2, 3, 4], \"percent\": null }\n", $text);
		self::assertSame("[]\n", EmployeeJsonService::format([]));
	}

	public function testEachEntryIsFoundOnItsLine(): void {
		self::assertSame([2, 13], EmployeeJsonService::entryLines(EmployeeJsonService::format(self::ENTRIES)));
		// Brackets and escaped quotes inside strings are text
		self::assertSame([1, 1, 3], EmployeeJsonService::entryLines("[{\"user\": \"a\\\"[{\"}, {\"user\": \"b]\"},\n\n {}]"));
		self::assertSame([], EmployeeJsonService::entryLines('[]'));
	}

	/**
	 * A list naming `hr` and `sam`, who both work Mon–Fri since 2024 on the
	 * company carry-over setting, as $actor would import it.
	 *
	 * @param array<string, mixed> $change what the entry of $uid sets instead
	 * @return list<string> the errors of the review
	 */
	private function reviewErrors(string $uid, array $change, string $actor): array {
		$contract = ['start' => '2024-01-01', 'end' => null, 'periods' => [['from' => '2024-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]];
		$directory = $this->createMock(EmployeeDirectory::class);
		$directory->method('resolveUser')->willReturnArgument(0);
		$directory->method('isEmployee')->willReturn(true);
		$employees = $this->createMock(EmployeeService::class);
		$employees->method('getContract')->willReturn($contract);
		$employees->method('carryOverOverride')->willReturn(null);
		$employees->method('validate')->willReturnCallback(static fn (?string $start, ?string $end, array $periods): array => ['start' => $start, 'end' => $end, 'periods' => $periods]);
		$employees->method('validateCarryOver')->willReturnArgument(0);
		$config = $this->createMock(ConfigService::class);
		$config->method('getRegionCodes')->willReturn([]);
		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => strtoupper($uid));
		$service = new EmployeeJsonService(
			$directory, $employees, $config, $this->createMock(HolidayService::class),
			$this->createMock(EntitlementService::class), $this->createMock(EntitlementMapper::class),
			$this->createMock(LeaveTypeMapper::class), $this->createMock(BalanceService::class), $users,
			$this->createMock(IDBConnection::class), $this->createMock(AuditLog::class), $this->l10nMock(),
		);

		$entries = [];
		foreach (['hr', 'sam'] as $user) {
			$entry = ['user' => $user, 'region' => null, 'start' => $contract['start'], 'end' => null, 'contract' => $contract['periods']];
			$entries[] = $user === $uid ? [...$entry, ...$change] : $entry;
		}
		return array_column($service->plan((string)json_encode($entries), $actor)['errors'], 'message');
	}

	public function testHrDoesNotChangeTheirOwnContract(): void {
		// An earlier start gives them years of entitlement (§5.5)
		$earlier = ['start' => '2010-01-01', 'contract' => [['from' => '2010-01-01', 'weekdays' => [1, 2, 3, 4, 5], 'percent' => 100]]];

		self::assertSame(['HR: somebody else from HR has to change your own contract'], $this->reviewErrors('hr', $earlier, 'hr'));
		self::assertSame([], $this->reviewErrors('sam', $earlier, 'hr'));
	}

	public function testHrDoesNotChangeTheirOwnCarryOverRule(): void {
		$unlimited = ['carryOver' => ['policy' => 'unlimited', 'cap' => null, 'expiry' => '']];

		self::assertSame(['HR: somebody else from HR has to change your own carry-over rule'], $this->reviewErrors('hr', $unlimited, 'hr'));
		self::assertSame([], $this->reviewErrors('sam', $unlimited, 'hr'));
	}

	public function testHrsOwnEntryWithoutAChangeGoesThrough(): void {
		self::assertSame([], $this->reviewErrors('hr', ['carryOver' => null], 'hr'));
	}
}
