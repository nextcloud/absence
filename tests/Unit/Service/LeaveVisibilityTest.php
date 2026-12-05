<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveType;
use OCA\Absence\Db\LeaveTypeMapper;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\LeaveVisibility;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The three words colleagues and other apps see of somebody's leave (§8).
 */
class LeaveVisibilityTest extends TestCase {
	/** key => confidential, by id from 1 */
	private const TYPES = [
		'annual' => false,
		'sick' => false,
		'doctors_note' => true,
		'child_sick' => true,
		'work_prohibition' => true,
		'unpaid' => false,
		'special' => false,
		'family' => false,
		'maternity' => true,
		'training' => false,
	];

	private bool $colleaguesSeeSick = true;
	/** @var list<string> */
	private array $hiding = [];
	private IUserConfig&MockObject $userConfig;
	private LeaveVisibility $visibility;

	protected function setUp(): void {
		parent::setUp();
		$types = $this->createMock(LeaveTypeMapper::class);
		$types->method('find')->willReturnCallback(static function (int $id): LeaveType {
			$key = array_keys(self::TYPES)[$id - 1] ?? throw new DoesNotExistException('none');
			$type = new LeaveType();
			$type->setId($id);
			$type->setKey($key);
			$type->setHrOnly(self::TYPES[$key]);
			return $type;
		});
		$config = $this->createMock(ConfigService::class);
		$config->method('colleaguesSeeSickLeave')->willReturnCallback(fn (): bool => $this->colleaguesSeeSick);
		$config->method('isSickShownAsOutOfOffice')->willReturnCallback(fn (string $uid): bool => in_array($uid, $this->hiding, true));
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->userConfig->method('getValuesByUsers')->willReturnCallback(fn (): array => array_fill_keys($this->hiding, true) + ['kim' => false]);
		$this->visibility = new LeaveVisibility($types, $config, $this->userConfig);
	}

	private static function id(string $key): int {
		return (int)array_search($key, array_keys(self::TYPES), true) + 1;
	}

	private function request(int $id, string $uid, string $key): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId($id);
		$request->setEmployeeUid($uid);
		$request->setTypeId(self::id($key));
		return $request;
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function kinds(): array {
		return [
			'annual' => ['annual', LeaveVisibility::VACATION],
			'sick' => ['sick', LeaveVisibility::SICK],
			'a doctor\'s note' => ['doctors_note', LeaveVisibility::ABSENT],
			'a sick child' => ['child_sick', LeaveVisibility::ABSENT],
			'a work prohibition' => ['work_prohibition', LeaveVisibility::ABSENT],
			'unpaid' => ['unpaid', LeaveVisibility::ABSENT],
			'special' => ['special', LeaveVisibility::ABSENT],
			'family' => ['family', LeaveVisibility::ABSENT],
			'maternity' => ['maternity', LeaveVisibility::ABSENT],
			'added by HR' => ['training', LeaveVisibility::ABSENT],
		];
	}

	#[DataProvider('kinds')]
	public function testEachKindOfLeaveShowsAsOneWord(string $key, string $shownAs): void {
		self::assertSame($shownAs, $this->visibility->shownAs(self::id($key), 'robin'));
		self::assertSame([7 => $shownAs], $this->visibility->shownAsAll([$this->request(7, 'robin', $key)]));
	}

	public function testAnUnknownTypeIsAbsent(): void {
		self::assertSame(LeaveVisibility::ABSENT, $this->visibility->shownAs(99, 'robin'));
	}

	public function testAConfidentialTypeKeyedAnnualIsAbsent(): void {
		$types = $this->createMock(LeaveTypeMapper::class);
		$type = new LeaveType();
		$type->setKey('annual');
		$type->setHrOnly(true);
		$types->method('find')->willReturn($type);

		self::assertSame(LeaveVisibility::ABSENT, (new LeaveVisibility($types, $this->createMock(ConfigService::class), $this->userConfig))->shownAs(1, 'robin'));
	}

	public function testSickLeaveIsAbsentForWhoeverHidesIt(): void {
		$this->hiding = ['robin', '90817'];

		self::assertSame(LeaveVisibility::ABSENT, $this->visibility->shownAs(self::id('sick'), 'robin'));
		self::assertSame(LeaveVisibility::SICK, $this->visibility->shownAs(self::id('sick'), 'kim'));
		self::assertSame(
			[1 => LeaveVisibility::ABSENT, 2 => LeaveVisibility::SICK, 3 => LeaveVisibility::ABSENT, 4 => LeaveVisibility::VACATION],
			$this->visibility->shownAsAll([
				$this->request(1, 'robin', 'sick'),
				$this->request(2, 'kim', 'sick'),
				$this->request(3, '90817', 'sick'),
				$this->request(4, 'robin', 'annual'),
			]),
		);
	}

	public function testSickLeaveIsAbsentForEveryoneWhenTheAdminSaysSo(): void {
		$this->colleaguesSeeSick = false;
		$this->userConfig->expects(self::never())->method('getValuesByUsers');

		self::assertSame(LeaveVisibility::ABSENT, $this->visibility->shownAs(self::id('sick'), 'kim'));
		self::assertSame(
			[1 => LeaveVisibility::ABSENT, 2 => LeaveVisibility::VACATION],
			$this->visibility->shownAsAll([$this->request(1, 'kim', 'sick'), $this->request(2, 'kim', 'annual')]),
		);
	}

	public function testWhoHidesSickLeaveIsOnlyReadWhenSomebodyIsOffSick(): void {
		$this->userConfig->expects(self::never())->method('getValuesByUsers');

		self::assertSame([1 => LeaveVisibility::VACATION, 2 => LeaveVisibility::ABSENT], $this->visibility->shownAsAll([
			$this->request(1, 'robin', 'annual'),
			$this->request(2, 'robin', 'doctors_note'),
		]));
	}

	public function testTheWordsAreTranslated(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text): string => ['Vacation' => 'Urlaub', 'Sick' => 'Krank', 'Absent' => 'Abwesend'][$text]);

		self::assertSame(
			['Urlaub', 'Krank', 'Abwesend'],
			array_map(static fn (string $word): string => LeaveVisibility::label($word, $l), [LeaveVisibility::VACATION, LeaveVisibility::SICK, LeaveVisibility::ABSENT]),
		);
	}
}
