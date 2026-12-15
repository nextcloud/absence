<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCP\IL10N;

/**
 * Dates and day counts as the reader writes them, for the texts the server
 * phrases itself: emails and notifications. Takes the reader's IL10N, whose
 * locale decides the format.
 */
final class LocaleFormat {
	/**
	 * @param string $date 'YYYY-MM-DD'
	 * @param 'short'|'medium'|'long'|'full' $width
	 */
	public static function date(IL10N $l, string $date, string $width = 'medium'): string {
		return (string)$l->l('date', new \DateTime($date), ['width' => $width]);
	}

	/** A span of days, or the one date when it starts and ends on the same day. */
	public static function range(IL10N $l, string $start, string $end): string {
		return $start === $end
			? self::date($l, $start)
			: self::date($l, $start) . ' – ' . self::date($l, $end);
	}

	/**
	 * A day count to one decimal, without a trailing zero: "2,5" in German, "3"
	 * rather than "3.0". Without the intl extension, which Nextcloud only
	 * recommends, with a decimal point.
	 */
	public static function days(IL10N $l, float $days): string {
		if (class_exists(\NumberFormatter::class)) {
			try {
				$formatter = new \NumberFormatter($l->getLocaleCode(), \NumberFormatter::DECIMAL);
				$formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 1);
				$formatter->setAttribute(\NumberFormatter::ROUNDING_MODE, \NumberFormatter::ROUND_HALFUP);
				$formatted = $formatter->format($days);
				if ($formatted !== false) {
					return $formatted;
				}
			} catch (\ValueError|\IntlException) {
				// a locale ICU does not know: as without intl
			}
		}
		return rtrim(rtrim(number_format($days, 1, '.', ''), '0'), '.');
	}
}
