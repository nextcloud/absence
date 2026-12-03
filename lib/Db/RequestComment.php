<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCA\Absence\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * @method int getRequestId()
 * @method void setRequestId(int $requestId)
 * @method string getAuthorUid()
 * @method void setAuthorUid(string $authorUid)
 * @method string getBody()
 * @method void setBody(string $body)
 * @method bool getConfidential()
 * @method void setConfidential(bool $confidential)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 *
 * @psalm-import-type AbsenceRequestCommentRecord from ResponseDefinitions
 */
class RequestComment extends Entity implements \JsonSerializable {
	protected int $requestId = 0;
	protected string $authorUid = '';
	protected string $body = '';
	/** Written while the request was confidential (§5.7): shown to HR alone, whatever the request's type is later. */
	protected bool $confidential = false;
	protected ?\DateTime $createdAt = null;

	public function __construct() {
		$this->addType('requestId', 'integer');
		$this->addType('confidential', 'boolean');
		$this->addType('createdAt', 'datetime');
	}

	/**
	 * @return AbsenceRequestCommentRecord
	 */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'requestId' => $this->requestId,
			'authorUid' => $this->authorUid,
			'body' => $this->body,
			'createdAt' => $this->createdAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
