<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\BalanceService;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\ReportService;
use OCA\Absence\Service\VacationHistory;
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
 * @psalm-import-type AbsenceEmployeeBalance from ResponseDefinitions
 * @psalm-import-type AbsenceEmployeeBalanceRow from ResponseDefinitions
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceVacationYear from ResponseDefinitions
 */
class BalanceController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private BalanceService $balanceService,
		private ReportService $reportService,
		private PermissionService $permission,
		private IL10N $l,
		private LoggerInterface $logger,
		private EntitlementValidator $validator,
		private VacationHistory $vacationHistory,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The current user's balances
	 *
	 * Without a year: the current one, plus every year with entitlements or leave.
	 * Rows of confidential leave types are left out for anyone but HR.
	 *
	 * @param ?int $year The year
	 * @return DataResponse<Http::STATUS_OK, AbsenceEmployeeBalance, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The balances
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/balance')]
	public function mine(?int $year = null): DataResponse {
		return $this->handle(function () use ($year) {
			if ($year !== null) {
				$this->validator->assertYear($year);
			}
			return $this->withheldForViewer($this->balanceService->getBalance((string)$this->userId, $year, true));
		});
	}

	/**
	 * An employee's balances
	 *
	 * For their manager and HR. Without a year: the current one, plus every year
	 * with entitlements or leave.
	 *
	 * @param string $uid The employee
	 * @param ?int $year The year
	 * @return DataResponse<Http::STATUS_OK, AbsenceEmployeeBalance, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The balances
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/{uid}/balance')]
	public function forEmployee(string $uid, ?int $year = null): DataResponse {
		return $this->handle(function () use ($uid, $year) {
			if (!$this->permission->canViewBalanceOf((string)$this->userId, $uid)) {
				throw new ForbiddenException($this->l->t('Not allowed to view this balance'));
			}
			if ($year !== null) {
				$this->validator->assertYear($year);
			}
			return $this->withheldForViewer($this->balanceService->getBalance($uid, $year));
		});
	}

	/**
	 * An employee's vacation, year by year
	 *
	 * For the person, their manager and HR: what they had, what was carried in
	 * and what of it expired, the adjustments, what they took and what was left.
	 * The notes of the adjustments are for HR only.
	 *
	 * @param string $uid The employee
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceVacationYear>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The years, the newest first
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/{uid}/vacation-history')]
	public function history(string $uid): DataResponse {
		return $this->handle(fn () => $this->vacationHistory->forEmployee((string)$this->userId, $uid));
	}

	/**
	 * The balances of the caller's direct reports
	 *
	 * Not HR-gated: the manager relationship itself is the permission ({@see
	 * PermissionService::canViewBalanceOf()} already grants a manager each
	 * report's balance one by one; this is the same data for the same people, in
	 * one call). For a non-manager the list is empty.
	 *
	 * @param ?int $year The year, the current one when left out
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceEmployeeBalanceRow>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: One row per report and leave type
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/team/balances')]
	public function team(?int $year = null): DataResponse {
		return $this->handle(function () use ($year): array {
			$year ??= $this->balanceService->currentYear();
			$this->validator->assertYear($year);
			$rows = $this->reportService->teamBalances((string)$this->userId, $year);
			return $this->permission->filterVisibleBalanceRows((string)$this->userId, $rows);
		});
	}

	/**
	 * @param AbsenceEmployeeBalance $balance
	 * @return AbsenceEmployeeBalance
	 */
	private function withheldForViewer(array $balance): array {
		$balance['balances'] = $this->permission->filterVisibleBalanceRows((string)$this->userId, $balance['balances']);
		return $balance;
	}
}
