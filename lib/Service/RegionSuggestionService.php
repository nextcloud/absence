<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCP\Config\IUserConfig;

/**
 * A country to offer in the region picker when someone's region code is
 * missing or looks wrong (§7.2). Only ever shown as a suggestion: nothing is
 * saved or counted from it.
 */
class RegionSuggestionService {
	public function __construct(
		private IUserConfig $userConfig,
		private HolidayService $holidays,
	) {
	}

	/**
	 * A country to offer instead of their current code, with what points to it,
	 * null when there is nothing to offer. With no code, the country of their
	 * locale (`de_AT` is `AT`), else the one of their timezone. With a code, only
	 * when both point to another country than the code's: an `en_US` locale
	 * alone says little about where someone works.
	 *
	 * @param string $current Their region code, '' when none
	 * @return ?array{code: string, from: 'locale'|'timezone'|'both'}
	 */
	public function suggest(string $uid, string $current): ?array {
		return $this->choose(
			$this->userConfig->getValueString($uid, 'core', 'locale'),
			$this->userConfig->getValueString($uid, 'core', 'timezone'),
			$current,
		);
	}

	/**
	 * The same for many people, in two queries.
	 *
	 * @param list<string> $uids
	 * @param array<string, string> $codes Their region codes by uid, missing when none
	 * @return array<string, ?array{code: string, from: 'locale'|'timezone'|'both'}> by uid
	 */
	public function suggestMany(array $uids, array $codes): array {
		$locales = $this->userConfig->getValuesByUsers('core', 'locale', null, $uids);
		$zones = $this->userConfig->getValuesByUsers('core', 'timezone', null, $uids);
		$suggestions = [];
		foreach ($uids as $uid) {
			$suggestions[$uid] = $this->choose((string)($locales[$uid] ?? ''), (string)($zones[$uid] ?? ''), $codes[$uid] ?? '');
		}
		return $suggestions;
	}

	/**
	 * @return ?array{code: string, from: 'locale'|'timezone'|'both'}
	 */
	private function choose(string $locale, string $timezone, string $current): ?array {
		$known = array_unique(array_map(static fn (string $code): string => substr($code, 0, 2), $this->holidays->regions()));
		$locale = self::localeCountry($locale);
		$zone = self::timezoneCountry($timezone);
		$locale = in_array($locale, $known, true) ? $locale : '';
		$zone = in_array($zone, $known, true) ? $zone : '';

		if ($locale !== '' && $locale === $zone) {
			return $locale === substr($current, 0, 2) ? null : ['code' => $locale, 'from' => 'both'];
		}
		if ($current !== '') {
			return null;
		}
		if ($locale !== '') {
			return ['code' => $locale, 'from' => 'locale'];
		}
		return $zone !== '' ? ['code' => $zone, 'from' => 'timezone'] : null;
	}

	private static function localeCountry(string $locale): string {
		// `de_AT`, `sr_Latn_RS`. Not the language: `de`, or `de_DE` for formal German, says nothing about the country
		return preg_match('/_([A-Z]{2})$/', $locale, $match) === 1 ? $match[1] : '';
	}

	private static function timezoneCountry(string $zone): string {
		if ($zone === '' || !in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
			return '';
		}
		$country = (new \DateTimeZone($zone))->getLocation()['country_code'] ?? '';
		// `??` is the code of zones without a country, like UTC
		return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : '';
	}
}
