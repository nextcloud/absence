<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\Db\Holiday;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\DateRangeTrait;
use OCA\Absence\Service\EntitlementValidator;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\PermissionService;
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
 * Public holidays (§7.2): everyone reads them; HR maintains them, and so does
 * everyone else once HR or an admin allows it.
 *
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceHoliday from ResponseDefinitions
 * @psalm-import-type AbsenceHolidayAddedChange from ResponseDefinitions
 * @psalm-import-type AbsenceHolidayChangedChange from ResponseDefinitions
 * @psalm-import-type AbsenceHolidayEditorsChange from ResponseDefinitions
 * @psalm-import-type AbsenceHolidayImport from ResponseDefinitions
 * @psalm-import-type AbsenceHolidayImportedChange from ResponseDefinitions
 * @psalm-import-type AbsenceHolidayListed from ResponseDefinitions
 */
class HolidayController extends OCSController {
	use ApiControllerTrait;
	use DateRangeTrait;

	// The request dialog asks for last year to next year in one call.
	private const MAX_RANGE_DAYS = 1096;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private HolidayService $service,
		private PermissionService $permission,
		private EntitlementValidator $validator,
		private IL10N $l,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The public holidays of a year
	 *
	 * A recurring holiday is listed on its date in that year.
	 *
	 * @param int $year The year, 2000 to 2100
	 * @param ?string $region Only this region code; empty for every region
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceHolidayListed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The holidays
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/holidays')]
	public function index(int $year, ?string $region = null): DataResponse {
		return $this->handle(function () use ($year, $region) {
			$this->validator->assertYear($year);
			return array_map(
				function (Holiday $h): array {
					$holiday = $this->serialize($h);
					return [
						...$holiday,
						'createdByName' => $this->name($holiday['createdBy']),
						'updatedByName' => $this->name($holiday['updatedBy']),
					];
				},
				$this->service->listForYear($year, $region === '' ? null : $region),
			);
		});
	}

	/**
	 * The recent changes to the public holidays
	 *
	 * Newest first, the last 200. Who made them is for the employees and HR.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceHolidayAddedChange|AbsenceHolidayChangedChange|AbsenceHolidayImportedChange|AbsenceHolidayEditorsChange>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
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
	#[ApiRoute(verb: 'GET', url: '/api/v1/holidays/history')]
	public function history(): DataResponse {
		return $this->handle(function () {
			$showActors = $this->permission->isEmployeeOrHr((string)$this->userId);
			return array_map(
				function (array $change) use ($showActors): array {
					if (!$showActors) {
						$change['actorUid'] = null;
					}
					// The detail is stored as JSON: its shape follows the action
					/** @var AbsenceHolidayAddedChange|AbsenceHolidayChangedChange|AbsenceHolidayImportedChange|AbsenceHolidayEditorsChange $entry */
					$entry = [...$change, 'actorName' => $this->name($change['actorUid'])];
					return $entry;
				},
				$this->service->history(),
			);
		});
	}

	/**
	 * The days someone with a region code gets
	 *
	 * Its own, its country's and the everywhere ones, for the personal settings
	 * and the working-days prefill.
	 *
	 * @param string $code The region code; empty for only the everywhere days
	 * @param string $from The first day, `YYYY-MM-DD`
	 * @param string $to The last day, `YYYY-MM-DD`
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceHoliday>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The holidays
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/holidays/applying')]
	public function applying(string $code, string $from, string $to): DataResponse {
		return $this->handle(function () use ($code, $from, $to) {
			[$from, $to] = $this->assertValidRange($from, $to, self::MAX_RANGE_DAYS);
			return array_map(
				$this->serialize(...),
				$this->service->forRegions($code === '' ? [] : [$code], $from, $to),
			);
		});
	}

	/**
	 * The region codes that have public holidays
	 *
	 * `*` included.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<string>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The region codes
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/holidays/regions')]
	public function regions(): DataResponse {
		return $this->handle(fn () => $this->service->regions());
	}

	/**
	 * Add a public holiday
	 *
	 * HR, or every employee when the setting allows it.
	 *
	 * @param string $date The day, `YYYY-MM-DD`
	 * @param string $region A country (`DE`), a subdivision (`DE-BY`) or `*` for everywhere
	 * @param string $label The name
	 * @param bool $recurring On the same day and month every year, from the year of its date on
	 * @return DataResponse<Http::STATUS_OK, AbsenceHoliday, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The holiday as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/holidays')]
	public function create(string $date, string $region, string $label, bool $recurring = false): DataResponse {
		return $this->handle(function () use ($date, $region, $label, $recurring) {
			$this->permission->assertCanEditHolidays((string)$this->userId);
			$holiday = $this->service->create($date, $region, $label, $recurring, $this->userId);
			$this->log('holiday_created', $holiday);
			return $this->serialize($holiday);
		});
	}

	/**
	 * Change a public holiday
	 *
	 * Every field is replaced.
	 *
	 * @param int $id The holiday
	 * @param string $date The day, `YYYY-MM-DD`
	 * @param string $region A country (`DE`), a subdivision (`DE-BY`) or `*` for everywhere
	 * @param string $label The name
	 * @param bool $recurring On the same day and month every year, from the year of its date on
	 * @return DataResponse<Http::STATUS_OK, AbsenceHoliday, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The holiday as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/holidays/{id}')]
	public function update(int $id, string $date, string $region, string $label, bool $recurring = false): DataResponse {
		return $this->handle(function () use ($id, $date, $region, $label, $recurring) {
			$this->permission->assertCanEditHolidays((string)$this->userId);
			$holiday = $this->service->update($id, $date, $region, $label, $recurring, $this->userId);
			$this->log('holiday_updated', $holiday);
			return $this->serialize($holiday);
		});
	}

	/**
	 * Remove a public holiday
	 *
	 * @param int $id The holiday
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The holiday is gone
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/holidays/{id}')]
	public function destroy(int $id): DataResponse {
		return $this->handle(function () use ($id) {
			$this->permission->assertCanEditHolidays((string)$this->userId);
			$this->log('holiday_deleted', $this->service->delete($id, $this->userId));
			return [];
		});
	}

	/**
	 * Import a list of public holidays (HR)
	 *
	 * With `dryRun` only says what it would add. HR only, even when everyone may
	 * edit single holidays.
	 *
	 * @param string $json The list as text
	 * @param bool $dryRun Only say what would be added
	 * @return DataResponse<Http::STATUS_OK, AbsenceHolidayImport, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: What is, or was, added
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/holidays/import')]
	public function import(string $json, bool $dryRun = false): DataResponse {
		return $this->handle(function () use ($json, $dryRun) {
			$this->permission->assertHr((string)$this->userId);
			$result = $dryRun ? $this->service->plan($json) : $this->service->import($json, $this->userId);
			if (!$dryRun) {
				$this->logger->info('Absence action: holidays_imported', ['app' => 'absence', 'action' => 'holidays_imported', 'actor' => $this->userId, 'added' => count($result['new']), 'existing' => $result['existing']]);
			}
			return $result;
		});
	}

	/**
	 * A holiday as the API sends it. Who added and who changed it is for the
	 * employees and HR.
	 *
	 * @return AbsenceHoliday
	 */
	private function serialize(Holiday $holiday): array {
		$data = $holiday->jsonSerialize();
		if (!$this->permission->isEmployeeOrHr((string)$this->userId)) {
			$data['createdBy'] = null;
			$data['updatedBy'] = null;
		}
		return $data;
	}

	private function name(?string $uid): ?string {
		return $uid === null ? null : ($this->userManager->getDisplayName($uid) ?? $this->l->t('Deleted account'));
	}

	private function log(string $action, Holiday $holiday): void {
		$this->logger->info('Absence action: ' . $action, ['app' => 'absence', 'action' => $action, 'actor' => $this->userId, 'holidayId' => $holiday->getId(), 'region' => $holiday->getRegion(), 'date' => $holiday->getDate()]);
	}
}
