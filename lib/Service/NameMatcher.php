<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

/**
 * How well a written name fits an employee's name (§6.5a), word by word and in
 * any order, ignoring accents, case and punctuation. A word fits when it is the
 * same, the start of the name's word ("D." for Daniel, "Chris" for
 * Christopher) or close to it by Jaro-Winkler, which forgives a typo or a
 * missing letter and weighs the first letters most.
 */
final class NameMatcher {
	/** Least Jaro-Winkler similarity for a word that is neither the same nor its start */
	public const CLOSE_WORD = 0.88;
	/** An initial or a short start of the word */
	private const INITIAL = 0.9;
	/** A start of three letters or more */
	private const SHORT_FORM = 0.95;
	/** Taken off for each word of the name the line leaves out, a middle name say */
	private const LEFT_OUT = 0.02;

	/**
	 * The words of a name or a line, without accents, case or punctuation.
	 *
	 * @return list<string>
	 */
	public static function words(string $text): array {
		// Server ships Symfony's polyfill where the intl extension is missing
		/** @psalm-suppress InternalMethod */
		$text = preg_replace('/\p{Mn}+/u', '', (string)\Normalizer::normalize($text, \Normalizer::FORM_D));
		$words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string)$text), -1, PREG_SPLIT_NO_EMPTY);
		return $words === false ? [] : $words;
	}

	/**
	 * How well the words of a line fit the words of a name, from 0 to 1: the
	 * best pairing of each written word with a different word of the name.
	 * Null when one written word fits none.
	 *
	 * @param list<string> $line
	 * @param list<string> $name
	 */
	public static function score(array $line, array $name): ?float {
		if ($line === [] || count($line) > count($name)) {
			return null;
		}
		$best = self::bestPairing($line, $name, 0, []);
		if ($best === null) {
			return null;
		}
		return $best / (float)count($line) - self::LEFT_OUT * (float)(count($name) - count($line));
	}

	/**
	 * Whether the line is the name: the same words, in any order.
	 *
	 * @param list<string> $line
	 * @param list<string> $name
	 */
	public static function isExact(array $line, array $name): bool {
		sort($line);
		sort($name);
		return $line !== [] && $line === $name;
	}

	/**
	 * How well one written word fits one word of a name, null when it does not.
	 */
	public static function wordScore(string $written, string $word): ?float {
		if ($written === $word) {
			return 1.0;
		}
		if (str_starts_with($word, $written)) {
			return mb_strlen($written) >= 3 ? self::SHORT_FORM : self::INITIAL;
		}
		if (mb_strlen($written) < 3 || mb_strlen($word) < 3) {
			return null;
		}
		$similarity = self::jaroWinkler($written, $word);
		return $similarity >= self::CLOSE_WORD ? $similarity : null;
	}

	/**
	 * The Jaro-Winkler similarity of two words, from 0 to 1.
	 */
	public static function jaroWinkler(string $a, string $b): float {
		$a = mb_str_split($a);
		$b = mb_str_split($b);
		$lengthA = count($a);
		$lengthB = count($b);
		if ($lengthA === 0 || $lengthB === 0) {
			return 0.0;
		}
		$window = max(0, intdiv(max($lengthA, $lengthB), 2) - 1);
		$matchedA = array_fill(0, $lengthA, false);
		$matchedB = array_fill(0, $lengthB, false);
		$matches = 0;
		for ($i = 0; $i < $lengthA; $i++) {
			for ($j = max(0, $i - $window); $j < min($lengthB, $i + $window + 1); $j++) {
				if (!$matchedB[$j] && $a[$i] === $b[$j]) {
					$matchedA[$i] = $matchedB[$j] = true;
					$matches++;
					break;
				}
			}
		}
		if ($matches === 0) {
			return 0.0;
		}
		$transpositions = 0;
		$j = 0;
		for ($i = 0; $i < $lengthA; $i++) {
			if (!$matchedA[$i]) {
				continue;
			}
			while (!$matchedB[$j]) {
				$j++;
			}
			if ($a[$i] !== $b[$j]) {
				$transpositions++;
			}
			$j++;
		}
		$found = (float)$matches;
		$jaro = ($found / (float)$lengthA + $found / (float)$lengthB + ($found - (float)$transpositions / 2.0) / $found) / 3.0;
		$prefix = 0;
		while ($prefix < min(4, $lengthA, $lengthB) && $a[$prefix] === $b[$prefix]) {
			$prefix++;
		}
		return $jaro + (float)$prefix * 0.1 * (1.0 - $jaro);
	}

	/**
	 * The highest sum of word scores pairing the written words from $index on
	 * with unused words of the name.
	 *
	 * @param list<string> $line
	 * @param list<string> $name
	 * @param array<int, true> $used the words of the name already paired
	 */
	private static function bestPairing(array $line, array $name, int $index, array $used): ?float {
		if ($index === count($line)) {
			return 0.0;
		}
		$best = null;
		foreach ($name as $at => $word) {
			if (isset($used[$at])) {
				continue;
			}
			$score = self::wordScore($line[$index], $word);
			if ($score === null) {
				continue;
			}
			$rest = self::bestPairing($line, $name, $index + 1, $used + [$at => true]);
			if ($rest !== null && ($best === null || $score + $rest > $best)) {
				$best = $score + $rest;
			}
		}
		return $best;
	}
}
