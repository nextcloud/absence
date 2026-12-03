<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\Exception\AbsenceException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;

/**
 * Shared error handling: turns domain exceptions into clean JSON error responses.
 */
trait ApiControllerTrait {
	/**
	 * Runs the action and answers with what it returns, or with the message of
	 * the domain error it throws.
	 *
	 * @template T
	 * @param \Closure(): T $fn
	 * @return DataResponse<Http::STATUS_OK, T, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 */
	protected function handle(\Closure $fn): DataResponse {
		try {
			return new DataResponse($fn());
		} catch (AbsenceException $e) {
			// Domain exceptions carry deliberate, user-safe messages.
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		} catch (\Throwable $e) {
			// Never leak internal exception text (DB errors, paths, class names) to the
			// client. Log the detail for operators and return a generic message.
			$this->logger->error(
				'Absence: unhandled error in API request',
				['exception' => $e, 'app' => 'absence'],
			);
			// $this->l and $this->logger are the IL10N and the LoggerInterface every
			// controller using this trait injects.
			return new DataResponse(['message' => $this->l->t('An unexpected error occurred.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
