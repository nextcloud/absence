<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\Exception\AbsenceException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\ClockService;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\ExportService;
use OCA\Absence\Service\PermissionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\EventDispatcher\IEventDispatcher;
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
		private EntitlementValidator $validator,
		private IEventDispatcher $dispatcher,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The leave requests of a range as CSV (HR)
	 *
	 * @param string $from The first day, `YYYY-MM-DD`
	 * @param string $to The last day, `YYYY-MM-DD`
	 * @param ?string $group Only the employees in this group
	 * @param ?string $manager Only the direct reports of this manager
	 * @param ?string $region Only the people of this region code; a country, such as `DE`, keeps its regions
	 * @param ?string $employeeUid Only this person
	 * @param ?int $typeId Only this leave type
	 * @param ?string $status Only these statuses, separated by commas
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
	#[ApiRoute(verb: 'GET', url: '/api/v1/export/requests')]
	public function requests(string $from, string $to, ?string $group = null, ?string $manager = null, ?string $region = null, ?string $employeeUid = null, ?int $typeId = null, ?string $status = null): DataResponse|DataDownloadResponse {
		try {
			$this->permission->assertHr((string)$this->userId);
			$statuses = array_values(array_filter(array_map('trim', explode(',', (string)$status)), static fn (string $one): bool => $one !== ''));
			$filters = ['group' => $group, 'manager' => $manager, 'region' => $region, 'employeeUid' => $employeeUid, 'typeId' => $typeId, 'statuses' => $statuses];
			$export = $this->service->requestsCsv($from, $to, $filters);
		} catch (AbsenceException $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		}
		$this->dispatcher->dispatchTyped(Operation::RequestsExported->event(
			'Absence requests from %s to %s exported by %s with filters %s',
			['from' => $from, 'to' => $to, 'actor' => (string)$this->userId, 'filters' => (string)json_encode(array_filter($filters, static fn ($value): bool => $value !== null && $value !== []))],
		));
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
	#[ApiRoute(verb: 'GET', url: '/api/v1/export/balances')]
	public function balances(?int $year = null, ?string $group = null): DataResponse|DataDownloadResponse {
		try {
			$this->permission->assertHr((string)$this->userId);
			$year ??= $this->clock->userYear();
			$this->validator->assertYear($year);
			$export = $this->service->balancesCsv($year, $group);
		} catch (AbsenceException $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		}
		$this->dispatcher->dispatchTyped(Operation::BalancesExported->event(
			'Absence balances of %s for group "%s" exported by %s',
			['year' => $year, 'group' => (string)$group, 'actor' => (string)$this->userId],
		));
		return new DataDownloadResponse($export['content'], $export['filename'], 'text/csv');
	}
}
