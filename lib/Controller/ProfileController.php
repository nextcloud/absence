<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\PresenceService;
use OCA\Absence\Service\ProfileService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AbsenceContract from ResponseDefinitions
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceProfile from ResponseDefinitions
 */
class ProfileController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private ProfileService $profiles,
		private EmployeeService $employees,
		private PermissionService $permission,
		private LoggerInterface $logger,
		private IL10N $l,
		private PresenceService $presence,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Someone's profile
	 *
	 * The person themselves, their manager and HR.
	 *
	 * @param string $uid The person
	 * @return DataResponse<Http::STATUS_OK, AbsenceProfile, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The profile
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function show(string $uid): DataResponse {
		return $this->handle(fn () => $this->profiles->get((string)$this->userId, $uid));
	}

	/**
	 * Replace someone's contract (HR)
	 *
	 * HR enters someone's start and end date and working pattern.
	 *
	 * @param string $uid The employee
	 * @param ?string $start The first day of employment, `YYYY-MM-DD`; empty or null clears it
	 * @param ?string $end The last day of employment, `YYYY-MM-DD`; empty or null clears it
	 * @param list<array{from: ?string, weekdays: list<int>, percent: ?int}> $periods The working patterns, each from a day on
	 * @return DataResponse<Http::STATUS_OK, AbsenceContract, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The contract as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function updateContract(string $uid, ?string $start = null, ?string $end = null, array $periods = []): DataResponse {
		return $this->handle(function () use ($uid, $start, $end, $periods) {
			$this->permission->assertHr((string)$this->userId);
			$contract = $this->employees->saveContract($uid, $start, $end, $periods, $this->userId);
			// Their working hours follow the new working days
			$this->presence->reconcile($uid);
			$this->logger->info('Absence action: contract_changed', [
				'app' => 'absence',
				'action' => 'contract_changed',
				'actor' => $this->userId,
				'employee' => $uid,
			]);
			return $contract;
		});
	}
}
