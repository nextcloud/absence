<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Service\SickLeaveService;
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
 * Sick leave after it is reported (§5.6): back, still sick, still going on.
 *
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceRequest from ResponseDefinitions
 * @psalm-import-type AbsenceSickToday from ResponseDefinitions
 */
class SickController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private SickLeaveService $sickLeave,
		private RequestService $requests,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Say someone is back from sick leave
	 *
	 * The person, their manager or HR. The sick leave ends the day before.
	 *
	 * @param int $id The sick leave
	 * @param ?string $firstDayBack The first day back at work, `YYYY-MM-DD`; today when left out
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The sick leave after the change
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/back')]
	public function back(int $id, ?string $firstDayBack = null): DataResponse {
		return $this->handle(fn () => $this->requests->serializeForActor((string)$this->userId, $this->sickLeave->back((string)$this->userId, $id, $firstDayBack)));
	}

	/**
	 * Make sick leave longer
	 *
	 * The person, their manager or HR.
	 *
	 * @param int $id The sick leave
	 * @param ?string $until The new last day, `YYYY-MM-DD`; left out, it runs on with no end date
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The sick leave after the change
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/extend')]
	public function extend(int $id, ?string $until = null): DataResponse {
		return $this->handle(fn () => $this->requests->serializeForActor((string)$this->userId, $this->sickLeave->extend((string)$this->userId, $id, $until)));
	}

	/**
	 * Who is off sick today
	 *
	 * Everybody for HR, their reports for a manager, nobody for anyone else.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceSickToday>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Who is off sick today
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/sick/today')]
	public function today(): DataResponse {
		return $this->handle(fn (): array => $this->sickLeave->offSickToday((string)$this->userId));
	}

	/**
	 * Confirm that sick leave with no end date still goes on
	 *
	 * The manager or HR. They are asked again after the confirmation period.
	 *
	 * @param int $id The sick leave
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The sick leave
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/confirm')]
	public function confirm(int $id): DataResponse {
		return $this->handle(fn () => $this->requests->serializeForActor((string)$this->userId, $this->sickLeave->confirm((string)$this->userId, $id)));
	}
}
