<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Seeds the compensatory day off (§3.2): time given back for extra days
 * worked, such as an event or a company week. It does not count against the
 * vacation balance, people ask for it and their manager decides, and the note
 * saying what it makes up for is required.
 *
 * Runs on install and on updates, idempotent per key like
 * {@see SeedConfidentialLeaveTypes}: a type with that key, customised or
 * disabled by HR, is left as it is.
 */
class SeedCompensatoryLeaveType implements IRepairStep {
	public const KEY = 'compensatory';

	public function __construct(
		private LeaveTypeMapper $mapper,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Seed the compensatory day off leave type';
	}

	#[\Override]
	public function run(IOutput $output): void {
		$maxOrder = -1;
		foreach ($this->mapper->findAll() as $type) {
			if ($type->getKey() === self::KEY) {
				return;
			}
			$maxOrder = max($maxOrder, $type->getSortOrder());
		}
		$type = new LeaveType();
		$type->setKey(self::KEY);
		$type->setLabel('Compensatory day off');
		$type->setColor('#5b6abf');
		$type->setIcon('⚖️');
		$type->setCountsAgainstBalance(false);
		$type->setRequiresApproval(true);
		$type->setRequiresNote(true);
		$type->setRequiresReplacement(false);
		$type->setEmployeeRequestable(true);
		$type->setHrOnly(false);
		$type->setEnabled(true);
		$type->setSortOrder($maxOrder + 1);
		$this->mapper->insert($type);
		$output->info('Seeded leave type: Compensatory day off');
	}
}
