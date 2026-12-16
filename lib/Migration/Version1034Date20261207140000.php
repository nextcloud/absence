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
 * Sick leave with no known end (§5.6): it runs until the person is back, and
 * the manager and HR say every few days that it still goes on.
 */
#[AddColumn(table: 'absence_requests', name: 'open_ended', type: ColumnType::BOOLEAN, description: 'Sick leave with no known end')]
#[AddColumn(table: 'absence_requests', name: 'confirmed_at', type: ColumnType::DATETIME, description: 'When open-ended sick leave was last confirmed to go on')]
class Version1034Date20261207140000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('absence_requests');
		if ($table->hasColumn('open_ended')) {
			return null;
		}
		$table->addColumn('open_ended', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$table->addColumn('confirmed_at', Types::DATETIME, ['notnull' => false]);
		return $schema;
	}
}
