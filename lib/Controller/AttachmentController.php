<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\Exception\AbsenceException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\AttachmentService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AbsenceAttachment from ResponseDefinitions
 * @psalm-import-type AbsenceAttachmentDeleted from ResponseDefinitions
 * @psalm-import-type AbsenceError from ResponseDefinitions
 */
class AttachmentController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private AttachmentService $service,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The files attached to a leave request
	 *
	 * Empty for anyone but HR and the employee.
	 *
	 * @param int $id The request
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceAttachment>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The attachments
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests/{id}/attachments')]
	public function index(int $id): DataResponse {
		return $this->handle(fn () => array_map(
			static fn ($a) => $a->jsonSerialize(),
			$this->service->listForRequest((string)$this->userId, $id),
		));
	}

	/**
	 * Attach a file to a leave request
	 *
	 * The file is the multipart field `file`.
	 *
	 * @param int $id The request
	 * @return DataResponse<Http::STATUS_OK, AbsenceAttachment, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The attachment as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/attachments')]
	public function create(int $id): DataResponse {
		return $this->handle(function () use ($id): array {
			$upload = $this->request->getUploadedFile('file');
			if (!is_array($upload)) {
				throw new ValidationException($this->l->t('No file was uploaded.'));
			}
			return $this->service->upload((string)$this->userId, $id, $upload)->jsonSerialize();
		});
	}

	/**
	 * Download an attached file
	 *
	 * Served as a plain download link, so no CSRF token travels with it; the
	 * permission check inside the service is the actual gate.
	 *
	 * @param int $id The attachment
	 * @return DataDownloadResponse<Http::STATUS_OK, string, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, AbsenceError, array{}>
	 *
	 * 200: The file
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/attachments/{id}')]
	public function download(int $id): DataResponse|DataDownloadResponse {
		try {
			$result = $this->service->download((string)$this->userId, $id);
		} catch (AbsenceException $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		}
		$response = new DataDownloadResponse(
			$result['content'],
			$result['name'],
			$result['mime'],
		);
		// Documents are downloaded, never rendered in the app's origin.
		$response->addHeader('X-Content-Type-Options', 'nosniff');
		return $response;
	}

	/**
	 * Remove an attached file
	 *
	 * @param int $id The attachment
	 * @return DataResponse<Http::STATUS_OK, AbsenceAttachmentDeleted, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The attachment is gone
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/attachments/{id}')]
	public function destroy(int $id): DataResponse {
		return $this->handle(function () use ($id): array {
			$this->service->delete((string)$this->userId, $id);
			return ['deleted' => true];
		});
	}
}
