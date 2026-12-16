<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCP\IL10N;

/**
 * Days as the reader's locale writes them, "7 Dec 2026" or "07.12.2026", never
 * the stored 'YYYY-MM-DD'.
 */
final class LocalDates {
	/** @param string $day 'YYYY-MM-DD' */
	public static function day(IL10N $l, string $day): string {
		// Noon, so no timezone moves it to the day before or after
		return (string)$l->l('date', new \DateTime($day . ' 12:00:00'), ['width' => 'medium']);
	}

	/**
	 * One day once, otherwise "start – end".
	 *
	 * @param string $start 'YYYY-MM-DD'
	 * @param string $end 'YYYY-MM-DD'
	 */
	public static function range(IL10N $l, string $start, string $end): string {
		return $start === $end ? self::day($l, $start) : self::day($l, $start) . ' – ' . self::day($l, $end);
	}
}
