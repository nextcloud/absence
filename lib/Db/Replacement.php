<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A colleague who covers for an absence, from one day to another (§5.1).
 *
 * @method int getRequestId()
 * @method void setRequestId(int $requestId)
 * @method string getReplacementUid()
 * @method void setReplacementUid(string $uid)
 * @method string getFirstDay()
 * @method void setFirstDay(string $day)
 * @method string getLastDay()
 * @method void setLastDay(string $day)
 */
class Replacement extends Entity {
	protected int $requestId = 0;
	protected string $replacementUid = '';
	/** 'YYYY-MM-DD' */
	protected string $firstDay = '';
	/** 'YYYY-MM-DD' */
	protected string $lastDay = '';

	public function __construct() {
		$this->addType('requestId', 'integer');
		$this->addType('replacementUid', 'string');
		$this->addType('firstDay', 'string');
		$this->addType('lastDay', 'string');
	}

	/**
	 * Keeps the days as 'YYYY-MM-DD': Oracle reads a DATE back with a time.
	 */
	#[\Override]
	protected function setter(string $name, array $args): void {
		if (($name === 'firstDay' || $name === 'lastDay') && is_string($args[0] ?? null)) {
			$args[0] = substr($args[0], 0, 10);
		}
		parent::setter($name, $args);
	}

	public static function covering(string $uid, string $firstDay, string $lastDay): self {
		$replacement = new self();
		$replacement->setReplacementUid($uid);
		$replacement->setFirstDay($firstDay);
		$replacement->setLastDay($lastDay);
		return $replacement;
	}
}
