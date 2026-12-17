<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use Closure;
use OCA\Absence\Db\LeaveRequest;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * What the vacation days sick leave took were (§5.6): their status then, and
 * the request they were cut from. Cancelling the sick leave gives them back in
 * that status, and not at all once that request was rejected or cancelled.
 *
 * Days taken before have no status yet: undecided ones are told apart by
 * having no decider.
 */
#[AddColumn(table: 'absence_requests', name: 'taken_status', type: ColumnType::STRING, description: 'Status of the vacation days when sick leave took them')]
#[AddColumn(table: 'absence_requests', name: 'taken_from_id', type: ColumnType::BIGINT, description: 'Request the taken days were cut from')]
#[DataCleansing(table: 'absence_requests', description: 'Set the status of undecided days taken before')]
class Version1036Date20261215100000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('absence_requests');
		if ($table->hasColumn('taken_status')) {
			return null;
		}
		$table->addColumn('taken_status', Types::STRING, ['notnull' => false, 'length' => 20]);
		$table->addColumn('taken_from_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		return $schema;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach ([LeaveRequest::STATUS_PENDING => false, LeaveRequest::STATUS_ESCALATED => true] as $status => $escalated) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('absence_requests')
				->set('taken_status', $qb->createNamedParameter($status))
				->where($qb->expr()->isNotNull('taken_by_id'))
				->andWhere($qb->expr()->isNull('taken_status'))
				->andWhere($qb->expr()->isNull('decided_by'))
				->andWhere($qb->expr()->eq('escalated', $qb->createNamedParameter($escalated, IQueryBuilder::PARAM_BOOL)));
			$qb->executeStatement();
		}
	}
}
