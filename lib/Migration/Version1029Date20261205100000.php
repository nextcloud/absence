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
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Replaces the setting that showed colleagues and other apps every leave type
 * or none (`shared_calendar_visibility`, `reveal` or `neutral`) with whether
 * colleagues may see sick leave (§8, §12). Colleagues now see vacation either
 * way; sick leave stays hidden where the types were, and visible where they
 * were revealed. Not on a new install, which keeps the default.
 */
#[DataCleansing(table: 'appconfig', description: 'Turn the shared calendar visibility setting into the colleagues see sick leave setting')]
class Version1029Date20261205100000 extends SimpleMigrationStep {
	private const OLD_KEY = 'shared_calendar_visibility';

	public function __construct(
		private IDBConnection $db,
		private IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// Read from the table: the key is gone from the config lexicon
		$qb = $this->db->getQueryBuilder();
		$qb->select('configvalue')
			->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(ConfigService::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(self::OLD_KEY)));
		$result = $qb->executeQuery();
		$old = $result->fetchOne();
		$result->closeCursor();

		$this->appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, $old === 'reveal');

		$delete = $this->db->getQueryBuilder();
		$delete->delete('appconfig')
			->where($delete->expr()->eq('appid', $delete->createNamedParameter(ConfigService::APP_ID)))
			->andWhere($delete->expr()->eq('configkey', $delete->createNamedParameter(self::OLD_KEY)));
		$delete->executeStatement();
		$this->appConfig->clearCache();
	}
}
