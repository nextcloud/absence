<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

/**
 * Who HR's lists and exports are narrowed to (§13): the members of a group,
 * the direct reports of a manager, the people of a country or region, or
 * those of all of them at once.
 *
 * @psalm-type People = array{group?: ?string, manager?: ?string, region?: ?string}
 */
class PeopleFilter {
	public function __construct(
		private EmployeeDirectory $employees,
		private ManagerResolver $managers,
		private ConfigService $config,
	) {
	}

	/**
	 * The people the filter keeps, null when it keeps everybody. An unknown
	 * group, a manager without reports or a region nobody is in keeps nobody,
	 * never everybody.
	 *
	 * @param People $filter
	 * @return ?array<string, true> keyed by uid
	 */
	public function uids(array $filter): ?array {
		$kept = null;
		$group = trim((string)($filter['group'] ?? ''));
		if ($group !== '') {
			$kept = array_fill_keys($this->employees->listInGroup($group), true);
		}
		$manager = trim((string)($filter['manager'] ?? ''));
		if ($manager !== '') {
			$kept = self::narrow($kept, $this->managers->getDirectReports($manager));
		}
		$region = strtoupper(trim((string)($filter['region'] ?? '')));
		if ($region !== '') {
			// A country keeps its regions too: DE keeps DE-BY
			$inRegion = array_keys(array_filter(
				$this->config->getRegionCodes(),
				static fn (string $code): bool => $code === $region || str_starts_with($code, $region . '-'),
			));
			$kept = self::narrow($kept, array_map('strval', $inRegion));
		}
		return $kept;
	}

	/**
	 * @param ?array<string, true> $kept
	 * @param list<string> $uids
	 * @return array<string, true>
	 */
	private static function narrow(?array $kept, array $uids): array {
		$these = array_fill_keys($uids, true);
		return $kept === null ? $these : array_intersect_key($kept, $these);
	}
}
