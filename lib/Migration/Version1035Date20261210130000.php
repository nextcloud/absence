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
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Which sick leave took the days of a vacation (§5.6), so they are vacation
 * again when that sick leave is cancelled.
 */
class Version1035Date20261210130000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('absence_requests');
		if ($table->hasColumn('taken_by_id')) {
			return null;
		}
		$table->addColumn('taken_by_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addIndex(['taken_by_id'], 'absence_req_taken_by');
		return $schema;
	}
}
