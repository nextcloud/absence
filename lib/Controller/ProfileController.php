<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\PresenceService;
use OCA\Absence\Service\ProfileService;
use OCA\Absence\Service\TimelineService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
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
 * @psalm-import-type AbsenceProfileCarryOver from ResponseDefinitions
 * @psalm-import-type AbsenceTimelineEntry from ResponseDefinitions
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
		private TimelineService $timelines,
		private ClockService $clock,
		private EntitlementValidator $validator,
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
	#[ApiRoute(verb: 'GET', url: '/api/v1/profiles/{uid}')]
	public function show(string $uid): DataResponse {
		return $this->handle(fn () => $this->profiles->get((string)$this->userId, $uid));
	}

	/**
	 * Everything that happened to someone in a year
	 *
	 * The person themselves, their manager and HR: the changes of their vacation
	 * days and of their leave, newest first, and for the person and HR the
	 * changes of their profile. Notes and free text are for HR.
	 *
	 * @param string $uid The person
	 * @param ?int $year The year the events happened in, the current one when left out
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceTimelineEntry>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The events, newest first
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/profiles/{uid}/timeline')]
	public function timeline(string $uid, ?int $year = null): DataResponse {
		return $this->handle(function () use ($uid, $year): array {
			$year ??= (int)substr($this->clock->userToday(), 0, 4);
			$this->validator->assertYear($year);
			return $this->timelines->forEmployee((string)$this->userId, $uid, $year);
		});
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
	#[ApiRoute(verb: 'PUT', url: '/api/v1/profiles/{uid}/contract')]
	public function updateContract(string $uid, ?string $start = null, ?string $end = null, array $periods = []): DataResponse {
		return $this->handle(function () use ($uid, $start, $end, $periods) {
			$this->permission->assertHr((string)$this->userId);
			$this->employees->assertContinuous($this->employees->validate($start, $end, $periods));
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

	/**
	 * Set or remove someone's own carry-over rule (HR)
	 *
	 * HR overrides the company carry-over setting for one employee, from the next
	 * year rollover on. Without a policy, the person follows the company setting again.
	 *
	 * @param string $uid The employee
	 * @param 'none'|'capped'|'unlimited'|null $policy The rule; null for the company setting
	 * @param ?float $cap The most days carried over, for `capped`
	 * @param ?string $expiry The day carried-over days expire, `MM-DD`, empty for never; not for `none`
	 * @return DataResponse<Http::STATUS_OK, AbsenceProfileCarryOver, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The rule as stored, with the company setting
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/profiles/{uid}/carryover')]
	public function updateCarryOver(string $uid, ?string $policy = null, ?float $cap = null, ?string $expiry = null): DataResponse {
		return $this->handle(function () use ($uid, $policy, $cap, $expiry) {
			$this->permission->assertHr((string)$this->userId);
			$override = $policy === null ? null : ['policy' => $policy, 'cap' => $cap, 'expiry' => $expiry];
			$saved = $this->employees->saveCarryOver($uid, $override, $this->userId);
			$this->logger->info('Absence action: carryover_rule_changed', [
				'app' => 'absence',
				'action' => 'carryover_rule_changed',
				'actor' => $this->userId,
				'employee' => $uid,
			]);
			return $this->profiles->carryOver($saved);
		});
	}

	/**
	 * Set someone's holiday region code (HR)
	 *
	 * For a person who has not set it, or set only their country. The change
	 * goes to their history and the admin audit log, like one they make.
	 *
	 * @param string $uid The employee
	 * @param string $code A country like `DE` or a region like `DE-BY`; empty for none
	 * @return DataResponse<Http::STATUS_OK, array{regionCode: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The code as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/profiles/{uid}/region')]
	public function updateRegion(string $uid, string $code = ''): DataResponse {
		return $this->handle(function () use ($uid, $code): array {
			$this->permission->assertHr((string)$this->userId);
			$this->employees->saveRegion($uid, strtoupper(trim($code)), $this->userId);
			return ['regionCode' => $this->employees->regionCodeOf($uid)];
		});
	}

	/**
	 * Approve the holiday region code someone asked for (HR)
	 *
	 * It becomes their region code, and they hear of it.
	 *
	 * @param string $uid The employee
	 * @return DataResponse<Http::STATUS_OK, array{regionCode: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Their region code now
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: No change is waiting
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/profiles/{uid}/region/approve')]
	public function approveRegion(string $uid): DataResponse {
		return $this->decideRegion($uid, true);
	}

	/**
	 * Reject the holiday region code someone asked for (HR)
	 *
	 * Their region code stays, and they hear of it.
	 *
	 * @param string $uid The employee
	 * @return DataResponse<Http::STATUS_OK, array{regionCode: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Their region code, unchanged
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: No change is waiting
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/profiles/{uid}/region/reject')]
	public function rejectRegion(string $uid): DataResponse {
		return $this->decideRegion($uid, false);
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, array{regionCode: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 */
	private function decideRegion(string $uid, bool $approve): DataResponse {
		return $this->handle(function () use ($uid, $approve): array {
			$this->permission->assertHr((string)$this->userId);
			return ['regionCode' => $this->employees->decideRegion((string)$this->userId, $uid, $approve)];
		});
	}
}
