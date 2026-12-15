<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Db;

use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\LeaveRequestMapper;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * How the mapper splits long lists of employees into statements. The SQL
 * itself runs against a real database in tests/Integration.
 */
class LeaveRequestMapperTest extends TestCase {
	/** @var list<list<string>> employee_uid IN() lists, one per statement */
	private array $employeeLists = [];

	private function mapper(): LeaveRequestMapper {
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(fn (): IQueryBuilder => $this->queryBuilder());
		return new LeaveRequestMapper($db);
	}

	/**
	 * A query builder that records the employee list it is given and returns
	 * one row for the first employee in it.
	 */
	private function queryBuilder(): IQueryBuilder {
		$statement = count($this->employeeLists);
		$this->employeeLists[] = [];

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('in')->willReturnCallback(function (string $column, mixed $parameter) use ($statement): string {
			if ($column === 'employee_uid') {
				$this->employeeLists[$statement] = $parameter;
			}
			return $column . ' IN (…)';
		});

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(static fn (mixed $value): mixed => $value);
		foreach (['select', 'from', 'where', 'andWhere'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('executeQuery')->willReturnCallback(function () use ($statement): IResult {
			$rows = [['id' => $statement + 1, 'employee_uid' => $this->employeeLists[$statement][0]], false];
			$result = $this->createMock(IResult::class);
			// Older servers read rows with fetch(), newer ones with fetchAssociative()
			$result->method('fetchAssociative')->willReturnOnConsecutiveCalls(...$rows);
			$result->method('fetch')->willReturnOnConsecutiveCalls(...$rows);
			return $result;
		});
		return $qb;
	}

	public function testEmployeesInRangeAreQueriedInListsOracleAccepts(): void {
		$uids = array_map(static fn (int $i): string => 'user' . $i, range(1, 2500));

		$found = $this->mapper()->findForEmployeesInRange($uids, '2026-01-01', '2026-12-31', [LeaveRequest::STATUS_APPROVED]);

		self::assertSame([1000, 1000, 500], array_map('count', $this->employeeLists));
		self::assertSame($uids, array_merge(...$this->employeeLists));
		self::assertSame(['user1', 'user1001', 'user2001'], array_map(static fn (LeaveRequest $r): string => $r->getEmployeeUid(), $found));
	}

	public function testEachEmployeeIsAskedForOnce(): void {
		$this->mapper()->findForEmployeesInRange(['anna', 'ben', 'anna'], '2026-01-01', '2026-12-31', [LeaveRequest::STATUS_APPROVED]);

		self::assertSame([['anna', 'ben']], $this->employeeLists);
	}

	public function testNoEmployeesMeansNoQuery(): void {
		self::assertSame([], $this->mapper()->findForEmployeesInRange([], '2026-01-01', '2026-12-31', [LeaveRequest::STATUS_APPROVED]));
		self::assertSame([], $this->employeeLists);
	}
}
