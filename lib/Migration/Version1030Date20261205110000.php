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
 * Names the seeded `annual` type "Vacation", the word colleagues see for it
 * (§3.2, §8), where it still has its seeded name. A name HR chose stays.
 */
#[DataCleansing(table: 'absence_leave_types', description: 'Rename the seeded annual leave type to Vacation')]
class Version1030Date20261205110000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('absence_leave_types')
			->set('label', $qb->createNamedParameter('Vacation'))
			->where($qb->expr()->eq('key', $qb->createNamedParameter('annual')))
			->andWhere($qb->expr()->eq('label', $qb->createNamedParameter('Annual leave')));
		$qb->executeStatement();
	}
}
