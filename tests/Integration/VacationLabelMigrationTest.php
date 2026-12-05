<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\Migration\Version1030Date20261205110000;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The seeded annual type is called "Vacation" after the upgrade (§3.2), unless
 * HR named it themselves.
 */
class VacationLabelMigrationTest extends TestCase {
	private string $label = '';

	protected function setUp(): void {
		parent::setUp();
		$this->label = $this->annualLabel();
		self::assertNotSame('', $this->label, 'seeded type annual');
	}

	protected function tearDown(): void {
		$this->setAnnualLabel($this->label);
		parent::tearDown();
	}

	public function testTheSeededNameBecomesVacation(): void {
		$this->setAnnualLabel('Annual leave');

		$this->migrate();

		self::assertSame('Vacation', $this->annualLabel());
	}

	public function testANameHrChoseStays(): void {
		$this->setAnnualLabel('Holidays');

		$this->migrate();

		self::assertSame('Holidays', $this->annualLabel());
	}

	private function migrate(): void {
		Server::get(Version1030Date20261205110000::class)->postSchemaChange($this->createMock(IOutput::class), fn (): ISchemaWrapper => $this->createMock(ISchemaWrapper::class), []);
	}

	private function setAnnualLabel(string $label): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('absence_leave_types')->set('label', $qb->createNamedParameter($label))
			->where($qb->expr()->eq('key', $qb->createNamedParameter('annual')))
			->executeStatement();
	}

	private function annualLabel(): string {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('label')->from('absence_leave_types')->where($qb->expr()->eq('key', $qb->createNamedParameter('annual')));
		$result = $qb->executeQuery();
		$label = (string)$result->fetchOne();
		$result->closeCursor();
		return $label;
	}
}
