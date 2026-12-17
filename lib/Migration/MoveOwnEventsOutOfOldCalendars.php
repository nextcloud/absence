<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Migration;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Finishes the removal of the personal calendars 1.0.12 stored (§10) where
 * `Version1024…` had to keep one: it held events people created in it
 * themselves, as it was an ordinary calendar of theirs. Left as it was, it
 * showed as a second "Absence" calendar next to the built-in one.
 *
 * On every upgrade, for each such calendar still there: the leave 1.0.12 wrote
 * is deleted, the person's own events move to their default calendar (or
 * `personal`), and the calendar is deleted once nothing is left in it. An
 * event the target already has, by uid or by name, stays where it is, and so
 * does everything when there is no target; the calendar is then renamed so it
 * no longer passes for the app's. A default calendar pointing at the old one
 * goes back to `personal`. Moving does not send any invitation again.
 */
class MoveOwnEventsOutOfOldCalendars implements IRepairStep {
	private const PRINCIPAL_PREFIX = 'principals/users/';
	private const CALENDAR_URI = 'absence';
	private const EVENT_URI = '/^absence-\d+-[0-9a-f]{8}(-deleted)?\.ics$/';
	private const FALLBACK_TARGET = 'personal';

	public function __construct(
		private IDBConnection $db,
		private ContainerInterface $container,
		private IUserConfig $userConfig,
		private IFactory $l10nFactory,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Move people\'s own events out of the calendars Absence 1.0.12 stored';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if (!$this->db->tableExists('calendars')) {
			return;
		}
		$calendars = $this->oldCalendars();
		if ($calendars === []) {
			return;
		}
		try {
			$backend = $this->container->get(CalDavBackend::class);
		} catch (\Throwable $e) {
			// A repair step runs again on the next upgrade
			$this->logger->warning('Absence: the old personal calendars wait for the next upgrade, the dav app is not available', ['exception' => $e]);
			return;
		}
		foreach ($calendars as $calendar) {
			try {
				$this->clean($backend, $calendar['id'], $calendar['principaluri']);
			} catch (\Throwable $e) {
				$this->logger->warning('Absence: could not clean up an old personal calendar', ['exception' => $e]);
			}
		}
	}

	private function clean(CalDavBackend $backend, int $calendarId, string $principal): void {
		$uid = substr($principal, strlen(self::PRINCIPAL_PREFIX));
		$target = $this->targetCalendar($principal, $uid, $calendarId);
		foreach ($this->events($calendarId) as $event) {
			// The leave 1.0.12 wrote, and whatever the person already threw away
			if (preg_match(self::EVENT_URI, $event['uri']) === 1 || $event['deleted']) {
				$backend->deleteCalendarObject($calendarId, $event['uri'], CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
				continue;
			}
			if ($target !== null && !$this->holds($target, $event['uri'], $event['uid'])) {
				$backend->moveCalendarObject($principal, $event['id'], $principal, $target, $event['uri']);
			}
		}
		if ($this->events($calendarId) === []) {
			$this->moveToTrashBin($calendarId);
			$backend->deleteCalendar($calendarId, true);
			return;
		}
		$this->rename($calendarId, $uid);
	}

	/**
	 * The person's default calendar, `personal` when that is unset, missing or
	 * the old calendar itself; null when there is none to move to.
	 */
	private function targetCalendar(string $principal, string $uid, int $oldCalendarId): ?int {
		$default = $this->userConfig->getValueString($uid, 'dav', 'defaultCalendar', self::FALLBACK_TARGET);
		if ($default === self::CALENDAR_URI) {
			// New events would go to a calendar that is about to go
			$this->userConfig->deleteUserConfig($uid, 'dav', 'defaultCalendar');
			$default = self::FALLBACK_TARGET;
		}
		foreach (array_unique([$default, self::FALLBACK_TARGET]) as $uri) {
			$id = $this->calendarId($principal, $uri);
			if ($id !== null && $id !== $oldCalendarId) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * @return list<array{id: int, principaluri: string}>
	 */
	private function oldCalendars(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'principaluri')
			->from('calendars')
			->where($qb->expr()->eq('uri', $qb->createNamedParameter(self::CALENDAR_URI)))
			->andWhere($qb->expr()->like('principaluri', $qb->createNamedParameter($this->db->escapeLikeParameter(self::PRINCIPAL_PREFIX) . '%')))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$result = $qb->executeQuery();
		$calendars = [];
		while ($row = $result->fetch()) {
			$calendars[] = ['id' => (int)$row['id'], 'principaluri' => (string)$row['principaluri']];
		}
		$result->closeCursor();
		return $calendars;
	}

	private function calendarId(string $principal, string $uri): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('calendars')
			->where($qb->expr()->eq('principaluri', $qb->createNamedParameter($principal)))
			->andWhere($qb->expr()->eq('uri', $qb->createNamedParameter($uri)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		return $id === false ? null : (int)$id;
	}

	/**
	 * The calendar's events, those in the trash bin included
	 *
	 * @return list<array{id: int, uri: string, uid: string, deleted: bool}>
	 */
	private function events(int $calendarId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'uri', 'uid', 'deleted_at')
			->from('calendarobjects')
			->where($qb->expr()->eq('calendarid', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('calendartype', $qb->createNamedParameter(CalDavBackend::CALENDAR_TYPE_CALENDAR, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$events = [];
		while ($row = $result->fetch()) {
			$events[] = ['id' => (int)$row['id'], 'uri' => (string)$row['uri'], 'uid' => (string)$row['uid'], 'deleted' => $row['deleted_at'] !== null];
		}
		$result->closeCursor();
		return $events;
	}

	/** Whether the calendar already has an event of this name or uid */
	private function holds(int $calendarId, string $uri, string $uid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('calendarobjects')
			->where($qb->expr()->eq('calendarid', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('calendartype', $qb->createNamedParameter(CalDavBackend::CALENDAR_TYPE_CALENDAR, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('uri', $qb->createNamedParameter($uri)),
				$qb->expr()->eq('uid', $qb->createNamedParameter($uid)),
			))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * As for the team calendar (Version1019…): a calendar in the trash bin is
	 * deleted by the dav app without an activity for anybody it was shared with.
	 */
	private function moveToTrashBin(int $calendarId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('calendars')
			->set('deleted_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$qb->executeStatement();
	}

	/** In the person's language, and a new sync token so their clients pick it up */
	private function rename(int $calendarId, string $uid): void {
		$l = $this->l10nFactory->get('absence', $this->l10nFactory->getUserLanguage($this->userManager->get($uid)));
		$qb = $this->db->getQueryBuilder();
		$qb->update('calendars')
			->set('displayname', $qb->createNamedParameter($l->t('Absence (your own events)')))
			->set('synctoken', $qb->func()->add('synctoken', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
