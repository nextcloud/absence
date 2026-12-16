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
 * What the app set in other apps for each person during their leave (§10.1), so
 * that it only ever changes or removes its own.
 */
#[CreateTable(table: 'absence_presence', columns: ['id', 'employee_uid', 'status_message'], description: 'What the app set in other apps for each person during their leave')]
class Version1026Date20261204120000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('absence_presence')) {
			return null;
		}
		$table = $schema->createTable('absence_presence');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('employee_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('status_message', Types::STRING, ['notnull' => false, 'length' => 32]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['employee_uid'], 'absence_presence_uid');
		return $schema;
	}
}
