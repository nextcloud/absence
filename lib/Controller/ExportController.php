<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\Exception\AbsenceException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\ExportService;
use OCA\Absence\Service\PermissionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;

/**
 * The CSV exports (HR). Served as plain download links, so no CSRF token
 * travels with them; the role check is the actual gate.
 *
 * @psalm-import-type AbsenceError from ResponseDefinitions
 */
class ExportController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private ExportService $service,
		private PermissionService $permission,
		private ClockService $clock,
		private IL10N $l,
		private EntitlementValidator $validator,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The leave requests of a range as CSV (HR)
	 *
	 * @param string $from The first day, `YYYY-MM-DD`
	 * @param string $to The last day, `YYYY-MM-DD`
	 * @param ?string $group Only the employees in this group
	 * @return DataDownloadResponse<Http::STATUS_OK, 'text/csv', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, AbsenceError, array{}>
	 *
	 * 200: The CSV file
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function requests(string $from, string $to, ?string $group = null): DataResponse|DataDownloadResponse {
		if (!$this->permission->isHr((string)$this->userId)) {
			return new DataResponse(['message' => $this->l->t('HR role required')], Http::STATUS_FORBIDDEN);
		}
		try {
			$export = $this->service->requestsCsv($from, $to, $group);
		} catch (AbsenceException $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		}
		return new DataDownloadResponse($export['content'], $export['filename'], 'text/csv');
	}

	/**
	 * Everybody's balances of a year as CSV (HR)
	 *
	 * @param ?int $year The year, the current one when left out
	 * @param ?string $group Only the employees in this group
	 * @return DataDownloadResponse<Http::STATUS_OK, 'text/csv', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, AbsenceError, array{}>
	 *
	 * 200: The CSV file
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function balances(?int $year = null, ?string $group = null): DataResponse|DataDownloadResponse {
		if (!$this->permission->isHr((string)$this->userId)) {
			return new DataResponse(['message' => $this->l->t('HR role required')], Http::STATUS_FORBIDDEN);
		}
		try {
			$year ??= $this->clock->userYear();
			$this->validator->assertYear($year);
			$export = $this->service->balancesCsv($year, $group);
		} catch (AbsenceException $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		}
		return new DataDownloadResponse($export['content'], $export['filename'], 'text/csv');
	}
}
