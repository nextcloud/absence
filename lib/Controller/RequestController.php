<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Exception\AbsenceException;
use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\RequestService;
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
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceRequest from ResponseDefinitions
 * @psalm-import-type AbsenceRequestCommentRecord from ResponseDefinitions
 * @psalm-import-type AbsenceRequestDetail from ResponseDefinitions
 * @psalm-import-type AbsenceRequestListItem from ResponseDefinitions
 */
class RequestController extends OCSController {
	use ApiControllerTrait;

	private const MAX_LIMIT = 500;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private RequestService $service,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List leave requests
	 *
	 * @param string $scope Whose requests: `mine`, `reports` or `approvals` (the caller's reports), or `hr` (everyone, HR only)
	 * @param ?string $status One status, or several separated by commas
	 * @param ?int $typeId Only this leave type
	 * @param ?string $from Only requests that end on or after this day, `YYYY-MM-DD`
	 * @param ?string $to Only requests that start on or before this day, `YYYY-MM-DD`
	 * @param ?string $employeeUid Only this employee, with the scope `hr`, or one of the caller's reports with `reports`
	 * @param int<1, 500> $limit How many
	 * @param int<0, max> $offset How many to skip
	 * @param bool $decision Add the decision summary to the requests the caller may decide
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceRequestListItem>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The requests
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests')]
	public function index(
		string $scope = 'mine',
		?string $status = null,
		?int $typeId = null,
		?string $from = null,
		?string $to = null,
		?string $employeeUid = null,
		int $limit = 200,
		int $offset = 0,
		bool $decision = false,
	): DataResponse {
		return $this->handle(function () use ($scope, $status, $typeId, $from, $to, $employeeUid, $limit, $offset, $decision) {
			// One status, or several separated by commas
			foreach (array_filter(array_map('trim', explode(',', (string)$status))) as $one) {
				if (!in_array($one, [...LeaveRequest::ACTIVE_STATUSES, ...LeaveRequest::TERMINAL_STATUSES], true)) {
					throw new AbsenceException($this->l->t('Unknown status: %s', [$one]));
				}
			}
			return $this->service->listSerialized((string)$this->userId, [
				'scope' => $scope,
				'status' => $status,
				'typeId' => $typeId,
				'from' => $from,
				'to' => $to,
				'employeeUid' => $employeeUid,
				'decision' => $decision,
			], max(1, min(self::MAX_LIMIT, $limit)), max(0, $offset));
		});
	}

	/**
	 * One leave request with its comments, history and attachments
	 *
	 * @param int $id The request
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequestDetail, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The request
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests/{id}')]
	public function show(int $id): DataResponse {
		return $this->handle(fn () => $this->service->getDetail((string)$this->userId, $id));
	}

	/**
	 * Ask for leave, or record it for an employee (HR)
	 *
	 * @param int $typeId The leave type
	 * @param string $startDate The first day, `YYYY-MM-DD`
	 * @param string $endDate The last day, `YYYY-MM-DD`
	 * @param ?float $workingDays The working days it takes, entered by hand
	 * @param ?string $reason Why
	 * @param ?string $employeeUid HR records the leave of this employee
	 * @param ?string $replacementUid Who stands in for the whole leave
	 * @param ?list<array{uid: string, firstDay?: string}> $replacements Who stands in, in the order they do, when several take over from one another: the first from the first day, each next one from its `firstDay` (`YYYY-MM-DD`). Takes the place of replacementUid
	 * @param ?bool $disability Whether the leave is related to a disability (HR only)
	 * @param ?bool $openEnded Sick leave with no known end: it ends today, and moves on each day until the person is back
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The request as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests')]
	public function create(int $typeId, string $startDate, string $endDate, ?float $workingDays = null, #[\SensitiveParameter] ?string $reason = null, ?string $employeeUid = null, ?string $replacementUid = null, ?bool $disability = null, ?array $replacements = null, ?bool $openEnded = null): DataResponse {
		return $this->handle(fn () => $this->service->serializeForActor((string)$this->userId, $this->service->create((string)$this->userId, [
			'openEnded' => $openEnded,
			'typeId' => $typeId,
			'startDate' => $startDate,
			'endDate' => $endDate,
			'workingDays' => $workingDays,
			'reason' => $reason,
			'employeeUid' => $employeeUid,
			'replacementUid' => $replacementUid,
			'replacements' => $replacements,
			'disability' => $disability,
		])));
	}

	/**
	 * Edit a leave request
	 *
	 * A field left out stays as it is.
	 *
	 * @param int $id The request
	 * @param ?int $typeId The leave type
	 * @param ?string $startDate The first day, `YYYY-MM-DD`
	 * @param ?string $endDate The last day, `YYYY-MM-DD`
	 * @param ?string $reason Why; empty to remove it
	 * @param ?float $workingDays The working days it takes
	 * @param ?string $replacementUid Who stands in for the whole leave; empty to remove everyone
	 * @param ?list<array{uid: string, firstDay?: string}> $replacements Who stands in, as for a new request; empty to remove everyone. Takes the place of replacementUid
	 * @param ?bool $disability Whether the leave is related to a disability (HR only)
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The request after the change
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/requests/{id}')]
	public function update(int $id, ?int $typeId = null, ?string $startDate = null, ?string $endDate = null, #[\SensitiveParameter] ?string $reason = null, ?float $workingDays = null, ?string $replacementUid = null, ?bool $disability = null, ?array $replacements = null): DataResponse {
		$data = array_filter([
			'typeId' => $typeId,
			'startDate' => $startDate,
			'endDate' => $endDate,
			'workingDays' => $workingDays,
		], static fn ($v) => $v !== null);
		// reason and the replacements may be intentionally cleared, so pass explicitly.
		if ($reason !== null) {
			$data['reason'] = $reason;
		}
		if ($replacementUid !== null) {
			$data['replacementUid'] = $replacementUid;
		}
		if ($replacements !== null) {
			$data['replacements'] = $replacements;
		}
		if ($disability !== null) {
			$data['disability'] = $disability;
		}
		return $this->handle(fn () => $this->service->serializeForActor((string)$this->userId, $this->service->update((string)$this->userId, $id, $data)));
	}

	/**
	 * Cancel a leave request, or ask to withdraw approved leave
	 *
	 * @param int $id The request
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The request after the change
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/cancel')]
	public function cancel(int $id): DataResponse {
		return $this->handle(fn () => $this->service->serializeForActor((string)$this->userId, $this->service->cancel((string)$this->userId, $id)));
	}

	/**
	 * Approve a leave request or a withdrawal
	 *
	 * @param int $id The request
	 * @param ?string $comment A note for the employee
	 * @param ?string $updatedAt The request's `updatedAt` as the decider saw it
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The request after the decision
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/approve')]
	public function approve(int $id, #[\SensitiveParameter] ?string $comment = null, ?string $updatedAt = null): DataResponse {
		return $this->handle(fn () => $this->service->serializeForActor((string)$this->userId, $this->service->approve((string)$this->userId, $id, $comment, $updatedAt)));
	}

	/**
	 * Reject a leave request or a withdrawal
	 *
	 * @param int $id The request
	 * @param string $comment Why, for the employee
	 * @param ?string $updatedAt The request's `updatedAt` as the decider saw it
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequest, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The request after the decision
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/reject')]
	public function reject(int $id, #[\SensitiveParameter] string $comment, ?string $updatedAt = null): DataResponse {
		return $this->handle(fn () => $this->service->serializeForActor((string)$this->userId, $this->service->reject((string)$this->userId, $id, $comment, $updatedAt)));
	}

	/**
	 * Comment on a leave request
	 *
	 * @param int $id The request
	 * @param string $body The comment
	 * @return DataResponse<Http::STATUS_OK, AbsenceRequestCommentRecord, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The comment as stored
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/comments')]
	public function addComment(int $id, #[\SensitiveParameter] string $body): DataResponse {
		return $this->handle(fn () => $this->service->addComment((string)$this->userId, $id, $body)->jsonSerialize());
	}
}
