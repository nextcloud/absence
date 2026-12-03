<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Entitlement>
 */
class EntitlementMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'absence_entitlements', Entitlement::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function find(int $id): Entitlement {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findFor(string $employeeUid, int $year, int $typeId): Entitlement {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($employeeUid)))
			->andWhere($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type_id', $qb->createNamedParameter($typeId, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Add to the manual adjustment in the database itself, so that two
	 * corrections made at the same moment both count.
	 */
	public function addToManualAdjustment(int $id, float $delta): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('manual_adjustment', $qb->func()->add('manual_adjustment', $qb->createNamedParameter($delta)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * @return list<Entitlement>
	 */
	public function findForEmployee(string $employeeUid, ?int $year = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($employeeUid)));
		if ($year !== null) {
			$qb->andWhere($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)));
		}
		$qb->orderBy('year', 'DESC');
		return $this->findEntities($qb);
	}

	public function deleteForEmployee(string $employeeUid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($employeeUid)))
			->executeStatement();
	}

	/**
	 * The first year anybody has an entitlement for, null without any.
	 */
	public function firstYear(): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->min('year'))->from($this->getTableName());
		$year = $qb->executeQuery()->fetchOne();
		return $year === null || $year === false ? null : (int)$year;
	}

	/**
	 * @return Entitlement[]
	 */
	public function findForYear(int $year): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
}
