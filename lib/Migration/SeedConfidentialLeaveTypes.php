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
 * Seeds the confidential leave types (§5.7) and the family leave they are
 * partly recorded under. The confidential ones are recorded by HR and visible
 * only to HR: everyone else sees a neutral absence. Family leave itself is
 * recorded by HR like sick leave, and shown like it (§3.2).
 *
 * Unlike {@see SeedLeaveTypes} (install-time, only into an empty table), this
 * runs on updates too and is idempotent per key, so existing installations get
 * the new categories without touching anything HR has customised. HR can
 * rename or disable them like any other type.
 */
class SeedConfidentialLeaveTypes implements IRepairStep {
	/** What a work prohibition is for, which HR can reword (§3.2) */
	public const WORK_PROHIBITION_DESCRIPTION = 'Only for a work ban during pregnancy. For your own illness, use Sick leave.';

	/** @var array<int,array{key:string,label:string,color:string,icon:string,hrOnly:bool,description?:string}> */
	private const TYPES = [
		['key' => LeaveType::FAMILY_KEY, 'label' => 'Family leave', 'color' => '#a3367a', 'icon' => '👪', 'hrOnly' => false],
		['key' => 'maternity', 'label' => 'Maternity leave', 'color' => '#8e44ad', 'icon' => '🤱', 'hrOnly' => true],
		// The categories of sick leave are confidential too, but the person and their manager see them besides HR
		['key' => 'work_prohibition', 'label' => 'Work prohibition (pregnancy)', 'color' => '#a04545', 'icon' => '🤰', 'hrOnly' => false, 'description' => self::WORK_PROHIBITION_DESCRIPTION],
		['key' => 'doctors_note', 'label' => "Doctor's note", 'color' => '#2e7da6', 'icon' => '🩺', 'hrOnly' => false],
		['key' => 'parental', 'label' => 'Parental leave', 'color' => '#0e7d6e', 'icon' => '🍼', 'hrOnly' => true],
		['key' => 'child_sick', 'label' => 'Child sick leave', 'color' => '#c98a1e', 'icon' => '🧒', 'hrOnly' => false],
		['key' => 'caregiver', 'label' => 'Caregiver leave', 'color' => '#c04b5e', 'icon' => '🫶', 'hrOnly' => true],
	];

	public function __construct(
		private LeaveTypeMapper $mapper,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Seed confidential (HR-only) and family absence leave types';
	}

	#[\Override]
	public function run(IOutput $output): void {
		$existing = [];
		$maxOrder = -1;
		foreach ($this->mapper->findAll() as $type) {
			$existing[$type->getKey()] = true;
			$maxOrder = max($maxOrder, $type->getSortOrder());
		}
		foreach (self::TYPES as $def) {
			if (isset($existing[$def['key']])) {
				continue;
			}
			$type = new LeaveType();
			$type->setKey($def['key']);
			$type->setLabel($def['label']);
			$type->setColor($def['color']);
			$type->setIcon($def['icon']);
			$type->setDescription($def['description'] ?? null);
			$type->setCountsAgainstBalance(false);
			$type->setRequiresApproval(false);
			$type->setRequiresNote(false);
			$type->setRequiresReplacement(false);
			$type->setEmployeeRequestable(false);
			$type->setHrOnly($def['hrOnly']);
			$type->setEnabled(true);
			$type->setSortOrder(++$maxOrder);
			$this->mapper->insert($type);
			$output->info('Seeded leave type: ' . $def['label']);
		}
	}
}
