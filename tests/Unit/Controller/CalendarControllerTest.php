<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Controller;

use OCA\Absence\Controller\CalendarController;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\HolidayService;
use OCA\Absence\Service\PeopleFilter;
use OCA\Absence\Tests\Unit\L10nMockTrait;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CalendarControllerTest extends TestCase {
	use L10nMockTrait;

	private CoverageService&MockObject $coverage;
	private HolidayService&MockObject $holidays;
	private PeopleFilter&MockObject $people;
	private CalendarController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->coverage = $this->createMock(CoverageService::class);
		$this->holidays = $this->createMock(HolidayService::class);
		$this->people = $this->createMock(PeopleFilter::class);
		$this->controller = new CalendarController(
			'absence',
			$this->createMock(IRequest::class),
			'mira',
			$this->coverage,
			$this->holidays,
			$this->people,
			$this->l10nMock(),
			$this->createMock(LoggerInterface::class),
		);
		$this->coverage->method('resolveScopeUids')->willReturn(['mira', 'kim']);
	}

	private function event(string $uid): array {
		return ['requestId' => 1, 'employeeUid' => $uid, 'displayName' => $uid, 'typeId' => 1, 'status' => 'APPROVED', 'start' => '2026-03-02', 'end' => '2026-03-03'];
	}

	public function testTheHolidaysAreAnObjectInJsonAlsoWhenNobodyHasAny(): void {
		$this->coverage->method('getCoverage')->willReturn(['events' => [$this->event('mira')], 'byDate' => new \stdClass(), 'maxConcurrent' => 0, 'threshold' => 0, 'conflict' => false]);
		$this->holidays->method('forPeople')->willReturn([]);

		$data = $this->controller->index('2026-03-01', '2026-03-31')->getData();

		self::assertSame('{}', json_encode($data['holidays']));
	}

	public function testTheHolidaysAreThoseOfThePeopleShown(): void {
		$this->coverage->method('getCoverage')->willReturn(['events' => [$this->event('mira'), $this->event('mira')], 'byDate' => new \stdClass(), 'maxConcurrent' => 0, 'threshold' => 0, 'conflict' => false]);
		$this->holidays->expects(self::once())->method('forPeople')->with(['mira'], '2026-03-01', '2026-03-31')
			->willReturn(['mira' => [['date' => '2026-03-02', 'label' => 'Spring day']]]);

		$data = $this->controller->index('2026-03-01', '2026-03-31')->getData();

		self::assertSame(['mira' => [['date' => '2026-03-02', 'label' => 'Spring day']]], $data['holidays']);
	}

	public function testATeamIsListedWholeWithTheHolidaysOfEveryone(): void {
		$this->coverage->method('getCoverage')->willReturn(['events' => [$this->event('mira')], 'byDate' => new \stdClass(), 'maxConcurrent' => 0, 'threshold' => 0, 'conflict' => false]);
		$this->coverage->method('teamPeople')->willReturn([['uid' => 'kim', 'displayName' => 'Kim'], ['uid' => 'mira', 'displayName' => 'Mira']]);
		$this->holidays->expects(self::once())->method('forPeople')->with(['kim', 'mira'], '2026-03-01', '2026-03-31')->willReturn([]);

		$data = $this->controller->index('2026-03-01', '2026-03-31')->getData();

		self::assertSame(['kim', 'mira'], array_column($data['people'], 'uid'));
	}

	public function testTheFiltersNarrowTheScopeAndNeverWidenIt(): void {
		// lena is no one the caller may see: the filter keeping her adds nobody
		$this->people->method('uids')->with(['group' => null, 'manager' => 'dan', 'region' => null])->willReturn(['kim' => true, 'lena' => true]);
		$this->coverage->expects(self::once())->method('getCoverage')->with(['kim'])
			->willReturn(['events' => [], 'byDate' => new \stdClass(), 'maxConcurrent' => 0, 'threshold' => 0, 'conflict' => false]);

		$this->controller->index('2026-03-01', '2026-03-31', 'company', null, 'dan');
	}
}
