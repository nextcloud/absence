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
 * @extends QBMapper<RequestEvent>
 */
class RequestEventMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'absence_request_events', RequestEvent::class);
	}

	/**
	 * The full chronological history for a request.
	 *
	 * @return list<RequestEvent>
	 */
	public function findForRequest(int $requestId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * The events of some types for many requests, oldest first per request.
	 *
	 * @param list<int> $requestIds
	 * @param list<string> $types
	 * @return list<RequestEvent>
	 */
	public function findOfTypesForRequests(array $requestIds, array $types): array {
		$events = [];
		// Oracle accepts at most 1000 values in one IN() list; a request's events all share one chunk
		foreach (array_chunk($requestIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('request_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->in('event_type', $qb->createNamedParameter($types, IQueryBuilder::PARAM_STR_ARRAY)))
				->orderBy('created_at', 'ASC')
				->addOrderBy('id', 'ASC');
			array_push($events, ...$this->findEntities($qb));
		}
		return $events;
	}

	/**
	 * The events of the requests written between two instants, the end excluded.
	 *
	 * @param list<int> $requestIds
	 * @return list<RequestEvent> oldest first
	 */
	public function findForRequestsBetween(array $requestIds, \DateTime $from, \DateTime $to): array {
		$events = [];
		// Oracle accepts at most 1000 values in one IN() list
		foreach (array_chunk($requestIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('request_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
				->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
				->orderBy('created_at', 'ASC')
				->addOrderBy('id', 'ASC');
			array_push($events, ...$this->findEntities($qb));
		}
		return $events;
	}

	/**
	 * @param list<int> $requestIds
	 */
	public function deleteForRequests(array $requestIds): void {
		// Oracle accepts at most 1000 values in one IN() list.
		foreach (array_chunk($requestIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getTableName())
				->where($qb->expr()->in('request_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
	}
}
