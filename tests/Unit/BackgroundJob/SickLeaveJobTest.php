<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\BackgroundJob;

use OCA\Absence\BackgroundJob\SickLeaveJob;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\SickLeaveService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A day after sick leave is reported, the reminder of the doctor's note goes
 * out once (§5.6): every run takes the sick leave reported since the last one.
 */
class SickLeaveJobTest extends TestCase {
	private SickLeaveJob $job;
	private string $now = '';
	private int $storedCutoff = 0;
	/** @var list<array{string, string}> the windows reminded, as UTC times */
	private array $windows = [];

	protected function setUp(): void {
		parent::setUp();
		$clock = $this->createMock(ClockService::class);
		$clock->method('now')->willReturnCallback(fn (): \DateTime => new \DateTime($this->now, new \DateTimeZone('UTC')));
		// Before the morning: only the hourly work runs
		$clock->method('serverNow')->willReturnCallback(fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-10 03:00'));

		$sickLeave = $this->createMock(SickLeaveService::class);
		$sickLeave->method('remindNotes')->willReturnCallback(function (\DateTimeInterface $after, \DateTimeInterface $before): void {
			$this->windows[] = [$after->format('Y-m-d H:i'), $before->format('Y-m-d H:i')];
		});

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key): int => $key === ConfigLexicon::KEY_SICK_NOTE_CUTOFF ? $this->storedCutoff : 0);
		$appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			if ($key === ConfigLexicon::KEY_SICK_NOTE_CUTOFF) {
				$this->storedCutoff = $value;
			}
			return true;
		});

		$this->job = new SickLeaveJob($this->createMock(ITimeFactory::class), $sickLeave, $clock, $appConfig, $this->createMock(LoggerInterface::class));
	}

	public function testTheFirstRunOnlyStartsCounting(): void {
		// Sick leave from before the update is not reminded all at once
		$this->runAt('2026-12-10 09:00');

		self::assertSame([], $this->windows);
	}

	public function testEachRunRemindsWhatWasReportedADayBeforeSinceTheLastOne(): void {
		$this->runAt('2026-12-10 09:00');
		$this->runAt('2026-12-10 10:00');
		$this->runAt('2026-12-10 10:30');
		$this->runAt('2026-12-10 13:00');

		self::assertSame([
			['2026-12-09 09:00', '2026-12-09 10:00'],
			['2026-12-09 10:00', '2026-12-09 10:30'],
			['2026-12-09 10:30', '2026-12-09 13:00'],
		], $this->windows);
	}

	public function testAfterAWeekWithoutCronOlderSickLeaveIsNotRemindedAnyMore(): void {
		$this->runAt('2026-12-01 09:00');
		$this->runAt('2026-12-20 09:00');

		self::assertSame([['2026-12-12 09:00', '2026-12-19 09:00']], $this->windows);
	}

	/** @return array<string, array{string, int}> */
	public static function lastFollowUps(): array {
		return [
			'never ran' => ['', 1],
			'ran yesterday' => ['2026-12-09', 1],
			'missed two days' => ['2026-12-07', 3],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('lastFollowUps')]
	public function testTheFollowUpsKnowHowLongAgoTheyLastRan(string $lastDay, int $days): void {
		$clock = $this->createMock(ClockService::class);
		$clock->method('now')->willReturn(new \DateTime('2026-12-10 09:00'));
		$clock->method('serverNow')->willReturn(new \DateTimeImmutable('2026-12-10 09:00'));
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key): string => $key === ConfigLexicon::KEY_SICK_FOLLOWUP_DAY ? $lastDay : '');
		$sickLeave = $this->createMock(SickLeaveService::class);
		$sickLeave->expects(self::once())->method('followUps')->with($days);
		$job = new SickLeaveJob($this->createMock(ITimeFactory::class), $sickLeave, $clock, $appConfig, $this->createMock(LoggerInterface::class));

		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	private function runAt(string $time): void {
		$this->now = $time;
		(new \ReflectionMethod($this->job, 'run'))->invoke($this->job, null);
	}
}
