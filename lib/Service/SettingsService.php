<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\AuditLog\Operation;
use OCA\Absence\ConfigLexicon;
use OCA\Absence\Exception\ForbiddenException;
use OCA\Absence\Exception\ValidationException;
use OCA\Absence\ResponseDefinitions;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * The in-app settings page (§12): HR and admins read and change the app
 * settings, only admins change the HR group.
 *
 * @psalm-import-type AbsenceEmployeesPreview from ResponseDefinitions
 * @psalm-import-type AbsenceSettings from ResponseDefinitions
 * @psalm-import-type AbsenceApp from ResponseDefinitions
 */
class SettingsService {
	/** Names listed per side of an employees-group change preview */
	private const PREVIEW_NAMES = 3;

	public function __construct(
		private ConfigService $config,
		private PermissionService $permission,
		private HolidayService $holidays,
		private EmployeeDirectory $employees,
		private IGroupManager $groupManager,
		private EntitlementService $entitlements,
		private IUserManager $userManager,
		private IL10N $l,
		private LoggerInterface $logger,
		private IEventDispatcher $dispatcher,
		private IAppManager $appManager,
	) {
	}

	/**
	 * @return AbsenceSettings
	 * @throws ForbiddenException
	 */
	public function get(string $actorUid): array {
		$this->permission->assertCanManageSettings($actorUid);
		$values = $this->config->getAdminConfig();
		$employeesGroup = $this->config->getEmployeesGroup();
		$groups = [];
		foreach ($this->groupManager->search('') as $group) {
			$groups[] = ['id' => $group->getGID(), 'displayName' => $group->getDisplayName()];
		}
		usort($groups, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']));
		return [
			'values' => $values,
			'groups' => $groups,
			// Counted for a configured group only: "everyone" would walk the whole user backend.
			'employeesCount' => $employeesGroup !== '' ? count($this->employees->listForEmployeesGroup($employeesGroup)) : null,
			'apps' => $this->otherApps(),
		];
	}

	/**
	 * @param array<string,mixed> $values setting key => new value
	 * @return AbsenceSettings
	 * @throws ForbiddenException
	 * @throws ValidationException
	 */
	public function update(string $actorUid, array $values): array {
		$this->permission->assertCanManageSettings($actorUid);
		// HR must not be able to hand the HR role to someone else or lock itself in.
		if (array_key_exists(ConfigLexicon::KEY_HR_GROUP, $values)
			&& $values[ConfigLexicon::KEY_HR_GROUP] !== $this->config->getHrGroup()
			&& !$this->permission->isAdmin($actorUid)) {
			throw new ForbiddenException($this->l->t('Only admins can change the HR group.'));
		}
		$current = $this->config->getAdminConfig();
		// Only what really changes is written, audited and kept in the history.
		$changed = array_filter(
			$this->config->normalizeAdminValues($values),
			static fn (int|float|bool|string $value, string $key): bool => ($current[$key] ?? null) !== $value,
			ARRAY_FILTER_USE_BOTH,
		);
		if ($changed === []) {
			return $this->get($actorUid);
		}
		if (array_key_exists(ConfigLexicon::KEY_DEFAULT_ENTITLEMENT, $changed)) {
			// While the old default still applies: the past keeps it (§6.1)
			$this->entitlements->freezePastDefault();
		}
		$everyoneEditsHolidays = $changed[ConfigLexicon::KEY_HOLIDAYS_EVERYONE] ?? null;
		$this->config->setAdminValues(array_diff_key($changed, [ConfigLexicon::KEY_HOLIDAYS_EVERYONE => true]));
		if (is_bool($everyoneEditsHolidays)) {
			// Through HolidayService, so the holiday history shows who switched it (§7.2).
			$this->holidays->setEveryoneCanEdit($everyoneEditsHolidays, $actorUid);
		}
		// HolidayService writes its own line for the holidays switch
		foreach (array_diff_key($changed, [ConfigLexicon::KEY_HOLIDAYS_EVERYONE => true]) as $key => $value) {
			$this->dispatcher->dispatchTyped(Operation::ConfigUpdated->event(
				'Absence setting %s set to %s by %s', ['key' => $key, 'value' => (string)json_encode($value), 'actor' => $actorUid],
			));
		}
		$this->logger->info('Absence action: admin_config_updated', [
			'app' => ConfigService::APP_ID,
			'action' => 'admin_config_updated',
			'actor' => $actorUid,
			'changedKeys' => array_keys($changed),
		]);
		return $this->get($actorUid);
	}

	/**
	 * Creates the HR or the employees group under its usual name, or takes the
	 * one that already has it, and makes it the setting (§12). Admins only:
	 * creating groups is theirs.
	 *
	 * @return AbsenceSettings
	 * @throws ForbiddenException
	 * @throws ValidationException
	 */
	public function createGroup(string $actorUid, string $kind): array {
		if (!$this->permission->isAdmin($actorUid)) {
			throw new ForbiddenException($this->l->t('Only admins can create groups.'));
		}
		[$gid, $displayName, $key] = match ($kind) {
			'hr' => ['hr', $this->l->t('HR'), ConfigLexicon::KEY_HR_GROUP],
			'employees' => ['employees', $this->l->t('Employees'), ConfigLexicon::KEY_EMPLOYEES_GROUP],
			default => throw new ValidationException($this->l->t('Unknown group: %s', [$kind])),
		};
		if (!$this->groupManager->groupExists($gid)) {
			$group = $this->groupManager->createGroup($gid);
			if ($group === null) {
				throw new ValidationException($this->l->t('The group could not be created.'));
			}
			$group->setDisplayName($displayName);
			$this->dispatcher->dispatchTyped(Operation::GroupCreated->event('Absence group %s created by %s', ['groupId' => $gid, 'actor' => $actorUid]));
		}
		return $this->update($actorUid, [$key => $gid]);
	}

	/**
	 * Who would stop and who would start counting as an employee if the
	 * employees group became $group.
	 *
	 * @return AbsenceEmployeesPreview
	 * @throws ForbiddenException
	 * @throws ValidationException
	 */
	public function previewEmployeesGroup(string $actorUid, string $group): array {
		$this->permission->assertCanManageSettings($actorUid);
		if ($group === '' || !$this->groupManager->groupExists($group)) {
			throw new ValidationException($this->l->t('The chosen employees group does not exist.'));
		}
		// Who leaves or joins among the people working here: disabled accounts are not
		$current = $this->employees->listActive();
		$next = array_values(array_filter($this->employees->listForEmployeesGroup($group), fn (string $uid): bool => !$this->employees->isDisabled($uid)));
		return [
			'leaving' => $this->summarize(array_diff($current, $next)),
			'joining' => $this->summarize(array_diff($next, $current)),
		];
	}

	/**
	 * @param string[] $uids
	 * @return array{count: int, names: list<string>}
	 */
	private function summarize(array $uids): array {
		sort($uids);
		$names = array_map(
			fn (string $uid): string => $this->userManager->getDisplayName($uid) ?? $uid,
			array_slice($uids, 0, self::PREVIEW_NAMES),
		);
		return ['count' => count($uids), 'names' => $names];
	}

	/**
	 * The enabled apps besides this one, by name: the choices for sharing the
	 * working time percentage (§12).
	 *
	 * @return list<AbsenceApp>
	 */
	private function otherApps(): array {
		$apps = [];
		foreach ($this->appManager->getEnabledApps() as $id) {
			if ($id !== ConfigService::APP_ID) {
				$name = $this->appManager->getAppInfo($id, false, $this->l->getLanguageCode())['name'] ?? null;
				$apps[] = ['id' => $id, 'name' => is_string($name) && $name !== '' ? $name : $id];
			}
		}
		usort($apps, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
		return $apps;
	}
}
