<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Controller;

use OCA\Absence\ResponseDefinitions;
use OCA\Absence\Service\BatchChangeService;
use OCA\Absence\Service\CoverageService;
use OCA\Absence\Service\EmployeeDirectory;
use OCA\Absence\Service\EmployeeJsonService;
use OCA\Absence\Service\EmployeeListService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Service\RegionReminderService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AbsenceAway from ResponseDefinitions
 * @psalm-import-type AbsenceBatchChanges from ResponseDefinitions
 * @psalm-import-type AbsenceCovering from ResponseDefinitions
 * @psalm-import-type AbsenceEmployeeList from ResponseDefinitions
 * @psalm-import-type AbsenceEmployeesJsonExport from ResponseDefinitions
 * @psalm-import-type AbsenceEmployeesJsonPlan from ResponseDefinitions
 * @psalm-import-type AbsenceError from ResponseDefinitions
 * @psalm-import-type AbsenceGroup from ResponseDefinitions
 * @psalm-import-type AbsenceNameMatch from ResponseDefinitions
 * @psalm-import-type AbsenceRegionReminder from ResponseDefinitions
 * @psalm-import-type AbsenceUserRef from ResponseDefinitions
 */
class EmployeeController extends OCSController {
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private ISearch $collaboratorSearch,
		private EmployeeDirectory $employees,
		private EmployeeListService $list,
		private EmployeeJsonService $json,
		private RegionReminderService $reminders,
		private PermissionService $permission,
		private LoggerInterface $logger,
		private IL10N $l,
		private CoverageService $coverage,
		private BatchChangeService $batch,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * HR's list of every employee
	 *
	 * With their region code, contract, manager and the days of a year (§13).
	 *
	 * @param ?int $year The year, the current one when left out
	 * @return DataResponse<Http::STATUS_OK, AbsenceEmployeeList, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The employees
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees')]
	public function index(?int $year = null): DataResponse {
		return $this->handle(function () use ($year): array {
			$this->permission->assertHr((string)$this->userId);
			return $this->list->list($year);
		});
	}

	/**
	 * How many employees lack data HR has to fill in
	 *
	 * The region code, the contract, the start date or the vacation days of the
	 * current year, for the warning in the navigation (§13).
	 *
	 * @return DataResponse<Http::STATUS_OK, array{count: int}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The number of employees
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/missing')]
	public function missing(): DataResponse {
		return $this->handle(function (): array {
			$this->permission->assertHr((string)$this->userId);
			return ['count' => $this->list->countMissing()];
		});
	}

	/**
	 * Everybody's region code, dates and contract as JSON (HR)
	 *
	 * The list HR edits and imports again (§6.5).
	 *
	 * @return DataResponse<Http::STATUS_OK, AbsenceEmployeesJsonExport, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The list as text
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/json')]
	public function exportJson(): DataResponse {
		return $this->handle(function (): array {
			$this->permission->assertHr((string)$this->userId);
			$entries = $this->json->export();
			return ['json' => EmployeeJsonService::format($entries), 'count' => count($entries)];
		});
	}

	/**
	 * Check an edited employees list, or write it (HR)
	 *
	 * Writing needs the `fingerprint` of the review: while the list or the data of
	 * the employees it names changed since, nothing is written (§6.5).
	 *
	 * @param string $json The list as text
	 * @param bool $dryRun Only say what would change
	 * @param string $fingerprint The `fingerprint` the review answered with, to write
	 * @return DataResponse<Http::STATUS_OK, AbsenceEmployeesJsonPlan, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: What changes, or changed
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: The list or the data changed since the review
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/employees/json')]
	public function importJson(string $json, bool $dryRun = true, string $fingerprint = ''): DataResponse {
		return $this->handle(function () use ($json, $dryRun, $fingerprint): array {
			$this->permission->assertHr((string)$this->userId);
			if ($dryRun) {
				return $this->json->plan($json, $this->userId);
			}
			$plan = $this->json->import($json, $this->userId, $fingerprint);
			$this->logger->info('Absence action: employees_imported', [
				'app' => 'absence',
				'action' => 'employees_imported',
				'actor' => $this->userId,
				'employees' => array_column($plan['changes'], 'user'),
			]);
			return $plan;
		});
	}

	/**
	 * Find the employees a pasted list names (HR)
	 *
	 * One user ID, e-mail address or name per line, in any order of first and
	 * last name, ignoring accents and case (§6.5a).
	 *
	 * @param list<string> $lines The lines as pasted
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceNameMatch>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Who each line names
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/employees/match')]
	public function match(array $lines): DataResponse {
		return $this->handle(function () use ($lines): array {
			$this->permission->assertHr((string)$this->userId);
			return $this->batch->match(array_values(array_filter($lines, 'is_string')));
		});
	}

	/**
	 * Review the same changes for many employees, or make them (HR)
	 *
	 * Making them needs the `fingerprint` of the review: while the data of these
	 * employees changed since, nothing is written (§6.5a).
	 *
	 * @param list<string> $uids The employees
	 * @param AbsenceBatchChanges $changes What to change for each of them
	 * @param bool $dryRun Only say what would change
	 * @param string $fingerprint The `fingerprint` the review answered with, to write
	 * @return DataResponse<Http::STATUS_OK, AbsenceEmployeesJsonPlan, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: What changes, or changed
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: The data of these employees changed since the review
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/employees/batch')]
	public function batch(array $uids, array $changes, bool $dryRun = true, string $fingerprint = ''): DataResponse {
		return $this->handle(function () use ($uids, $changes, $dryRun, $fingerprint): array {
			$this->permission->assertHr((string)$this->userId);
			$uids = array_values(array_filter($uids, 'is_string'));
			if ($dryRun) {
				return $this->batch->plan($uids, $changes, $this->userId);
			}
			$plan = $this->batch->apply($uids, $changes, $this->userId, $fingerprint);
			$this->logger->info('Absence action: employees_batch_changed', [
				'app' => 'absence',
				'action' => 'employees_batch_changed',
				'actor' => $this->userId,
				'employees' => array_column($plan['changes'], 'user'),
			]);
			return $plan;
		});
	}

	/**
	 * Remind the employees without a holiday region code (HR)
	 *
	 * With `dryRun` only says who would be reminded (§7.2).
	 *
	 * @param bool $dryRun Only say who
	 * @return DataResponse<Http::STATUS_OK, AbsenceRegionReminder, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Who is, or was, reminded
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/employees/remind')]
	public function remind(bool $dryRun = true): DataResponse {
		return $this->handle(function () use ($dryRun): array {
			$this->permission->assertHr((string)$this->userId);
			return $dryRun ? $this->reminders->plan() : $this->reminders->send((string)$this->userId);
		});
	}

	/**
	 * Find employees for the people pickers
	 *
	 * This exists instead of calling core's `core/autocomplete/get` from the
	 * client because "who is an employee" is a server-side rule: the client cannot
	 * tell a guest account from a colleague, so a client-side filter would be no
	 * filter at all (§2.2).
	 *
	 * Results still come from the collaborator search, so the admin's user
	 * enumeration settings continue to apply exactly as they do everywhere else:
	 * with enumeration restricted, that search returns nothing and so does this.
	 * Guests are then removed from whatever it did return.
	 *
	 * The one thing that search gets wrong here is *you*: it drops the searching
	 * user from its own results ({@see
	 * \OC\Collaboration\Collaborators\UserPlugin}), because it was built to answer
	 * "who can I share with" and nobody shares with themselves. This picker asks a
	 * different question, "whose absence is this?", and there you are a valid
	 * answer. Without this, an HR member could not record their own sick leave at
	 * all: the dialog refuses to submit until an employee is chosen, and the only
	 * other route, "New request", offers just the self-requestable types, which
	 * sick leave deliberately is not (§5.6).
	 *
	 * @param string $search What was typed
	 * @param int<1, 50> $limit How many
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceUserRef>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The employees found
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/search')]
	public function search(string $search = '', int $limit = 20): DataResponse {
		return $this->handle(function () use ($search, $limit): array {
			$search = trim($search);
			if ($search === '' || !$this->permission->isEmployeeOrHr((string)$this->userId)) {
				return [];
			}
			// Over-fetch a little: guests removed below would otherwise eat into the
			// requested number of suggestions and shorten the list for no reason.
			$limit = max(1, min($limit, 50));
			[$results] = $this->collaboratorSearch->search($search, [IShare::TYPE_USER], false, $limit * 2, 0);

			$candidates = array_merge(
				$results['exact']['users'] ?? [],
				$results['users'] ?? [],
			);

			// A disabled account is somebody who left: nobody to pick, HR included.
			$employees = [];
			// First, because somebody typing their own name has matched it exactly and
			// should not be pushed below looser matches on it.
			$self = $this->matchingSelf($search);
			if ($self !== null) {
				$employees[$self['uid']] = $self;
			}
			foreach ($candidates as $candidate) {
				$uid = (string)($candidate['value']['shareWith'] ?? '');
				// Exact and wide matches overlap, so the same person can appear twice.
				if ($uid === '' || isset($employees[$uid])) {
					continue;
				}
				if (!$this->employees->isActive($uid)) {
					continue;
				}
				$employees[$uid] = [
					'uid' => $uid,
					'displayName' => (string)($candidate['label'] ?? $uid),
				];
				if (count($employees) >= $limit) {
					break;
				}
			}
			return array_values($employees);
		});
	}

	/**
	 * The colleagues the replacement picker offers before anything is typed
	 *
	 * The caller's own, unless HR asks for an employee's (§5.1).
	 *
	 * @param ?string $uid The employee, the caller when left out
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceUserRef>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The teammates
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/teammates')]
	public function teammates(?string $uid = null): DataResponse {
		return $this->handle(fn (): array => $this->coverage->getTeammates((string)$this->userId, $uid ?? (string)$this->userId));
	}

	/**
	 * Whether a colleague is off on any day of a range
	 *
	 * For the warning under the replacement picker (§5.1). Null when the caller
	 * may not know.
	 *
	 * @param string $uid The colleague
	 * @param string $from The first day, `YYYY-MM-DD`
	 * @param string $to The last day, `YYYY-MM-DD`
	 * @return DataResponse<Http::STATUS_OK, AbsenceAway, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Whether they are away
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/{uid}/away')]
	public function away(string $uid, string $from, string $to): DataResponse {
		return $this->handle(fn (): array => ['away' => $this->coverage->isAway((string)$this->userId, $uid, $from, $to)]);
	}

	/**
	 * Who an employee covers for
	 *
	 * The colleagues on leave in force the employee replaces, and the days they
	 * do, for their profile calendar (§5.1). Empty for their manager while the
	 * team calendar is not shared.
	 *
	 * @param string $uid The employee
	 * @param string $from The first day, `YYYY-MM-DD`
	 * @param string $to The last day, `YYYY-MM-DD`
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceCovering>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: Who they cover for
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/employees/{uid}/covering')]
	public function covering(string $uid, string $from, string $to): DataResponse {
		return $this->handle(fn (): array => $this->coverage->coveredBy((string)$this->userId, $uid, $from, $to));
	}

	/**
	 * The signed-in user, when they match what was typed and may hold leave.
	 *
	 * Deliberately not gated on the admin's user-enumeration settings, unlike every
	 * other result: those exist to stop people discovering *colleagues* they have no
	 * business seeing, and returning you to yourself discloses nothing you do not
	 * already know.
	 *
	 * @return ?array{uid:string,displayName:string}
	 */
	private function matchingSelf(string $search): ?array {
		$uid = (string)$this->userId;
		if ($uid === '') {
			return null;
		}
		$user = $this->userManager->get($uid);
		// A guest is not an employee and takes no leave, even when it is their own
		// account doing the searching (§2.2).
		if ($user === null || !$this->employees->isEmployee($uid)) {
			return null;
		}
		$needle = mb_strtolower($search);
		$displayName = $user->getDisplayName();
		foreach ([$uid, $displayName] as $haystack) {
			if (str_contains(mb_strtolower($haystack), $needle)) {
				return ['uid' => $uid, 'displayName' => $displayName];
			}
		}
		return null;
	}

	/**
	 * The instance's groups (HR)
	 *
	 * For the HR report and export filters. HR-only: the group list is
	 * organisational structure, which ordinary employees have no reason to
	 * enumerate through this app.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<AbsenceGroup>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, AbsenceError, array{}>
	 *
	 * 200: The groups
	 * 400: The request is not valid
	 * 403: Not allowed
	 * 404: Not found
	 * 409: In conflict with the current state
	 * 422: A value is not valid
	 * 500: Something unexpected went wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/groups')]
	public function groups(): DataResponse {
		return $this->handle(function (): array {
			$this->permission->assertHr((string)$this->userId);
			$groups = [];
			foreach ($this->groupManager->search('') as $group) {
				$groups[] = [
					'id' => $group->getGID(),
					'displayName' => $group->getDisplayName(),
				];
			}
			usort($groups, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']));
			return $groups;
		});
	}
}
