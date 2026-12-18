<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\Db\EntitlementEvent;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\EntitlementService;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\ProRataService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AbsenceDefaultPreview from ResponseDefinitions
 * @psalm-import-type AbsenceEntitlement from ResponseDefinitions
 * @psalm-import-type AbsenceNextYear from ResponseDefinitions
 * @psalm-import-type AbsenceEntitlementBulkResult from ResponseDefinitions
 * @psalm-import-type AbsenceEntitlementEvent from ResponseDefinitions
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceProRata from ResponseDefinitions
 */
class EntitlementController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private EntitlementService $service,
		private ProRataService $proRata,
		private PermissionService $permission,
		private IL10N $l,
		private LoggerInterface $logger,
		private IUserManager $userManager,
		private EntitlementValidator $validator,
		private EmployeeService $employees,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * An employee's stored entitlements (HR)
	 *
	 * @param string $employeeUid The employee
	 * @param ?int $year Only this year
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceEntitlement>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The entitlements
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/entitlements')]
	public function index(string $employeeUid, ?int $year = null): DataResponse {
		return $this->handle(function () use ($employeeUid, $year) {
			$this->permission->assertHr((string)$this->userId);
			if ($year !== null) {
				$this->validator->assertYear($year);
			}
			return array_map(static fn ($e) => $e->jsonSerialize(), $this->service->listForEmployee($employeeUid, $year));
		});
	}

	/**
	 * Set an employee's entitlement for a year and leave type (HR)
	 *
	 * Creates it when there is none. A figure left out stays as it is; sending
	 * both `manualAdjustment` and `adjustmentDelta` is refused.
	 *
	 * @param string $employeeUid The employee
	 * @param int $year The year
	 * @param int $typeId The leave type
	 * @param ?float $baseDays The days the year gives
	 * @param ?float $carryOverDays The days carried over from the year before
	 * @param ?float $manualAdjustment Sets the manual adjustment
	 * @param ?float $adjustmentDelta Adds to the manual adjustment
	 * @param ?string $adjustmentNote Why the adjustment changed
	 * @return DataResponse<Http::STATUS_OK, AbsenceEntitlement, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The entitlement as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/entitlements')]
	public function create(string $employeeUid, int $year, int $typeId, ?float $baseDays = null, ?float $carryOverDays = null, ?float $manualAdjustment = null, ?float $adjustmentDelta = null, #[\SensitiveParameter] ?string $adjustmentNote = null): DataResponse {
		return $this->handle(function () use ($employeeUid, $year, $typeId, $baseDays, $carryOverDays, $manualAdjustment, $adjustmentDelta, $adjustmentNote) {
			$this->permission->assertHr((string)$this->userId);
			$data = array_filter([
				'baseDays' => $baseDays,
				'carryOverDays' => $carryOverDays,
				'manualAdjustment' => $manualAdjustment,
				'adjustmentDelta' => $adjustmentDelta,
				'adjustmentNote' => $adjustmentNote,
			], static fn ($v) => $v !== null);
			return $this->service->setForEmployee((string)$this->userId, $employeeUid, $year, $typeId, $data)->jsonSerialize();
		});
	}

	/**
	 * Change a stored entitlement (HR)
	 *
	 * A figure left out stays as it is; sending both `manualAdjustment` and
	 * `adjustmentDelta` is refused.
	 *
	 * @param int $id The entitlement
	 * @param ?float $baseDays The days the year gives
	 * @param ?float $carryOverDays The days carried over from the year before
	 * @param ?float $manualAdjustment Sets the manual adjustment
	 * @param ?float $adjustmentDelta Adds to the manual adjustment
	 * @param ?string $adjustmentNote Why the adjustment changed
	 * @return DataResponse<Http::STATUS_OK, AbsenceEntitlement, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The entitlement as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/entitlements/{id}')]
	public function update(int $id, ?float $baseDays = null, ?float $carryOverDays = null, ?float $manualAdjustment = null, ?float $adjustmentDelta = null, #[\SensitiveParameter] ?string $adjustmentNote = null): DataResponse {
		return $this->handle(function () use ($id, $baseDays, $carryOverDays, $manualAdjustment, $adjustmentDelta, $adjustmentNote) {
			$this->permission->assertHr((string)$this->userId);
			$data = array_filter([
				'baseDays' => $baseDays,
				'carryOverDays' => $carryOverDays,
				'manualAdjustment' => $manualAdjustment,
				'adjustmentDelta' => $adjustmentDelta,
				'adjustmentNote' => $adjustmentNote,
			], static fn ($v) => $v !== null);
			return $this->service->update((string)$this->userId, $id, $data)->jsonSerialize();
		});
	}

	/**
	 * Who changed an entitlement, which figure, from what to what, and why (HR)
	 *
	 * Oldest first, one entry per figure per save (§6.1).
	 *
	 * @param int $id The entitlement
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceEntitlementEvent>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The changes
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/entitlements/{id}/history')]
	public function history(int $id): DataResponse {
		return $this->handle(function () use ($id) {
			$this->permission->assertHr((string)$this->userId);
			// One lookup per person, however many changes they made.
			$names = [];
			$history = [];
			foreach ($this->service->historyFor($id) as $event) {
				$uid = $event->getActorUid();
				$name = null;
				// A change made without a user (occ) has no actor to name, and the
				// jobs' actor is no account, even where an account has its uid
				if ($uid !== null && $uid !== EntitlementEvent::ACTOR_SYSTEM) {
					$name = $names[$uid] ??= $this->userManager->getDisplayName($uid) ?? $this->l->t('Deleted account');
				}
				$history[] = [...$event->jsonSerialize(), 'actorName' => $name];
			}
			return $history;
		});
	}

	/**
	 * What a changed default would give each employee who works the year
	 *
	 * For HR to pick who gets it before the default changes (§6.1). Only the
	 * people whose days would change are listed, without the caller.
	 *
	 * @param float $from The default as it is
	 * @param float $to The new default
	 * @param int $year The year the new default counts from: this year or the next
	 * @return DataResponse<Http::STATUS_OK, AbsenceDefaultPreview, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Whose days would change, and how many keep theirs
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/entitlements/default-preview')]
	public function defaultPreview(float $from, float $to, int $year): DataResponse {
		return $this->handle(function () use ($from, $to, $year) {
			$this->permission->assertCanManageSettings((string)$this->userId);
			return $this->service->previewDefault((string)$this->userId, $from, $to, $year);
		});
	}

	/**
	 * Give a changed default to the chosen employees
	 *
	 * Worked out again as the preview does: somebody it would not change is
	 * left alone, and the caller's own entitlement is left to somebody else from HR.
	 *
	 * @param float $from The old default
	 * @param float $to The new default
	 * @param int $year The year the new default counts from: this year or the next
	 * @param list<string> $uids The employees who get it
	 * @return DataResponse<Http::STATUS_OK, AbsenceEntitlementBulkResult, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: How many changed
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/entitlements/apply-default')]
	public function applyDefault(float $from, float $to, int $year, array $uids = []): DataResponse {
		return $this->handle(function () use ($from, $to, $year, $uids) {
			$this->permission->assertCanManageSettings((string)$this->userId);
			return $this->service->applyDefault((string)$this->userId, $from, $to, $year, $uids);
		});
	}

	/**
	 * What the next year would give an employee's vacation
	 *
	 * For the person, their manager and HR: the base days the rollover
	 * continues and the days it would carry over from what is left now, if
	 * nothing else changes (§6.2a). Null when the contract ends this year.
	 *
	 * @param string $uid The employee
	 * @return DataResponse<Http::STATUS_OK, AbsenceNextYear|null, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The estimate, null without one
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/{uid}/next-year')]
	public function nextYear(string $uid): DataResponse {
		return $this->handle(function () use ($uid) {
			if (!$this->permission->canViewBalanceOf((string)$this->userId, $uid)) {
				throw new ForbiddenException($this->l->t('Not allowed to view this balance'));
			}
			return $this->service->estimateNextYear($uid);
		});
	}

	/**
	 * Adjust an employee's days for a year (HR and their manager)
	 *
	 * Adds to the adjustments of the year, like the adjustment of the
	 * entitlement editor, and goes to the same history (§6.1a). The base days,
	 * carry-over and contract stay HR's.
	 *
	 * @param string $uid The employee
	 * @param int $year The year
	 * @param int $typeId The counting leave type
	 * @param float $days The whole days to add, negative to take some away
	 * @param string $note Why, for the history
	 * @return DataResponse<Http::STATUS_OK, AbsenceEntitlement, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The entitlement as adjusted
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/employees/{uid}/adjustments')]
	public function adjust(string $uid, int $year, int $typeId, float $days, #[\SensitiveParameter] string $note): DataResponse {
		return $this->handle(function () use ($uid, $year, $typeId, $days, $note) {
			$this->permission->assertCanAdjust((string)$this->userId, $uid);
			return $this->service->setForEmployee((string)$this->userId, $uid, $year, $typeId, [
				'adjustmentDelta' => $days,
				'adjustmentNote' => $note,
			])->jsonSerialize();
		});
	}

	/**
	 * What an employee's contract would give them for a year (HR)
	 *
	 * For HR to take over or not (§6.6).
	 *
	 * @param string $employeeUid The employee
	 * @param int $year The year
	 * @return DataResponse<Http::STATUS_OK, AbsenceProRata, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The suggestion
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/entitlements/pro-rata')]
	public function proRata(string $employeeUid, int $year): DataResponse {
		return $this->handle(function () use ($employeeUid, $year) {
			$this->permission->assertHr((string)$this->userId);
			$this->validator->assertYear($year);
			return $this->proRata->suggest($employeeUid, $year);
		});
	}

	/**
	 * What a contract being edited would give for a year (HR)
	 *
	 * The same figure as the pro rata, for the start, end and working days HR
	 * have entered but not saved yet (§6.6).
	 *
	 * @param int $year The year
	 * @param ?string $start The contract start, YYYY-MM-DD
	 * @param ?string $end The contract end, YYYY-MM-DD
	 * @param list<array{from: string, weekdays: list<int>, percent: ?int}> $periods The working patterns
	 * @return DataResponse<Http::STATUS_OK, AbsenceProRata, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The suggestion
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/entitlements/pro-rata')]
	public function proRataFor(int $year, ?string $start = null, ?string $end = null, array $periods = []): DataResponse {
		return $this->handle(function () use ($year, $start, $end, $periods) {
			$this->permission->assertHr((string)$this->userId);
			$this->validator->assertYear($year);
			return $this->proRata->suggestFor($year, $this->employees->validate($start, $end, $periods));
		});
	}

	/**
	 * Set the base days of every employee for a year and leave type (HR)
	 *
	 * @param int $year The year
	 * @param int $typeId The leave type
	 * @param float $baseDays The days the year gives
	 * @param ?string $group Only the employees in this group
	 * @return DataResponse<Http::STATUS_OK, AbsenceEntitlementBulkResult, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: How many changed
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/entitlements/bulk')]
	public function bulk(int $year, int $typeId, float $baseDays, ?string $group = null): DataResponse {
		return $this->handle(function () use ($year, $typeId, $baseDays, $group) {
			$this->permission->assertHr((string)$this->userId);
			return $this->service->bulkSet((string)$this->userId, $year, $typeId, $baseDays, $group);
		});
	}
}
