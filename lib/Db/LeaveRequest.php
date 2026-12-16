<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getEmployeeUid()
 * @method void setEmployeeUid(string $employeeUid)
 * @method string|null getManagerUid()
 * @method void setManagerUid(?string $managerUid)
 * @method int getTypeId()
 * @method void setTypeId(int $typeId)
 * @method string getStartDate()
 * @method void setStartDate(string $startDate)
 * @method string getEndDate()
 * @method void setEndDate(string $endDate)
 * @method float getWorkingDays()
 * @method void setWorkingDays(float $workingDays)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string|null getReason()
 * @method void setReason(?string $reason)
 * @method string|null getDecidedBy()
 * @method void setDecidedBy(?string $decidedBy)
 * @method \DateTime|null getDecidedAt()
 * @method void setDecidedAt(?\DateTime $decidedAt)
 * @method string|null getDecisionComment()
 * @method void setDecisionComment(?string $decisionComment)
 * @method bool getEscalated()
 * @method void setEscalated(bool $escalated)
 * @method bool getDisability()
 * @method void setDisability(bool $disability)
 * @method int|null getSupersedesId()
 * @method void setSupersedesId(?int $supersedesId)
 * @method int|null getTakenById()
 * @method void setTakenById(?int $takenById)
 * @method string|null getTakenStatus()
 * @method void setTakenStatus(?string $takenStatus)
 * @method int|null getTakenFromId()
 * @method void setTakenFromId(?int $takenFromId)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 * @method bool getOpenEnded()
 * @method void setOpenEnded(bool $openEnded)
 * @method \DateTime|null getConfirmedAt()
 * @method void setConfirmedAt(?\DateTime $confirmedAt)
 *
 * @psalm-type LeaveRequestJson = array{
 *     id: int,
 *     employeeUid: string,
 *     managerUid: ?string,
 *     typeId: int,
 *     startDate: string,
 *     endDate: string,
 *     workingDays: float,
 *     status: string,
 *     reason: ?string,
 *     decidedBy: ?string,
 *     decidedAt: ?string,
 *     decisionComment: ?string,
 *     escalated: bool,
 *     disability: bool,
 *     supersedesId: ?int,
 *     createdAt: ?string,
 *     updatedAt: ?string,
 *     openEnded: bool,
 * }
 */
class LeaveRequest extends Entity implements \JsonSerializable {
	// Status enum values (see spec §4)
	public const STATUS_PENDING = 'PENDING';
	public const STATUS_ESCALATED = 'ESCALATED';
	public const STATUS_APPROVED = 'APPROVED';
	public const STATUS_REJECTED = 'REJECTED';
	public const STATUS_CANCELLED = 'CANCELLED';
	public const STATUS_WITHDRAWAL_PENDING = 'WITHDRAWAL_PENDING';

	/** Statuses that occupy the "pending" balance bucket (§4.2). */
	public const PENDING_STATUSES = [self::STATUS_PENDING, self::STATUS_ESCALATED];
	/**
	 * Statuses that occupy the "used" balance bucket (§4.2).
	 *
	 * WITHDRAWAL_PENDING belongs here, not in "pending": the leave was approved and
	 * remains in force — it holds its dates and its calendar entry — until the
	 * withdrawal is decided. Counting it as merely "pending" would drop it out of
	 * `used` (and therefore `remaining = entitlement − used`), over-stating what is
	 * left and, at year-end, carrying over days the employee has not got back.
	 * `available = entitlement − used − pending` is unchanged either way.
	 */
	public const USED_STATUSES = [self::STATUS_APPROVED, self::STATUS_WITHDRAWAL_PENDING];
	/** Terminal statuses that can no longer transition. */
	public const TERMINAL_STATUSES = [self::STATUS_REJECTED, self::STATUS_CANCELLED];
	/** Non-terminal statuses used for overlap detection. */
	public const ACTIVE_STATUSES = [self::STATUS_PENDING, self::STATUS_ESCALATED, self::STATUS_APPROVED, self::STATUS_WITHDRAWAL_PENDING];

	protected string $employeeUid = '';
	protected ?string $managerUid = null;
	protected int $typeId = 0;
	protected string $startDate = '';
	protected string $endDate = '';
	protected float $workingDays = 0.0;
	protected string $status = self::STATUS_PENDING;
	protected ?string $reason = null;
	protected ?string $decidedBy = null;
	protected ?\DateTime $decidedAt = null;
	protected ?string $decisionComment = null;
	protected bool $escalated = false;
	/** HR-only flag (§5.8): disability-related leave. Withheld from non-HR viewers. */
	protected bool $disability = false;
	protected ?int $supersedesId = null;
	/** Vacation days sick leave took (§5.6): the sick leave, so they are vacation again if it is cancelled. */
	protected ?int $takenById = null;
	/** The status the days had when sick leave took them, which they get back with them. */
	protected ?string $takenStatus = null;
	/** The request days sick leave took were cut from, when they were not the whole of it. */
	protected ?int $takenFromId = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;
	/** Sick leave with no known end (§5.6): it runs until the person is back, its end moves to today each day. */
	protected bool $openEnded = false;
	/** When somebody last said open-ended sick leave is still going on. */
	protected ?\DateTime $confirmedAt = null;

	public function __construct() {
		$this->addType('typeId', 'integer');
		$this->addType('workingDays', 'float');
		$this->addType('decidedAt', 'datetime');
		$this->addType('escalated', 'boolean');
		$this->addType('disability', 'boolean');
		$this->addType('supersedesId', 'integer');
		$this->addType('takenById', 'integer');
		$this->addType('takenFromId', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
		$this->addType('openEnded', 'boolean');
		$this->addType('confirmedAt', 'datetime');
	}

	/**
	 * @return LeaveRequestJson
	 */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'employeeUid' => $this->employeeUid,
			'managerUid' => $this->managerUid,
			'typeId' => $this->typeId,
			'startDate' => $this->startDate,
			'endDate' => $this->endDate,
			'workingDays' => $this->workingDays,
			'status' => $this->status,
			'reason' => $this->reason,
			'decidedBy' => $this->decidedBy,
			'decidedAt' => $this->decidedAt?->format(\DateTimeInterface::ATOM),
			'decisionComment' => $this->decisionComment,
			'escalated' => $this->escalated,
			'disability' => $this->disability,
			'supersedesId' => $this->supersedesId,
			'createdAt' => $this->createdAt?->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt?->format(\DateTimeInterface::ATOM),
			'openEnded' => $this->openEnded,
		];
	}
}
