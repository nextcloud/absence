<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use Closure;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Service\ConfigService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Removes the empty holiday country and region values earlier versions stored
 * for people without one, or with a region code that is a country only (§7.2).
 * Oracle keeps an empty string as NULL, and reading everybody's values then
 * fails on Nextcloud 36. A missing value reads as empty, as before.
 */
#[DataCleansing(table: 'preferences', description: 'Delete empty holiday country and region settings')]
class Version1025Date20261204090000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('preferences')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(ConfigService::APP_ID)))
			->andWhere($qb->expr()->in('configkey', $qb->createNamedParameter([ConfigLexicon::KEY_HOLIDAY_COUNTRY, ConfigLexicon::KEY_HOLIDAY_REGION], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('configvalue'),
				$qb->expr()->emptyString('configvalue'),
			));
		$qb->executeStatement();
	}

}
