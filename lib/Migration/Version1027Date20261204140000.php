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
 * The out-of-office and the working days the app set for each person (§10.1).
 */
class Version1027Date20261204140000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('absence_presence');
		if ($table->hasColumn('ooo_request')) {
			return null;
		}
		$table->addColumn('ooo_request', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('ooo_signature', Types::STRING, ['notnull' => false, 'length' => 40]);
		$table->addColumn('work_weekdays', Types::STRING, ['notnull' => false, 'length' => 16]);
		return $schema;
	}
}
