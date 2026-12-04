<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\Entity;

/**
 * What the app set for one person in other apps (§10.1). Empty once nothing
 * is set, and then not stored.
 *
 * @method string getEmployeeUid()
 * @method void setEmployeeUid(string $uid)
 * @method ?string getStatusMessage()
 * @method void setStatusMessage(?string $messageId)
 * @method ?int getOooRequest()
 * @method void setOooRequest(?int $requestId)
 * @method ?string getOooSignature()
 * @method void setOooSignature(?string $signature)
 * @method ?string getWorkWeekdays()
 * @method void setWorkWeekdays(?string $weekdays)
 */
class Presence extends Entity {
	protected string $employeeUid = '';
	/** The predefined user status message the app set, null for none */
	protected ?string $statusMessage = null;
	/** The request the out-of-office was set for; kept while the person changed it, so it is not set again */
	protected ?int $oooRequest = null;
	/** What the app wrote to the out-of-office, null once it is not the app's */
	protected ?string $oooSignature = null;
	/** The weekdays (CSV) last switched on in the working hours */
	protected ?string $workWeekdays = null;

	public function __construct() {
		$this->addType('employeeUid', 'string');
		$this->addType('statusMessage', 'string');
		$this->addType('oooRequest', 'integer');
		$this->addType('oooSignature', 'string');
		$this->addType('workWeekdays', 'string');
	}

	public function isEmpty(): bool {
		return $this->statusMessage === null && $this->oooRequest === null && $this->oooSignature === null && $this->workWeekdays === null;
	}
}
