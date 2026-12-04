<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\Entity;

/**
 * What the app set for one person during their leave (§10.1). Empty once
 * nothing is set, and then not stored.
 *
 * @method string getEmployeeUid()
 * @method void setEmployeeUid(string $uid)
 * @method ?string getStatusMessage()
 * @method void setStatusMessage(?string $messageId)
 */
class Presence extends Entity {
	protected string $employeeUid = '';
	/** The predefined user status message the app set, null for none */
	protected ?string $statusMessage = null;

	public function __construct() {
		$this->addType('employeeUid', 'string');
		$this->addType('statusMessage', 'string');
	}

	public function isEmpty(): bool {
		return $this->statusMessage === null;
	}
}
