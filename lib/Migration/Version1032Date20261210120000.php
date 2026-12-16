<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The replacements of a request get their own table, so that more than one
 * colleague can cover for one absence, each for part of it (§5.1). The one a
 * request had covers it whole.
 */
#[CreateTable(table: 'absence_replacements', columns: ['id', 'request_id', 'replacement_uid', 'first_day', 'last_day'], description: 'Replacements per request and period')]
#[DataCleansing(table: 'absence_replacements', description: 'Copy the replacement of each request')]
class Version1032Date20261210120000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('absence_replacements')) {
			return null;
		}
		$table = $schema->createTable('absence_replacements');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('request_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('replacement_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('first_day', Types::DATE, ['notnull' => true]);
		$table->addColumn('last_day', Types::DATE, ['notnull' => true]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['request_id'], 'absence_repl_request');
		$table->addIndex(['replacement_uid'], 'absence_repl_uid');
		return $schema;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->getTable('absence_requests')->hasColumn('replacement_uid')) {
			return;
		}
		// Run again after a failed upgrade, it adds nothing twice
		$copied = $this->db->getQueryBuilder();
		$copied->select('request_id')->from('absence_replacements');
		$result = $copied->executeQuery();
		$done = array_flip(array_map(intval(...), $result->fetchFirstColumn()));
		$result->closeCursor();

		$select = $this->db->getQueryBuilder();
		$select->select('id', 'replacement_uid', 'start_date', 'end_date')
			->from('absence_requests')
			// Not `<> ''` in SQL: Oracle stores '' as NULL, and the comparison then matches nothing
			->where($select->expr()->isNotNull('replacement_uid'));
		$result = $select->executeQuery();
		$insert = $this->db->getQueryBuilder();
		$insert->insert('absence_replacements')->values([
			'request_id' => $insert->createParameter('request_id'),
			'replacement_uid' => $insert->createParameter('replacement_uid'),
			'first_day' => $insert->createParameter('first_day'),
			'last_day' => $insert->createParameter('last_day'),
		]);
		while (($row = $result->fetch()) !== false) {
			if (isset($done[(int)$row['id']]) || (string)$row['replacement_uid'] === '') {
				continue;
			}
			$insert->setParameter('request_id', (int)$row['id'], IQueryBuilder::PARAM_INT)
				->setParameter('replacement_uid', (string)$row['replacement_uid'])
				->setParameter('first_day', self::day($row['start_date']))
				->setParameter('last_day', self::day($row['end_date']))
				->executeStatement();
		}
		$result->closeCursor();
	}

	/** A DATE column as read back: some databases add a time */
	private static function day(mixed $value): string {
		return substr((string)$value, 0, 10);
	}
}
