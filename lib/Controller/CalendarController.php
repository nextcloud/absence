<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\PeopleFilter;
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
 * Events for the in-app who's-off calendar / timeline (§8, §15.2).
 *
 * @psalm-import-type AbsenceCalendar from ResponseDefinitions
 * @psalm-import-type AbsenceError from ResponseDefinitions
 */
class CalendarController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private CoverageService $service,
		private HolidayService $holidays,
		private PeopleFilter $people,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The absences for the who's-off calendar
	 *
	 * With the public holidays of the people in them, by uid (§8, §15.2).
	 *
	 * @param string $from The first day, `YYYY-MM-DD`
	 * @param string $to The last day, `YYYY-MM-DD`
	 * @param 'team'|'company' $scope The caller's team, or everyone (HR only)
	 * @param ?string $group Only the members of this group
	 * @param ?string $manager Only the direct reports of this manager
	 * @param ?string $region Only the people of this region code; a country, such as `DE`, keeps its regions
	 * @return DataResponse<Http::STATUS_OK, AbsenceCalendar, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The absences and holidays
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/calendar')]
	public function index(string $from, string $to, string $scope = 'team', ?string $group = null, ?string $manager = null, ?string $region = null): DataResponse {
		return $this->handle(function () use ($from, $to, $scope, $group, $manager, $region) {
			$uids = $this->service->resolveScopeUids((string)$this->userId, $scope, withOwnManager: true);
			// Narrows the scope, never widens it
			$kept = $this->people->uids(['group' => $group, 'manager' => $manager, 'region' => $region]);
			if ($kept !== null) {
				$uids = array_values(array_filter($uids, static fn (string $uid): bool => isset($kept[$uid])));
			}
			$coverage = $this->service->getCoverage($uids, $from, $to, null, (string)$this->userId);
			// A team is shown whole, the company only with who is off: their own
			// public holidays are shaded on their row (§15.2).
			$people = $this->service->teamPeople((string)$this->userId, $scope, $uids);
			$shown = array_values(array_unique([...array_column($people, 'uid'), ...array_column($coverage['events'], 'employeeUid')]));
			$holidays = $this->holidays->forPeople($shown, $from, $to);
			return [
				'events' => $coverage['events'],
				'people' => $people,
				// an object in JSON also when nobody has any
				'holidays' => $holidays === [] ? new \stdClass() : $holidays,
			];
		});
	}
}
