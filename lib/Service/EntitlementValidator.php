<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Exception\ValidationException;
use OCP\IL10N;

/**
 * What an entitlement may hold (§6.1), for the API and the CSV import alike.
 */
class EntitlementValidator {
	/** The largest whole value the DECIMAL(5,1) columns store. */
	private const MAX_DAYS = 9999.0;
	/** The years the app keeps leave, entitlements and public holidays for; anything else is a typo. */
	public const MIN_YEAR = 2000;
	public const MAX_YEAR = 2100;

	public function __construct(
		private IL10N $l,
	) {
	}

	/**
	 * @throws ValidationException
	 */
	public function assertYear(int $year): void {
		if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
			throw new ValidationException($this->l->t('The year must be between 2000 and 2100.'));
		}
	}

	/**
	 * Day counts are whole days (§3.3): any other value is refused rather than
	 * rounded, so what was sent is what is stored.
	 *
	 * @param array<string,mixed> $data the figures by name, other keys are ignored
	 * @throws ValidationException
	 */
	public function assertFigures(#[\SensitiveParameter] array $data): void {
		foreach (['baseDays', 'carryOverDays', 'manualAdjustment', 'adjustmentDelta'] as $key) {
			if (!array_key_exists($key, $data)) {
				continue;
			}
			$days = (float)$data[$key];
			if (!is_finite($days) || abs($days) > self::MAX_DAYS || $days !== floor($days)) {
				throw new ValidationException($this->l->t('Day counts must be whole numbers between -9999 and 9999.'));
			}
		}
		if ((float)($data['baseDays'] ?? 0.0) < 0.0) {
			throw new ValidationException($this->l->t('The base entitlement cannot be negative.'));
		}
	}
}
