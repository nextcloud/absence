<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Controller;

use OCA\Absence\Controller\EmployeeController;
use OCA\Absence\Service\BatchChangeService;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeJsonService;
use OCA\Absence\Service\EmployeeListService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\RegionReminderService;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EmployeeControllerTest extends TestCase {
	private ISearch&MockObject $collaboratorSearch;
	private IUserManager&MockObject $userManager;
	private EmployeeDirectory&MockObject $employees;
	private EmployeeController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->collaboratorSearch = $this->createMock(ISearch::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->employees = $this->createMock(EmployeeDirectory::class);
		$permission = $this->createMock(PermissionService::class);
		$permission->method('isEmployeeOrHr')->willReturn(true);
		$this->controller = new EmployeeController(
			'absence',
			$this->createMock(IRequest::class),
			'hr-user',
			$this->userManager,
			$this->createMock(IGroupManager::class),
			$this->collaboratorSearch,
			$this->employees,
			$this->createMock(EmployeeListService::class),
			$this->createMock(EmployeeJsonService::class),
			$this->createMock(RegionReminderService::class),
			$permission,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$this->createMock(CoverageService::class),
			$this->createMock(BatchChangeService::class),
		);
	}

	/** Core's collaborator search never returns the searching user. */
	private function collaboratorSearchReturns(array $users): void {
		$this->collaboratorSearch->method('search')->willReturn([['exact' => ['users' => []], 'users' => $users], false]);
	}

	private function selfIs(string $displayName): void {
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn($displayName);
		$this->userManager->method('get')->with('hr-user')->willReturn($user);
	}

	/** @return array<string, array{string}> */
	public static function ownNameOrUid(): array {
		return [
			'by name' => ['robin'],
			'by uid' => ['hr-us'],
		];
	}

	/**
	 * The reported bug: HR could not pick themselves in "Record absence", so they
	 * could not record their own sick leave: the dialog will not submit without an
	 * employee, and sick leave is not offered by the self-service route (§5.6).
	 */
	#[DataProvider('ownNameOrUid')]
	public function testSearchIncludesTheSigningInUserWhenTheyMatch(string $needle): void {
		$this->collaboratorSearchReturns([]);
		$this->selfIs('Robin Sample');
		$this->employees->method('isEmployee')->willReturn(true);
		$this->employees->method('isActive')->willReturn(true);

		$data = $this->controller->search($needle)->getData();

		self::assertSame([['uid' => 'hr-user', 'displayName' => 'Robin Sample']], $data);
	}

	public function testSearchLeavesTheSigningInUserOutWhenTheyDoNotMatch(): void {
		$this->collaboratorSearchReturns([
			['label' => 'Kim Example', 'value' => ['shareWith' => 'kim']],
		]);
		$this->selfIs('Robin Sample');
		$this->employees->method('isEmployee')->willReturn(true);
		$this->employees->method('isActive')->willReturn(true);

		$data = $this->controller->search('kim')->getData();

		self::assertSame([['uid' => 'kim', 'displayName' => 'Kim Example']], $data);
	}

	public function testSearchNeverOffersTheSigningInUserWhenTheyAreAGuest(): void {
		$this->collaboratorSearchReturns([]);
		$this->selfIs('Guest Person');
		// Guests hold no entitlement and take no leave, their own account included.
		$this->employees->method('isEmployee')->willReturn(false);
		$this->employees->method('isActive')->willReturn(false);

		self::assertSame([], $this->controller->search('guest')->getData());
	}

	public function testSearchDoesNotListTheSigningInUserTwice(): void {
		// Should core ever stop filtering self out, the dedup must still hold.
		$this->collaboratorSearchReturns([
			['label' => 'Robin Sample', 'value' => ['shareWith' => 'hr-user']],
		]);
		$this->selfIs('Robin Sample');
		$this->employees->method('isEmployee')->willReturn(true);
		$this->employees->method('isActive')->willReturn(true);

		self::assertCount(1, $this->controller->search('robin')->getData());
	}
}
