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
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds a description to leave types: a line HR writes to tell people when to
 * pick one, shown where they choose it.
 */
#[AddColumn(table: 'absence_leave_types', name: 'description', type: ColumnType::STRING, description: 'Description of a leave type')]
class Version1033Date20261207130000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('absence_leave_types');
		if ($table->hasColumn('description')) {
			return null;
		}
		$table->addColumn('description', Types::STRING, ['notnull' => false, 'length' => 500]);
		return $schema;
	}
}
