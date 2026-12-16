<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Service\NameMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameMatcherTest extends TestCase {
	public function testWordsIgnoreAccentsCaseAndPunctuation(): void {
		self::assertSame(['chloe', 'martin', 'lopez'], NameMatcher::words('  Chloé MARTIN-López. '));
		self::assertSame(['okafor', 'd'], NameMatcher::words('Okafor, D.'));
	}

	/**
	 * The usual reference pairs for Jaro-Winkler.
	 */
	public static function jaroWinklerPairs(): array {
		return [
			['martha', 'marhta', 0.961],
			['dwayne', 'duane', 0.840],
			['dixon', 'dicksonx', 0.813],
			['abc', 'xyz', 0.0],
		];
	}

	#[DataProvider('jaroWinklerPairs')]
	public function testJaroWinkler(string $a, string $b, float $expected): void {
		self::assertEqualsWithDelta($expected, NameMatcher::jaroWinkler($a, $b), 0.001);
	}

	public function testAWordFitsWhenTheSameItsStartOrCloseToIt(): void {
		self::assertSame(1.0, NameMatcher::wordScore('okafor', 'okafor'));
		self::assertSame(0.95, NameMatcher::wordScore('chris', 'christopher'));
		self::assertSame(0.9, NameMatcher::wordScore('d', 'daniel'));
		// A typo, a letter missing
		self::assertGreaterThan(NameMatcher::CLOSE_WORD, NameMatcher::wordScore('okafur', 'okafor'));
		self::assertGreaterThan(NameMatcher::CLOSE_WORD, NameMatcher::wordScore('martn', 'martin'));
		// Another name, and short words only by their start
		self::assertNull(NameMatcher::wordScore('jonas', 'daniel'));
		self::assertNull(NameMatcher::wordScore('jan', 'jon'));
	}

	public function testANameFitsInAnyOrderWithItsMiddleNameLeftOut(): void {
		$name = ['daniel', 'chukwu', 'okafor'];

		self::assertEqualsWithDelta(1.0 - 0.02, NameMatcher::score(['okafor', 'daniel'], $name), 0.0001);
		self::assertEqualsWithDelta((0.9 + 1.0) / 2 - 0.02, NameMatcher::score(['d', 'okafor'], $name), 0.0001);
		// Each written word takes a different word of the name
		self::assertNull(NameMatcher::score(['daniel', 'daniel'], $name));
		self::assertNull(NameMatcher::score(['jonas', 'okafor'], $name));
		self::assertNull(NameMatcher::score(['a', 'b', 'c', 'd'], $name));
	}

	public function testExactIsTheSameWordsInAnyOrder(): void {
		self::assertTrue(NameMatcher::isExact(['okafor', 'daniel'], ['daniel', 'okafor']));
		self::assertFalse(NameMatcher::isExact(['d', 'okafor'], ['daniel', 'okafor']));
		self::assertFalse(NameMatcher::isExact(['daniel', 'okafor'], ['daniel', 'chukwu', 'okafor']));
	}
}
