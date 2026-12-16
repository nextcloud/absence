<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\InsightsService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\ReportService;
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
 * @psalm-import-type AbsenceEmployeeBalanceRow from ResponseDefinitions
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceInsights from ResponseDefinitions
 * @psalm-import-type AbsenceSickLeaveReport from ResponseDefinitions
 * @psalm-import-type AbsenceTrends from ResponseDefinitions
 */
class ReportController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private ReportService $service,
		private InsightsService $insights,
		private PermissionService $permission,
		private ClockService $clock,
		private IL10N $l,
		private LoggerInterface $logger,
		private EntitlementValidator $validator,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The HR Insights: approval health, most sick days, leave utilization and outstanding liability (HR)
	 *
	 * HR only: diagnostic data about named people.
	 *
	 * @param ?int $year The year, the current one when left out
	 * @return DataResponse<Http::STATUS_OK, AbsenceInsights, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The insights
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/reports/insights')]
	public function insights(?int $year = null): DataResponse {
		return $this->handle(function () use ($year) {
			$this->permission->assertHr((string)$this->userId);
			$year ??= $this->clock->userYear();
			$this->validator->assertYear($year);
			return $this->insights->getInsights($year);
		});
	}

	/**
	 * Everybody's balances (HR)
	 *
	 * @param ?int $year The year, the current one when left out
	 * @param ?string $group Only the employees in this group
	 * @param ?string $manager Only the direct reports of this manager
	 * @param ?string $region Only the people of this region code; a country, such as `DE`, keeps its regions
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceEmployeeBalanceRow>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: One row per employee and leave type
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/reports/balances')]
	public function balances(?int $year = null, ?string $group = null, ?string $manager = null, ?string $region = null): DataResponse {
		return $this->handle(function () use ($year, $group, $manager, $region) {
			$this->permission->assertHr((string)$this->userId);
			$year ??= $this->clock->userYear();
			$this->validator->assertYear($year);
			return $this->service->balancesReport($year, $group, $manager, $region);
		});
	}

	/**
	 * The sick leave of every employee, most days first (HR)
	 *
	 * HR only: this is health-adjacent data about named people, so unlike the
	 * coverage views it is never visible to line managers.
	 *
	 * @param ?int $year The year, the current one when left out
	 * @param ?string $group Only the employees in this group
	 * @param ?int $typeId Count this leave type instead of the one keyed `sick`
	 * @param ?string $manager Only the direct reports of this manager
	 * @param ?string $region Only the people of this region code; a country, such as `DE`, keeps its regions
	 * @return DataResponse<Http::STATUS_OK, AbsenceSickLeaveReport, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The report
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/reports/sick-leave')]
	public function sickLeave(?int $year = null, ?string $group = null, ?int $typeId = null, ?string $manager = null, ?string $region = null): DataResponse {
		return $this->handle(function () use ($year, $group, $typeId, $manager, $region) {
			$this->permission->assertHr((string)$this->userId);
			$year ??= $this->clock->userYear();
			$this->validator->assertYear($year);
			return $this->service->sickLeaveReport($year, $group, $typeId, $manager, $region);
		});
	}

	/**
	 * Approved leave per month and per leave type (HR)
	 *
	 * @param string $from The first day, `YYYY-MM-DD`
	 * @param string $to The last day, `YYYY-MM-DD`
	 * @param ?string $group Only the employees in this group
	 * @param ?string $manager Only the direct reports of this manager
	 * @param ?string $region Only the people of this region code; a country, such as `DE`, keeps its regions
	 * @return DataResponse<Http::STATUS_OK, AbsenceTrends, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The trends
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/reports/trends')]
	public function trends(string $from, string $to, ?string $group = null, ?string $manager = null, ?string $region = null): DataResponse {
		return $this->handle(function () use ($from, $to, $group, $manager, $region) {
			$this->permission->assertHr((string)$this->userId);
			return $this->service->trends($from, $to, $group, $manager, $region);
		});
	}
}
