<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\PermissionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceLeaveType from ResponseDefinitions
 */
class LeaveTypeController extends OCSController {
	use ApiControllerTrait;

	// Must stay within the column lengths in Version1000Date20260710000000.
	private const MAX_KEY_LENGTH = 32;
	private const MAX_LABEL_LENGTH = 128;
	private const MAX_ICON_LENGTH = 16;
	private const MAX_DESCRIPTION_LENGTH = 500;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private LeaveTypeMapper $mapper,
		private PermissionService $permission,
		private IL10N $l,
		private LoggerInterface $logger,
		private IEventDispatcher $dispatcher,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The leave types
	 *
	 * Confidential types are left out for anyone but HR.
	 *
	 * @param bool $onlyEnabled Only the enabled ones
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceLeaveType>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The leave types
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/leave-types')]
	public function index(bool $onlyEnabled = false): DataResponse {
		// Confidential categories (§5.7) are withheld from non-HR viewers — the
		// names themselves are the sensitive part.
		return $this->handle(fn () => array_map(
			static fn ($t) => $t->jsonSerialize(),
			$this->permission->filterVisibleTypes((string)$this->userId, $this->mapper->findAll($onlyEnabled)),
		));
	}

	/**
	 * Add a leave type (HR)
	 *
	 * A new type is always enabled.
	 *
	 * @param string $key A unique key
	 * @param string $label The name
	 * @param string $color A hex color such as `#0082c9`
	 * @param string $icon An emoji
	 * @param bool $countsAgainstBalance Whether the days count against a balance
	 * @param bool $requiresApproval Whether a manager decides
	 * @param bool $requiresNote Whether a reason is required
	 * @param bool $requiresReplacement Whether a replacement is required
	 * @param bool $employeeRequestable Whether employees ask for it themselves, rather than HR recording it
	 * @param bool $hrOnly Whether the type is confidential, only visible to HR
	 * @param int $sortOrder Where it is listed
	 * @param string $description When to pick it, shown to people choosing a type; empty for none
	 * @return DataResponse<Http::STATUS_OK, AbsenceLeaveType, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The leave type as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/leave-types')]
	public function create(string $key, string $label, string $color = '#0082c9', string $icon = '🌴', bool $countsAgainstBalance = false, bool $requiresApproval = true, bool $requiresNote = false, bool $requiresReplacement = false, bool $employeeRequestable = true, bool $hrOnly = false, int $sortOrder = 0, string $description = ''): DataResponse {
		return $this->handle(function () use ($key, $label, $color, $icon, $countsAgainstBalance, $requiresApproval, $requiresNote, $requiresReplacement, $employeeRequestable, $hrOnly, $sortOrder, $description) {
			$this->permission->assertHr((string)$this->userId);
			$this->assertValidColor($color);
			$this->assertValidText('key', $key, self::MAX_KEY_LENGTH, required: true);
			$this->assertValidText('label', $label, self::MAX_LABEL_LENGTH, required: true);
			$this->assertValidText('icon', $icon, self::MAX_ICON_LENGTH, required: false);
			$this->assertValidText('description', $description, self::MAX_DESCRIPTION_LENGTH, required: false);
			// The key is unique in the schema; check first so a duplicate is a clean
			// 422 instead of a database exception surfacing as a 500.
			foreach ($this->mapper->findAll() as $existing) {
				if ($existing->getKey() === $key) {
					throw new ValidationException($this->l->t('A leave type with this key already exists.'));
				}
			}
			$type = new LeaveType();
			$type->setKey($key);
			$type->setLabel($label);
			$type->setColor($color);
			$type->setIcon($icon);
			$type->setCountsAgainstBalance($countsAgainstBalance);
			$type->setRequiresApproval($requiresApproval);
			$type->setRequiresNote($requiresNote);
			$type->setRequiresReplacement($requiresReplacement);
			$type->setEmployeeRequestable($employeeRequestable);
			$type->setHrOnly($hrOnly);
			$type->setEnabled(true);
			$type->setSortOrder($sortOrder);
			$type->setDescription(self::storedDescription($description));
			$this->assertConfidentialIsHrRecorded($type);
			$type = $this->mapper->insert($type);
			$this->logger->info('Absence action: leave_type_created', ['app' => 'absence', 'action' => 'leave_type_created', 'actor' => $this->userId, 'typeId' => $type->getId(), 'key' => $type->getKey()]);
			$this->dispatcher->dispatchTyped(Operation::LeaveTypeCreated->event('Absence leave type %s created by %s', ['leaveTypeId' => (string)$type->getId(), 'actor' => (string)$this->userId]));
			return $type->jsonSerialize();
		});
	}

	/**
	 * Change a leave type (HR)
	 *
	 * The key cannot change; a field left out stays as it is.
	 *
	 * @param int $id The leave type
	 * @param ?string $label The name
	 * @param ?string $color A hex color such as `#0082c9`
	 * @param ?string $icon An emoji
	 * @param ?bool $countsAgainstBalance Whether the days count against a balance
	 * @param ?bool $requiresApproval Whether a manager decides
	 * @param ?bool $requiresNote Whether a reason is required
	 * @param ?bool $requiresReplacement Whether a replacement is required
	 * @param ?bool $employeeRequestable Whether employees ask for it themselves, rather than HR recording it
	 * @param ?bool $hrOnly Whether the type is confidential, only visible to HR
	 * @param ?bool $enabled Whether it can be chosen
	 * @param ?int $sortOrder Where it is listed
	 * @param ?string $description When to pick it, shown to people choosing a type; empty for none
	 * @return DataResponse<Http::STATUS_OK, AbsenceLeaveType, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The leave type as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/leave-types/{id}')]
	public function update(int $id, ?string $label = null, ?string $color = null, ?string $icon = null, ?bool $countsAgainstBalance = null, ?bool $requiresApproval = null, ?bool $requiresNote = null, ?bool $requiresReplacement = null, ?bool $employeeRequestable = null, ?bool $hrOnly = null, ?bool $enabled = null, ?int $sortOrder = null, ?string $description = null): DataResponse {
		return $this->handle(function () use ($id, $label, $color, $icon, $countsAgainstBalance, $requiresApproval, $requiresNote, $requiresReplacement, $employeeRequestable, $hrOnly, $enabled, $sortOrder, $description) {
			$this->permission->assertHr((string)$this->userId);
			try {
				$type = $this->mapper->find($id);
			} catch (DoesNotExistException) {
				throw new NotFoundException($this->l->t('Leave type not found'));
			}
			if ($label !== null) {
				$this->assertValidText('label', $label, self::MAX_LABEL_LENGTH, required: true);
				$type->setLabel($label);
			}
			if ($color !== null) {
				$this->assertValidColor($color);
				$type->setColor($color);
			}
			if ($icon !== null) {
				$this->assertValidText('icon', $icon, self::MAX_ICON_LENGTH, required: false);
				$type->setIcon($icon);
			}
			if ($countsAgainstBalance !== null) {
				$type->setCountsAgainstBalance($countsAgainstBalance);
			}
			if ($requiresApproval !== null) {
				$type->setRequiresApproval($requiresApproval);
			}
			if ($requiresNote !== null) {
				$type->setRequiresNote($requiresNote);
			}
			if ($requiresReplacement !== null) {
				$type->setRequiresReplacement($requiresReplacement);
			}
			if ($employeeRequestable !== null) {
				$type->setEmployeeRequestable($employeeRequestable);
			}
			if ($hrOnly !== null) {
				$type->setHrOnly($hrOnly);
			}
			$this->assertConfidentialIsHrRecorded($type);
			if ($enabled !== null) {
				$type->setEnabled($enabled);
			}
			if ($sortOrder !== null) {
				$type->setSortOrder($sortOrder);
			}
			if ($description !== null) {
				$this->assertValidText('description', $description, self::MAX_DESCRIPTION_LENGTH, required: false);
				$type->setDescription(self::storedDescription($description));
			}
			$type = $this->mapper->update($type);
			$this->logger->info('Absence action: leave_type_updated', ['app' => 'absence', 'action' => 'leave_type_updated', 'actor' => $this->userId, 'typeId' => $type->getId(), 'key' => $type->getKey(), 'enabled' => $type->getEnabled()]);
			$this->dispatcher->dispatchTyped(Operation::LeaveTypeUpdated->event('Absence leave type %s updated by %s', ['leaveTypeId' => (string)$type->getId(), 'actor' => (string)$this->userId]));
			return $type->jsonSerialize();
		});
	}

	/**
	 * A confidential type is by definition HR-recorded: were it self-requestable,
	 * the employee would pick from a list that must not contain it, and the
	 * self-service paths would write records their own author may not read back
	 * in full (§5.7).
	 *
	 * @throws ValidationException
	 */
	private function assertConfidentialIsHrRecorded(LeaveType $type): void {
		if ($type->getHrOnly() && $type->getEmployeeRequestable()) {
			throw new ValidationException($this->l->t('A confidential leave type must be HR-recorded: disable self-request first.'));
		}
	}

	/**
	 * The color is rendered into CSS on the client (custom properties and a
	 * `color-mix(...)` background). Restrict it to a plain hex color so no other CSS
	 * tokens (e.g. an attacker-hosted `url(...)`) can be smuggled through.
	 *
	 * @throws ValidationException
	 */
	private function assertValidColor(string $color): void {
		if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})\z/', $color) !== 1) {
			throw new ValidationException($this->l->t('The colour must be a hex value like #0082c9.'));
		}
	}

	/**
	 * Reject text that is empty (when required) or longer than its database column,
	 * so an over-long value is a clean 422 rather than a database exception.
	 *
	 * @throws ValidationException
	 */
	/** Null rather than '', which Oracle stores as NULL anyway */
	private static function storedDescription(string $description): ?string {
		$description = trim($description);
		return $description === '' ? null : $description;
	}

	private function assertValidText(string $field, string $value, int $maxLength, bool $required): void {
		if ($required && trim($value) === '') {
			throw new ValidationException($this->l->t('The %s cannot be empty.', [$field]));
		}
		if (mb_strlen($value) > $maxLength) {
			throw new ValidationException($this->l->t('The %1$s is too long (max %2$s characters).', [$field, (string)$maxLength]));
		}
	}

	/**
	 * Disable a leave type (HR)
	 *
	 * Leave already recorded keeps it.
	 *
	 * @param int $id The leave type
	 * @return DataResponse<Http::STATUS_OK, AbsenceLeaveType, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The leave type as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/leave-types/{id}')]
	public function destroy(int $id): DataResponse {
		return $this->handle(function () use ($id) {
			$this->permission->assertHr((string)$this->userId);
			try {
				$type = $this->mapper->find($id);
			} catch (DoesNotExistException) {
				throw new NotFoundException($this->l->t('Leave type not found'));
			}
			// Soft-disable rather than hard delete to preserve historical requests (§3.2).
			$type->setEnabled(false);
			$type = $this->mapper->update($type);
			$this->logger->info('Absence action: leave_type_disabled', ['app' => 'absence', 'action' => 'leave_type_disabled', 'actor' => $this->userId, 'typeId' => $type->getId(), 'key' => $type->getKey()]);
			$this->dispatcher->dispatchTyped(Operation::LeaveTypeDisabled->event('Absence leave type %s disabled by %s', ['leaveTypeId' => (string)$type->getId(), 'actor' => (string)$this->userId]));
			return $type->jsonSerialize();
		});
	}
}
