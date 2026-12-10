<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\CarryOverRuleMapper;
use OCA\Absence\Db\ContractPeriodMapper;
use OCA\Absence\Db\EmployeeChangeMapper;
use OCA\Absence\Db\EmploymentMapper;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Service\AuditLog;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\NotificationService;
use OCA\Absence\Tests\Unit\ClockMockTrait;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * People change their own region code (§7.2): at once where it was missing or
 * incomplete, after HR approves where it was complete.
 */
class RegionChangeTest extends TestCase {
	use ClockMockTrait;

	private EmployeeService $service;
	private NotificationService&MockObject $notifications;
	/** @var array{country: string, region: string, proposed: string} what is stored for 'emp' */
	private array $stored = ['country' => 'DE', 'region' => 'BY', 'proposed' => ''];

	protected function setUp(): void {
		parent::setUp();
		$config = $this->createMock(ConfigService::class);
		$config->method('getPersonalConfig')->willReturnCallback(fn (): array => [
			ConfigLexicon::KEY_HOLIDAY_COUNTRY => $this->stored['country'],
			ConfigLexicon::KEY_HOLIDAY_REGION => $this->stored['region'],
		]);
		$config->method('setPersonalValues')->willReturnCallback(function (string $uid, array $values): void {
			$this->stored['country'] = $values[ConfigLexicon::KEY_HOLIDAY_COUNTRY] ?? $this->stored['country'];
			$this->stored['region'] = $values[ConfigLexicon::KEY_HOLIDAY_REGION] ?? $this->stored['region'];
		});
		$config->method('normalizeRegionParts')->willReturnCallback(static fn (string $country, string $region): array => [strtoupper($country), strtoupper($region)]);
		$config->method('getProposedRegion')->willReturnCallback(fn (): string => $this->stored['proposed']);
		$config->method('setProposedRegion')->willReturnCallback(function (string $uid, string $code): void {
			$this->stored['proposed'] = $code;
		});
		// Germany has regional holidays: its code is complete with a region only
		$holidays = $this->createMock(HolidayService::class);
		$holidays->method('needsRegion')->willReturnCallback(static fn (string $code): bool => $code === '' || $code === 'DE');
		$directory = $this->createMock(EmployeeDirectory::class);
		$directory->method('isEmployee')->willReturn(true);
		$this->notifications = $this->createMock(NotificationService::class);

		$this->service = new EmployeeService(
			$this->createMock(EmploymentMapper::class),
			$this->createMock(ContractPeriodMapper::class),
			$this->createMock(CarryOverRuleMapper::class),
			$this->createMock(EmployeeChangeMapper::class),
			$directory,
			$config,
			$this->clockAtRealTime(),
			$this->createMock(IDBConnection::class),
			new AuditLog($this->createMock(IDBConnection::class), $this->createMock(IEventDispatcher::class)),
			$this->notifications,
			$holidays,
			$this->createMock(IL10N::class),
		);
	}

	/** @return array<string, array{string, string}> */
	public static function unsettled(): array {
		return ['none yet' => ['', ''], 'only the country' => ['DE', '']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unsettled')]
	public function testAMissingOrIncompleteRegionAppliesAtOnceAndHrHears(string $country, string $region): void {
		$this->stored = ['country' => $country, 'region' => $region, 'proposed' => ''];
		$this->notifications->expects(self::once())->method('notifyRegionSet')->with('emp', ConfigService::regionCode($country, $region), 'DE-BE');
		$this->notifications->expects(self::never())->method('notifyRegionProposed');

		self::assertTrue($this->service->changeOwnRegion('emp', 'DE', 'BE', isHr: false));
		self::assertSame('DE-BE', $this->service->regionCodeOf('emp'));
	}

	public function testAChangeOfACompleteRegionWaitsForHr(): void {
		$this->notifications->expects(self::once())->method('notifyRegionProposed')->with('emp', 'DE-BY', 'DE-BE');

		self::assertFalse($this->service->changeOwnRegion('emp', 'DE', 'BE', isHr: false));
		self::assertSame(['DE-BY', 'DE-BE'], [$this->service->regionCodeOf('emp'), $this->service->proposedRegionOf('emp')]);
	}

	public function testHrChangeTheirOwnAtOnce(): void {
		$this->notifications->expects(self::never())->method('notifyRegionProposed');
		$this->notifications->expects(self::never())->method('notifyRegionSet');

		self::assertTrue($this->service->changeOwnRegion('emp', 'DE', 'BE', isHr: true));
		self::assertSame('DE-BE', $this->service->regionCodeOf('emp'));
	}

	public function testPickingTheCurrentRegionAgainWithdrawsTheChange(): void {
		$this->stored['proposed'] = 'DE-BE';
		$this->notifications->expects(self::once())->method('dismissRegionProposal')->with('emp');

		self::assertTrue($this->service->changeOwnRegion('emp', 'DE', 'BY', isHr: false));
		self::assertSame('', $this->service->proposedRegionOf('emp'));
	}

	/** @return array<string, array{bool, string}> */
	public static function decisions(): array {
		return ['approved' => [true, 'DE-BE'], 'rejected' => [false, 'DE-BY']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('decisions')]
	public function testHrDecideAndThePersonHears(bool $approve, string $after): void {
		$this->stored['proposed'] = 'DE-BE';
		$this->notifications->expects(self::once())->method('notifyRegionDecided')->with('emp', 'DE-BE', $approve, 'hr');
		$this->notifications->expects(self::atLeastOnce())->method('dismissRegionProposal')->with('emp');

		self::assertSame($after, $this->service->decideRegion('hr', 'emp', $approve));
		self::assertSame('', $this->service->proposedRegionOf('emp'));
	}

	public function testThereIsNothingToDecideWithoutAChange(): void {
		$this->expectException(ConflictException::class);
		$this->service->decideRegion('hr', 'emp', true);
	}

	public function testARegionHrSetReplacesTheChangeAsked(): void {
		$this->stored['proposed'] = 'DE-BE';

		$this->service->saveRegion('emp', 'DE-HH', 'hr');

		self::assertSame(['DE-HH', ''], [$this->service->regionCodeOf('emp'), $this->service->proposedRegionOf('emp')]);
	}
}
