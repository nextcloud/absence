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
 * The reference to a request's event in the stored team calendar goes (§3.1):
 * `Version1019…` deleted that calendar and cleared the column, and nothing has
 * written it since.
 */
#[DropColumn(table: 'absence_requests', name: 'calendar_event_uri', description: 'Calendar event URI no longer used')]
class Version1031Date20261205120000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('absence_requests') || !$schema->getTable('absence_requests')->hasColumn('calendar_event_uri')) {
			return null;
		}
		$schema->getTable('absence_requests')->dropColumn('calendar_event_uri');
		return $schema;
	}
}
