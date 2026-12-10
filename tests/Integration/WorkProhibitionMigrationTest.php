<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Integration;

use OCA\Absence\Migration\SeedConfidentialLeaveTypes;
use OCA\Absence\Migration\Version1035Date20261210140000;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The seeded work prohibition says it is for pregnancy after the upgrade (§3.2),
 * in what HR left as seeded.
 */
class WorkProhibitionMigrationTest extends TestCase {
	/** @var array{label: string, icon: string, description: ?string} */
	private array $before;

	protected function setUp(): void {
		parent::setUp();
		$this->before = $this->type();
		self::assertNotSame('', $this->before['label'], 'seeded type work_prohibition');
	}

	protected function tearDown(): void {
		$this->setType($this->before);
		parent::tearDown();
	}

	public function testTheSeededTypeSaysItIsForPregnancy(): void {
		$this->setType(['label' => 'Medical work prohibition', 'icon' => '⚕️', 'description' => null]);

		$this->migrate();

		self::assertSame(['label' => 'Work prohibition (pregnancy)', 'icon' => '🤰', 'description' => SeedConfidentialLeaveTypes::WORK_PROHIBITION_DESCRIPTION], $this->type());
	}

	public function testWhatHrChangedStays(): void {
		$this->setType(['label' => 'Beschäftigungsverbot', 'icon' => '🛑', 'description' => 'Ask HR first']);

		$this->migrate();

		self::assertSame(['label' => 'Beschäftigungsverbot', 'icon' => '🛑', 'description' => 'Ask HR first'], $this->type());
	}

	private function migrate(): void {
		Server::get(Version1035Date20261210140000::class)->postSchemaChange($this->createMock(IOutput::class), fn (): ISchemaWrapper => $this->createMock(ISchemaWrapper::class), []);
	}

	/** @param array{label: string, icon: string, description: ?string} $values */
	private function setType(array $values): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('absence_leave_types')
			->set('label', $qb->createNamedParameter($values['label']))
			->set('icon', $qb->createNamedParameter($values['icon']))
			->set('description', $qb->createNamedParameter($values['description']))
			->where($qb->expr()->eq('key', $qb->createNamedParameter('work_prohibition')))
			->executeStatement();
	}

	/** @return array{label: string, icon: string, description: ?string} */
	private function type(): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('label', 'icon', 'description')->from('absence_leave_types')->where($qb->expr()->eq('key', $qb->createNamedParameter('work_prohibition')));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return ['label' => (string)($row['label'] ?? ''), 'icon' => (string)($row['icon'] ?? ''), 'description' => isset($row['description']) ? (string)$row['description'] : null];
	}
}
