<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\DropColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The replacement column of a request goes: its value moved to
 * absence_replacements in {@see Version1032Date20261210120000}.
 */
#[DropColumn(table: 'absence_requests', name: 'replacement_uid', description: 'Replaced by absence_replacements')]
class Version1033Date20261210120100 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('absence_requests');
		if (!$table->hasColumn('replacement_uid')) {
			return null;
		}
		$table->dropColumn('replacement_uid');
		return $schema;
	}
}
