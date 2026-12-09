<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\RegionSuggestionService;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RegionSuggestionServiceTest extends TestCase {
	/**
	 * @return array<string, array{string, string, string, ?array{code: string, from: string}}>
	 */
	public static function cases(): array {
		return [
			'locale fills a missing code' => ['', 'de_AT', 'Europe/Berlin', ['code' => 'AT', 'from' => 'locale']],
			'script in the locale' => ['', 'sr_Latn_FR', '', ['code' => 'FR', 'from' => 'locale']],
			'timezone when the locale has no country' => ['', 'de', 'Europe/Berlin', ['code' => 'DE', 'from' => 'timezone']],
			'timezone when the locale country has no holidays' => ['', 'en_US', 'Europe/Berlin', ['code' => 'DE', 'from' => 'timezone']],
			'both agree on a missing code' => ['', 'de_DE', 'Europe/Berlin', ['code' => 'DE', 'from' => 'both']],
			'both agree on another country' => ['DE-BY', 'de_AT', 'Europe/Vienna', ['code' => 'AT', 'from' => 'both']],
			'both agree with the code' => ['DE-BY', 'de_DE', 'Europe/Berlin', null],
			'a locale alone does not question a code' => ['DE-BY', 'de_AT', 'Europe/Berlin', null],
			'a timezone alone does not question a code' => ['DE-BY', 'en_US', 'Europe/Vienna', null],
			'no country in UTC' => ['', '', 'UTC', null],
			'an unknown timezone' => ['', '', 'Mars/Olympus', null],
			'a country without holidays' => ['', 'it_IT', 'Europe/Rome', null],
		];
	}

	#[DataProvider('cases')]
	public function testSuggest(string $current, string $locale, string $timezone, ?array $expected): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueString')->willReturnCallback(
			static fn (string $uid, string $app, string $key): string => match ($key) {
				'locale' => $locale,
				'timezone' => $timezone,
				default => '',
			},
		);
		$holidays = $this->createMock(HolidayService::class);
		$holidays->method('regions')->willReturn(['*', 'AT', 'DE', 'DE-BY', 'FR-67']);

		self::assertSame($expected, (new RegionSuggestionService($userConfig, $holidays))->suggest('alice', $current));
	}

	public function testSuggestManyReadsEveryoneAtOnce(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects(self::never())->method('getValueString');
		$userConfig->expects(self::exactly(2))->method('getValuesByUsers')->willReturnCallback(
			static fn (string $app, string $key): array => $key === 'locale'
				? ['alice' => 'de_AT', 'bob' => 'de_AT']
				: ['alice' => 'Europe/Vienna', 'bob' => 'Europe/Vienna'],
		);
		$holidays = $this->createMock(HolidayService::class);
		$holidays->method('regions')->willReturn(['AT', 'DE-BY']);

		self::assertSame([
			'alice' => ['code' => 'AT', 'from' => 'both'],
			'bob' => null,
			'carol' => null,
		], (new RegionSuggestionService($userConfig, $holidays))->suggestMany(['alice', 'bob', 'carol'], ['bob' => 'AT']));
	}
}
