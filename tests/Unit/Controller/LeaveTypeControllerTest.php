<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Controller;

use OCA\Absence\Controller\LeaveTypeController;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LeaveTypeControllerTest extends TestCase {
	use L10nMockTrait;
	private LeaveTypeMapper&MockObject $mapper;
	private PermissionService&MockObject $permission;
	private IEventDispatcher&MockObject $dispatcher;
	private LeaveTypeController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(LeaveTypeMapper::class);
		$this->permission = $this->createMock(PermissionService::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->controller = new LeaveTypeController(
			'absence',
			$this->createMock(IRequest::class),
			'hr-user',
			$this->mapper,
			$this->permission,
			$this->l10nMock(),
			$this->createMock(LoggerInterface::class),
			$this->dispatcher,
		);
	}

	/** @return array<string, array{string, string, string}> */
	public static function invalidTypes(): array {
		return [
			'invalid color' => ['annual', 'Annual leave', 'red; background:url(//evil)'],
			'color with a trailing newline' => ['annual', 'Annual leave', "#0082c9\n"],
			'overlong label' => ['annual', str_repeat('a', 129), '#0082c9'],
			'empty key' => ['   ', 'Annual leave', '#0082c9'],
		];
	}

	#[DataProvider('invalidTypes')]
	public function testCreateRejectsInvalidInput(string $key, string $label, string $color): void {
		$this->mapper->expects(self::never())->method('insert');
		$response = $this->controller->create($key, $label, $color);
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}

	public function testCreateAcceptsValidInput(): void {
		$this->mapper->method('insert')->willReturnCallback(static function (LeaveType $t): LeaveType {
			$t->setId(1);
			return $t;
		});
		$response = $this->controller->create('annual', 'Annual leave', '#0082c9', '🌴');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('annual', $response->getData()['key']);
	}

	public function testADescriptionIsTrimmedAndAnEmptyOneStoredAsNone(): void {
		$type = new LeaveType();
		$type->setId(3);
		$type->setKey('child_sick');
		$type->setDescription('Old text');
		$this->mapper->method('find')->willReturn($type);
		$this->mapper->method('update')->willReturnArgument(0);

		$response = $this->controller->update(3, description: "  Stay home with a sick child.  \n");
		self::assertSame('Stay home with a sick child.', $response->getData()['description']);

		$this->controller->update(3, description: '   ');
		self::assertNull($type->getDescription());
		self::assertSame('', $type->jsonSerialize()['description']);
	}

	public function testAnOverlongDescriptionIsRefused(): void {
		$this->mapper->expects(self::never())->method('insert');

		$response = $this->controller->create('training', 'Training', description: str_repeat('a', 501));

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}

	public function testANewLeaveTypeGoesToTheAuditLog(): void {
		$this->mapper->method('insert')->willReturnCallback(static function (LeaveType $t): LeaveType {
			$t->setId(4);
			return $t;
		});
		$audited = [];
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(function (CriticalActionPerformedEvent $event) use (&$audited): void {
			$audited[] = vsprintf($event->getLogMessage(), $event->getParameters());
		});

		$this->controller->create('annual', 'Annual leave', '#0082c9', '🌴');

		self::assertSame(['Absence leave type 4 created by hr-user'], $audited);
	}

	public function testIndexWithholdsConfidentialTypesFromNonHr(): void {
		$plain = new LeaveType();
		$plain->setId(1);
		$confidential = new LeaveType();
		$confidential->setId(9);
		$confidential->setHrOnly(true);
		$this->mapper->method('findAll')->willReturn([$plain, $confidential]);
		// the real filter: HR sees all, everyone else no confidential types
		$this->permission->method('filterVisibleTypes')->willReturnCallback(
			static fn (string $uid, array $types): array => array_values(array_filter(
				$types,
				static fn (LeaveType $t): bool => !$t->getHrOnly(),
			)),
		);

		$response = $this->controller->index();

		self::assertCount(1, $response->getData());
		self::assertSame(1, $response->getData()[0]['id']);
	}

	public function testAConfidentialTypeMustBeHrRecorded(): void {
		$this->mapper->method('findAll')->willReturn([]);
		$this->mapper->expects(self::never())->method('insert');

		$response = $this->controller->create('maternity', 'Maternity leave', '#8e44ad', '🤱', false, false, false, false, employeeRequestable: true, hrOnly: true);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}
}
