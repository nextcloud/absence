<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<CarryOverRule>
 */
class CarryOverRuleMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'absence_carryover', CarryOverRule::class);
	}

	/**
	 * Everybody's rules: at most two per person HR gave one, so the whole table
	 * is small.
	 *
	 * @return list<CarryOverRule> by person, oldest first
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->orderBy('employee_uid', 'ASC')->addOrderBy('from_year', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @return list<CarryOverRule> oldest first
	 */
	public function findForEmployee(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($uid)))
			->orderBy('from_year', 'ASC');
		return $this->findEntities($qb);
	}

	public function deleteForEmployee(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($uid)))
			->executeStatement();
	}
}
