<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The seeded categories of sick leave stay confidential but are no longer HR's
 * alone (§5.7): the person and their manager see them too, nobody else does,
 * colleagues and other managers still see "Absent". What was written while they
 * were HR-only stays with HR. HR can make one HR-only again.
 */
#[DataCleansing(table: 'absence_leave_types', description: 'The seeded sick leave categories are no longer HR-only')]
class Version1032Date20261207120000 extends SimpleMigrationStep {
	private const SICK_CATEGORIES = ['child_sick', 'doctors_note', 'work_prohibition'];

	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('absence_leave_types')
			->set('hr_only', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->in('key', $qb->createNamedParameter(self::SICK_CATEGORIES, IQueryBuilder::PARAM_STR_ARRAY)));
		$qb->executeStatement();
	}
}
