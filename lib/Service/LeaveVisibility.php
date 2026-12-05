<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\IL10N;

/**
 * What colleagues and other apps see of somebody's leave (§8): one of three
 * words. "Vacation" for the type keyed `annual`, "Sick" for the type keyed
 * `sick` while the admin lets colleagues see sick leave and the person does
 * not hide theirs, and "Absent" for everything else: the categories of sick
 * leave, family leave, unpaid and special leave, confidential types (§5.7) and
 * every type HR adds.
 *
 * The person, their manager and HR see the leave type itself where they may
 * (§5.7); this is for everybody else.
 *
 * @psalm-type ShownAs = 'vacation'|'sick'|'absent'
 */
class LeaveVisibility {
	public const VACATION = 'vacation';
	public const SICK = 'sick';
	public const ABSENT = 'absent';

	public const ANNUAL_KEY = 'annual';

	public function __construct(
		private LeaveTypeMapper $types,
		private ConfigService $config,
		private IUserConfig $userConfig,
	) {
	}

	/**
	 * @return ShownAs
	 */
	public function shownAs(int $typeId, string $uid): string {
		$shown = $this->byType($typeId);
		if ($shown === self::SICK && (!$this->config->colleaguesSeeSickLeave() || $this->config->isSickShownAsOutOfOffice($uid))) {
			return self::ABSENT;
		}
		return $shown;
	}

	/**
	 * {@see shownAs()} for many requests, reading who hides their sick leave in
	 * one query.
	 *
	 * @param list<LeaveRequest> $requests
	 * @return array<int, ShownAs> by request id
	 */
	public function shownAsAll(array $requests): array {
		$shown = [];
		foreach ($requests as $request) {
			$shown[(int)$request->getId()] = $this->byType($request->getTypeId());
		}
		if (!in_array(self::SICK, $shown, true)) {
			return $shown;
		}
		// Only the people who switched it ever store the choice
		$hiding = $this->config->colleaguesSeeSickLeave()
			? $this->userConfig->getValuesByUsers(ConfigService::APP_ID, ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE, ValueType::BOOL)
			: null;
		foreach ($requests as $request) {
			$id = (int)$request->getId();
			if ($shown[$id] === self::SICK && ($hiding === null || ($hiding[$request->getEmployeeUid()] ?? false) === true)) {
				$shown[$id] = self::ABSENT;
			}
		}
		return $shown;
	}

	/**
	 * The word in a language.
	 *
	 * @param ShownAs $shownAs
	 */
	public static function label(string $shownAs, IL10N $l): string {
		return match ($shownAs) {
			self::VACATION => $l->t('Vacation'),
			self::SICK => $l->t('Sick'),
			default => $l->t('Absent'),
		};
	}

	/**
	 * What the type shows as before the choices about sick leave.
	 *
	 * @return ShownAs
	 */
	private function byType(int $typeId): string {
		try {
			$type = $this->types->find($typeId);
		} catch (DoesNotExistException) {
			return self::ABSENT;
		}
		if ($type->getHrOnly()) {
			return self::ABSENT;
		}
		return match ($type->getKey()) {
			self::ANNUAL_KEY => self::VACATION,
			LeaveType::SICK_KEY => self::SICK,
			default => self::ABSENT,
		};
	}
}
