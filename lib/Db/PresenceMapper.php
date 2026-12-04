<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Presence>
 */
class PresenceMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'absence_presence', Presence::class);
	}

	/** The person's row, or a new one that is not stored yet */
	public function findOrNew(string $uid): Presence {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('employee_uid', $qb->createNamedParameter($uid)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			$presence = new Presence();
			$presence->setEmployeeUid($uid);
			return $presence;
		}
	}

	/**
	 * @return array<string, Presence> by uid
	 */
	public function findAllByUid(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName());
		$rows = [];
		foreach ($this->findEntities($qb) as $presence) {
			$rows[$presence->getEmployeeUid()] = $presence;
		}
		return $rows;
	}

	/** Stores the row, or deletes it once nothing is set any more */
	public function store(Presence $presence): void {
		if ($presence->getId() === null) {
			if (!$presence->isEmpty()) {
				$this->insert($presence);
			}
			return;
		}
		if ($presence->isEmpty()) {
			$this->delete($presence);
			return;
		}
		$this->update($presence);
	}
}
