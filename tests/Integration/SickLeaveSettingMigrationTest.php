<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Migration\Version1029Date20261205100000;
use OCA\Absence\Service\ConfigService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The upgrade to three words (§8, §12): the setting that showed every leave
 * type or none becomes whether colleagues may see sick leave.
 */
class SickLeaveSettingMigrationTest extends TestCase {
	private const OLD_KEY = 'shared_calendar_visibility';

	private IAppConfig $appConfig;
	private ?bool $before = null;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = Server::get(IAppConfig::class);
		if ($this->appConfig->hasKey(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, true)) {
			$this->before = $this->appConfig->getValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK);
		}
	}

	protected function tearDown(): void {
		$this->deleteOldKey();
		$this->appConfig->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK);
		if ($this->before !== null) {
			$this->appConfig->setValueBool(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, $this->before);
		}
		parent::tearDown();
	}

	/**
	 * @return array<string, array{?string, bool}>
	 */
	public static function oldSettings(): array {
		return [
			'types revealed' => ['reveal', true],
			'types hidden' => ['neutral', false],
			'never changed: hidden by default' => [null, false],
		];
	}

	#[DataProvider('oldSettings')]
	public function testTheOldSettingDecidesWhetherColleaguesSeeSickLeave(?string $old, bool $colleaguesSeeSick): void {
		$this->appConfig->deleteKey(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK);
		$this->deleteOldKey();
		if ($old !== null) {
			// As earlier versions stored it
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->insert('appconfig')->values([
				'appid' => $qb->createNamedParameter(ConfigService::APP_ID),
				'configkey' => $qb->createNamedParameter(self::OLD_KEY),
				'configvalue' => $qb->createNamedParameter($old),
				'type' => $qb->createNamedParameter(IAppConfig::VALUE_STRING, IQueryBuilder::PARAM_INT),
				'lazy' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		}
		$this->appConfig->clearCache();

		$this->migrate();

		self::assertTrue($this->appConfig->hasKey(ConfigService::APP_ID, ConfigLexicon::KEY_COLLEAGUES_SEE_SICK, true), 'stored, not left to the default');
		self::assertSame($colleaguesSeeSick, Server::get(ConfigService::class)->colleaguesSeeSickLeave());
		self::assertNull($this->oldValue(), 'the old setting is gone');
	}

	private function migrate(): void {
		Server::get(Version1029Date20261205100000::class)->postSchemaChange($this->createMock(IOutput::class), fn (): ISchemaWrapper => $this->createMock(ISchemaWrapper::class), []);
	}

	private function oldValue(): ?string {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('configvalue')->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(ConfigService::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(self::OLD_KEY)));
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();
		return $value === false ? null : (string)$value;
	}

	private function deleteOldKey(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(ConfigService::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(self::OLD_KEY)))
			->executeStatement();
	}
}
