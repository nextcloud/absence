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
 * @method string getKey()
 * @method void setKey(string $key)
 * @method string getLabel()
 * @method void setLabel(string $label)
 * @method string getColor()
 * @method void setColor(string $color)
 * @method string getIcon()
 * @method void setIcon(string $icon)
 * @method bool getCountsAgainstBalance()
 * @method void setCountsAgainstBalance(bool $countsAgainstBalance)
 * @method bool getRequiresApproval()
 * @method void setRequiresApproval(bool $requiresApproval)
 * @method bool getRequiresNote()
 * @method void setRequiresNote(bool $requiresNote)
 * @method bool getRequiresReplacement()
 * @method void setRequiresReplacement(bool $requiresReplacement)
 * @method bool getEmployeeRequestable()
 * @method void setEmployeeRequestable(bool $employeeRequestable)
 * @method bool getHrOnly()
 * @method void setHrOnly(bool $hrOnly)
 * @method bool getEnabled()
 * @method void setEnabled(bool $enabled)
 * @method int getSortOrder()
 * @method void setSortOrder(int $sortOrder)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 *
 * @psalm-import-type AbsenceLeaveType from ResponseDefinitions
 */
class LeaveType extends Entity implements \JsonSerializable {
	/** The seeded vacation type, whose balance the app shows by default */
	public const ANNUAL_KEY = 'annual';
	/** The type counted as sickness by default (sick-leave report, profile, insights). */
	public const SICK_KEY = 'sick';
	public const FAMILY_KEY = 'family';

	/**
	 * The parent each seeded category is recorded under (§5.7), HR-only or not.
	 * HR-only types HR adds themselves nest under sick leave, as before family
	 * leave existed.
	 */
	private const PARENT_KEYS = [
		'doctors_note' => self::SICK_KEY,
		'child_sick' => self::SICK_KEY,
		'work_prohibition' => self::SICK_KEY,
		'maternity' => self::FAMILY_KEY,
		'parental' => self::FAMILY_KEY,
		'caregiver' => self::FAMILY_KEY,
	];

	protected string $key = '';
	protected string $label = '';
	protected string $color = '#0082c9';
	protected string $icon = '🌴';
	protected bool $countsAgainstBalance = true;
	protected bool $requiresApproval = true;
	protected bool $requiresNote = false;
	/** When true, the employee must nominate a replacement colleague (§5.1). */
	protected bool $requiresReplacement = false;
	/** When false, employees cannot self-request this type; HR records it (e.g. sick leave). */
	protected bool $employeeRequestable = true;
	/**
	 * Confidential category (§5.7): recorded by HR and *visible* only to HR.
	 * Everyone else — the line manager and the employee's own views included —
	 * sees such an absence as a neutral "Absent" with dates but no category.
	 */
	protected bool $hrOnly = false;
	protected bool $enabled = true;
	protected int $sortOrder = 0;
	/** A line HR writes to tell people when to pick this type; null for none. */
	protected ?string $description = null;

	public function __construct() {
		$this->addType('countsAgainstBalance', 'boolean');
		$this->addType('requiresApproval', 'boolean');
		$this->addType('requiresNote', 'boolean');
		$this->addType('requiresReplacement', 'boolean');
		$this->addType('employeeRequestable', 'boolean');
		$this->addType('hrOnly', 'boolean');
		$this->addType('enabled', 'boolean');
		$this->addType('sortOrder', 'integer');
	}

	/**
	 * @return AbsenceLeaveType
	 */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'key' => $this->key,
			'label' => $this->label,
			'color' => $this->color,
			'icon' => $this->icon,
			'countsAgainstBalance' => $this->countsAgainstBalance,
			'requiresApproval' => $this->requiresApproval,
			'requiresNote' => $this->requiresNote,
			'requiresReplacement' => $this->requiresReplacement,
			'employeeRequestable' => $this->employeeRequestable,
			'hrOnly' => $this->hrOnly,
			'enabled' => $this->enabled,
			'sortOrder' => $this->sortOrder,
			'parentKey' => $this->getParentKey(),
			'description' => (string)$this->description,
		];
	}

	/**
	 * Key of the type this one is picked under in the record dialog (§5.7),
	 * or null when it is listed on its own. The seeded categories of sick leave
	 * nest whether HR-only or not, other types only when HR-only.
	 */
	public function getParentKey(): ?string {
		// The categories of sick leave stay under it when the person and their manager may see them too
		if ((self::PARENT_KEYS[$this->key] ?? null) === self::SICK_KEY) {
			return self::SICK_KEY;
		}
		if (!$this->hrOnly || $this->key === self::SICK_KEY || $this->key === self::FAMILY_KEY) {
			return null;
		}
		return self::PARENT_KEYS[$this->key] ?? self::SICK_KEY;
	}

	/**
	 * A confidential category of sick leave, like child sick leave, that the
	 * person and their manager see besides HR; nobody else does, colleagues and
	 * other managers see "Absent" (§5.7, §8).
	 */
	public function isSickCategory(): bool {
		return !$this->hrOnly && $this->getParentKey() === self::SICK_KEY;
	}
}
