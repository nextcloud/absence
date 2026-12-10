<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Controller;

use OCA\Absence\Controller\RequestController;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Exception\ConflictException;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\NotFoundException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\Service\RequestService;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The controller is a thin shell around RequestService; what it owns is the
 * mapping of the domain's exceptions onto HTTP statuses and the shape of the
 * update() payload — both security-relevant, neither covered by the service
 * tests.
 */
class RequestControllerTest extends TestCase {
	use L10nMockTrait;

	private RequestService&MockObject $service;
	private RequestController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(RequestService::class);
		$this->controller = new RequestController(
			'absence',
			$this->createMock(IRequest::class),
			'emp',
			$this->service,
			$this->l10nMock(),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function request(): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId(5);
		$request->setEmployeeUid('emp');
		return $request;
	}

	public function testCreatePassesTheActorAndPayloadThrough(): void {
		$this->service->expects(self::once())->method('create')
			->with('emp', self::callback(static function (array $data): bool {
				return $data['typeId'] === 1
					&& $data['startDate'] === '2026-09-01'
					&& $data['endDate'] === '2026-09-05'
					&& $data['workingDays'] === 5.0;
			}))
			->willReturn($this->request());
		$this->service->method('serializeForActor')->willReturnCallback(static fn (string $actor, LeaveRequest $request): array => $request->jsonSerialize());

		$response = $this->controller->create(1, '2026-09-01', '2026-09-05', 5.0);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(5, $response->getData()['id']);
	}

	/** @return array<string, array{\Exception, string, \Closure(RequestController): mixed, int}> */
	public static function refusals(): array {
		return [
			'a forbidden decision' => [new ForbiddenException('no'), 'approve', static fn (RequestController $c) => $c->approve(5), Http::STATUS_FORBIDDEN],
			'a validation error' => [new ValidationException('bad'), 'create', static fn (RequestController $c) => $c->create(1, 'nope', 'nope'), Http::STATUS_UNPROCESSABLE_ENTITY],
			'a conflict' => [new ConflictException('busy'), 'cancel', static fn (RequestController $c) => $c->cancel(5), Http::STATUS_CONFLICT],
			'a missing request' => [new NotFoundException('gone'), 'getDetail', static fn (RequestController $c) => $c->show(999), Http::STATUS_NOT_FOUND],
		];
	}

	/**
	 * @param \Closure(RequestController): mixed $call
	 */
	#[DataProvider('refusals')]
	public function testARefusalAnswersWithItsStatusAndMessage(\Exception $refusal, string $method, \Closure $call, int $status): void {
		$this->service->method($method)->willThrowException($refusal);

		$response = $call($this->controller);

		self::assertSame($status, $response->getStatus());
		self::assertSame($refusal->getMessage(), $response->getData()['message']);
	}

	public function testAnUnexpectedErrorKeepsItsDetailFromTheClient(): void {
		$this->service->method('getDetail')->willThrowException(new \RuntimeException('SQLSTATE[42S02]: table oc_absence_requests'));

		$response = $this->controller->show(5);

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		self::assertSame(['message' => 'An unexpected error occurred.'], $response->getData());
	}

	public function testUpdateOmitsUnsetFieldsButPassesExplicitOnes(): void {
		// null means "not sent" for typeId/dates/workingDays, but reason and
		// replacementUid may be intentionally cleared, so the controller
		// forwards them only when present.
		$this->service->expects(self::once())->method('update')
			->with('emp', 5, ['reason' => ''])
			->willReturn($this->request());

		$response = $this->controller->update(5, null, null, null, '');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/** @return array<string,array{0:int,1:int,2:int,3:int}> */
	public static function pages(): array {
		return [
			'as asked' => [50, 100, 50, 100],
			'more than a page holds' => [100000, 0, 500, 0],
			'nothing' => [0, 0, 1, 0],
			'negative' => [-5, -20, 1, 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('pages')]
	public function testTheListIsPagedWithinBounds(int $limit, int $offset, int $expectedLimit, int $expectedOffset): void {
		$this->service->expects(self::once())->method('listSerialized')
			->with('emp', self::anything(), $expectedLimit, $expectedOffset)
			->willReturn([]);

		$response = $this->controller->index(limit: $limit, offset: $offset);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testAnUnknownStatusFilterIsA400(): void {
		$this->service->expects(self::never())->method('listSerialized');

		$response = $this->controller->index(status: 'pending');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testEveryStatusCanBeFilteredOn(): void {
		$this->service->expects(self::exactly(7))->method('listSerialized')->willReturn([]);

		foreach (['PENDING', 'ESCALATED', 'APPROVED', 'REJECTED', 'CANCELLED', 'WITHDRAWAL_PENDING'] as $status) {
			self::assertSame(Http::STATUS_OK, $this->controller->index(status: $status)->getStatus());
		}
		self::assertSame(Http::STATUS_OK, $this->controller->index(status: 'PENDING,ESCALATED')->getStatus());
		self::assertSame(Http::STATUS_BAD_REQUEST, $this->controller->index(status: 'PENDING,nope')->getStatus());
	}

	public function testADecisionCarriesTheVersionItWasMadeOn(): void {
		$this->service->expects(self::once())->method('approve')
			->with('emp', 5, null, '2026-02-01T09:00:00+00:00')
			->willReturn($this->request());
		$this->service->expects(self::once())->method('reject')
			->with('emp', 5, 'too thin that week', '2026-02-01T09:00:00+00:00')
			->willReturn($this->request());

		$this->controller->approve(5, null, '2026-02-01T09:00:00+00:00');
		$this->controller->reject(5, 'too thin that week', '2026-02-01T09:00:00+00:00');
	}
}
