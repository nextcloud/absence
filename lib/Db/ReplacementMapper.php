<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Replacement>
 */
class ReplacementMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'absence_replacements', Replacement::class);
	}

	/**
	 * @param list<int> $requestIds
	 * @return array<int, list<Replacement>> by request id, each in the order they cover
	 */
	public function findForRequests(array $requestIds): array {
		$byRequest = [];
		foreach (array_chunk(array_values(array_unique($requestIds)), 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in('request_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('first_day')
				->addOrderBy('id');
			foreach ($this->findEntities($qb) as $replacement) {
				$byRequest[$replacement->getRequestId()][] = $replacement;
			}
		}
		return $byRequest;
	}

	/**
	 * Who the person covers for, on days from $from to $to ('Y-m-d', inclusive).
	 * Any request status: the caller keeps the ones it wants.
	 *
	 * @return list<Replacement> by first day
	 */
	public function findCoveredBy(string $uid, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('replacement_uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->lte('first_day', $qb->createNamedParameter($to)))
			->andWhere($qb->expr()->gte('last_day', $qb->createNamedParameter($from)))
			->orderBy('first_day')
			->addOrderBy('id');
		return $this->findEntities($qb);
	}

	/**
	 * Puts these replacements on the request instead of the ones it had.
	 *
	 * @param list<Replacement> $replacements
	 */
	public function replaceForRequest(int $requestId, array $replacements): void {
		$this->deleteForRequests([$requestId]);
		foreach ($replacements as $replacement) {
			$row = Replacement::covering($replacement->getReplacementUid(), $replacement->getFirstDay(), $replacement->getLastDay());
			$row->setRequestId($requestId);
			$this->insert($row);
		}
	}

	/**
	 * @param list<int> $requestIds
	 */
	public function deleteForRequests(array $requestIds): void {
		foreach (array_chunk($requestIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getTableName())
				->where($qb->expr()->in('request_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
	}
}
