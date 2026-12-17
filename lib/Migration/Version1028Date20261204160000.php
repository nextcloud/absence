<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The carry-over rule HR sets for one employee instead of the company setting
 * (§6.2), from the rollover into a year on.
 */
#[CreateTable(table: 'absence_carryover', columns: ['id', 'employee_uid', 'from_year', 'policy', 'cap', 'expiry'], description: 'Carry-over overrides per person')]
class Version1028Date20261204160000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('absence_carryover')) {
			return null;
		}
		$table = $schema->createTable('absence_carryover');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('employee_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
		// The first year whose rollover and expiry follow this row
		$table->addColumn('from_year', Types::INTEGER, ['notnull' => true]);
		// none | capped | unlimited; null for the company setting
		$table->addColumn('policy', Types::STRING, ['notnull' => false, 'length' => 16]);
		$table->addColumn('cap', Types::FLOAT, ['notnull' => false]);
		// MM-DD; null for none
		$table->addColumn('expiry', Types::STRING, ['notnull' => false, 'length' => 5]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['employee_uid', 'from_year'], 'absence_co_uid_year');
		return $schema;
	}
}
