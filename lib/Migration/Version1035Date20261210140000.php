<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use Closure;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Says the seeded work prohibition is for pregnancy (§3.2): its name, its icon
 * and its description, each only where it is still what was seeded, so what
 * HR changed stays. A migration, not the seeding repair step, so it runs once:
 * a description HR clears later is not put back.
 */
#[DataCleansing(table: 'absence_leave_types', description: 'Update the label, icon and description of the seeded work prohibition type')]
class Version1035Date20261210140000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach ([['label', 'Medical work prohibition', 'Work prohibition (pregnancy)'], ['icon', '⚕️', '🤰']] as [$column, $seeded, $now]) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('absence_leave_types')
				->set($column, $qb->createNamedParameter($now))
				->where($qb->expr()->eq('key', $qb->createNamedParameter('work_prohibition')))
				->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($seeded)));
			$qb->executeStatement();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('absence_leave_types')
			->set('description', $qb->createNamedParameter(SeedConfidentialLeaveTypes::WORK_PROHIBITION_DESCRIPTION))
			->where($qb->expr()->eq('key', $qb->createNamedParameter('work_prohibition')))
			->andWhere($qb->expr()->isNull('description'));
		$qb->executeStatement();
	}
}
