<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\EmployeeService;
use OCA\Absence\Service\PersonalDefaultsService;
use OCA\Absence\Service\PresenceService;
use OCA\Absence\Service\SessionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsencePersonalSettings from ResponseDefinitions
 * @psalm-import-type AbsenceSession from ResponseDefinitions
 */
class ConfigController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private ConfigService $config,
		private PersonalDefaultsService $personalDefaults,
		private EmployeeService $employees,
		private SessionService $sessionService,
		private IL10N $l,
		private LoggerInterface $logger,
		private PresenceService $presence,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Who the current user is to the app: their roles, settings and counters
	 *
	 * @return DataResponse<Http::STATUS_OK, AbsenceSession, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Who the user is
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	public function session(): DataResponse {
		return $this->handle(fn () => $this->sessionService->getSessionInfo());
	}

	/**
	 * The current user's working weekdays and region code for the prefill
	 *
	 * @return DataResponse<Http::STATUS_OK, AbsencePersonalSettings, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The settings
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	public function personal(): DataResponse {
		return $this->handle(fn () => $this->personalDefaults->resolve((string)$this->userId));
	}

	/**
	 * Save the current user's holiday region code and sick leave privacy
	 *
	 * The country and the region; the change goes to their history. Whether they
	 * hide their sick leave from colleagues and other apps.
	 *
	 * @param array<string, mixed> $values `holiday_country`, `holiday_region` and `sick_as_out_of_office`; other keys are ignored
	 * @return DataResponse<Http::STATUS_OK, AbsencePersonalSettings, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The settings after the change
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function updatePersonal(array $values): DataResponse {
		return $this->handle(function () use ($values) {
			$uid = (string)$this->userId;
			$sickAsOutOfOffice = $values[ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE] ?? null;
			if ($sickAsOutOfOffice !== null && !is_bool($sickAsOutOfOffice)) {
				throw new ValidationException($this->l->t('This setting must be on or off.'));
			}
			$before = $this->config->getPersonalConfig($uid);
			$this->config->setPersonalValues($uid, array_map(strval(...), array_intersect_key($values, $before)));
			$code = static fn (array $c): string => ConfigService::regionCode($c[ConfigLexicon::KEY_HOLIDAY_COUNTRY], $c[ConfigLexicon::KEY_HOLIDAY_REGION]);
			$this->employees->recordRegionChange($uid, $code($before), $code($this->config->getPersonalConfig($uid)), $uid);
			if ($sickAsOutOfOffice !== null) {
				$this->config->setSickShownAsOutOfOffice($uid, $sickAsOutOfOffice);
				$this->presence->reconcile($uid);
			}
			return $this->personalDefaults->resolve($uid);
		});
	}
}
