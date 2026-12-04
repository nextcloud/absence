<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\Entity;

/**
 * The carry-over rule HR set for one employee (§6.2), from the rollover into a
 * year on, until the next row starts. A row without a policy goes back to the
 * company setting.
 *
 * @method string getEmployeeUid()
 * @method void setEmployeeUid(string $uid)
 * @method int getFromYear()
 * @method void setFromYear(int $year)
 * @method ?string getPolicy()
 * @method void setPolicy(?string $policy)
 * @method ?float getCap()
 * @method void setCap(?float $cap)
 * @method ?string getExpiry()
 * @method void setExpiry(?string $expiry)
 */
class CarryOverRule extends Entity {
	protected string $employeeUid = '';
	protected int $fromYear = 0;
	protected ?string $policy = null;
	protected ?float $cap = null;
	// 'MM-DD', null for none: Oracle would turn an empty string into null anyway
	protected ?string $expiry = null;

	public function __construct() {
		$this->addType('employeeUid', 'string');
		$this->addType('fromYear', 'integer');
		$this->addType('policy', 'string');
		$this->addType('cap', 'float');
		$this->addType('expiry', 'string');
	}
}
