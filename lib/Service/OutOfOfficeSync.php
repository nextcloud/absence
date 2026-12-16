<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\LeaveRequest;
use OCA\DAV\BackgroundJob\OutOfOfficeEventDispatcherJob;
use OCA\DAV\CalDAV\TimezoneService;
use OCA\DAV\Db\AbsenceMapper;
use OCA\DAV\Service\AbsenceService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\User\Events\OutOfOfficeClearedEvent;
use OCP\User\IAvailabilityCoordinator;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sets the out-of-office of someone with approved leave (§10.1), the one of
 * Settings > Availability that other apps answer and show from.
 *
 * Nextcloud keeps one out-of-office per person, written by the dav app's
 * AbsenceService: there is no public API to write it. That service is fetched
 * from the container when needed, so the app works on without the dav app.
 *
 * The app only ever changes or removes an out-of-office that is still exactly
 * what it wrote, which it recognises by a signature of the fields. Once the
 * person changes or removes it, it is theirs; one that has ended makes room
 * for the leave again.
 */
class OutOfOfficeSync {
	public function __construct(
		private IAvailabilityCoordinator $coordinator,
		private ContainerInterface $container,
		private IUserManager $userManager,
		private IUserConfig $userConfig,
		private IFactory $l10nFactory,
		private IJobList $jobList,
		private IEventDispatcher $dispatcher,
		private LoggerInterface $logger,
		private ReplacementService $replacements,
	) {
	}

	/**
	 * Brings the person's out-of-office in line with their leave.
	 *
	 * @param ?int $setFor the request the app set the out-of-office for
	 * @param ?string $signature what the app wrote, null once it is not the app's
	 * @param ?LeaveRequest $wanted the leave in effect today, else the next one, which is set from the day before it starts
	 * @param ?string $kind the leave's status ({@see UserStatusSync} message id)
	 * @return array{0: ?int, 1: ?string} the request and signature the app holds now
	 */
	public function sync(IUser $user, string $today, ?int $setFor, ?string $signature, ?LeaveRequest $wanted, ?string $kind): array {
		if (!$this->coordinator->isEnabled()) {
			$this->logger->debug('Absence: out-of-office is switched off on this server', ['app' => 'absence']);
			return [$setFor, $signature];
		}
		$service = $this->absenceService();
		if ($service === null) {
			return [$setFor, $signature];
		}
		$uid = $user->getUID();
		$existing = $service->getAbsence($uid);
		$current = $existing === null ? null : self::sign($existing->getFirstDay(), $existing->getLastDay(), $existing->getStatus(), $existing->getMessage(), $existing->getReplacementUserId());
		$ours = $signature !== null && $current === $signature;

		// Nextcloud keeps one out-of-office per person: the leave takes it the day
		// before it starts, not when it is approved, so that it stays free for
		// what the person plans in between
		$due = $wanted !== null && $kind !== null
			&& $wanted->getStartDate() <= (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
		if (!$due) {
			if ($ours && !$this->clear($user)) {
				return [$setFor, $signature];
			}
			return [null, null];
		}

		$requestId = (int)$wanted->getId();
		[$status, $message, $replacement] = $this->texts($user, $wanted, $kind, $today);
		$wantedSignature = self::sign($wanted->getStartDate(), $wanted->getEndDate(), $status, $message, $replacement?->getUID());
		if ($ours && $wantedSignature === $signature) {
			return [$requestId, $signature];
		}
		if (!$ours && $existing === null && $setFor === $requestId) {
			// The person removed it during this leave: it stays off
			return [$setFor, null];
		}
		if (!$ours && $existing !== null && $existing->getLastDay() >= $today) {
			// One of their own, or their changes to the app's, that has not ended
			$this->logger->debug('Absence: the person set an out-of-office of their own, the leave is not added', ['app' => 'absence']);
			return [$setFor === $requestId ? $setFor : null, null];
		}
		$service->createOrUpdateAbsence($user, $wanted->getStartDate(), $wanted->getEndDate(), $status, $message, $replacement?->getUID(), $replacement?->getDisplayName());
		$this->coordinator->clearCache($uid);
		return [$requestId, $wantedSignature];
	}

	/**
	 * The short status and the message, in the person's language. The status
	 * says what colleagues see of the leave (§8): "Vacation", "Sick" or
	 * "Absent". The message names no leave type.
	 *
	 * Nextcloud keeps one replacement: the one covering today, so the next one
	 * takes over on their first day. The message names who covers today and
	 * who takes over from them.
	 *
	 * @return array{0: string, 1: string, 2: ?IUser} status, message, replacement
	 */
	private function texts(IUser $user, LeaveRequest $request, string $kind, string $today): array {
		$lang = $this->l10nFactory->getUserLanguage($user);
		$locale = $this->userConfig->getValueString($user->getUID(), 'core', 'locale');
		$l = $this->l10nFactory->get(ConfigService::APP_ID, $lang, $locale !== '' ? $locale : null);
		$status = LeaveVisibility::label(match ($kind) {
			UserStatusSync::VACATIONING => LeaveVisibility::VACATION,
			UserStatusSync::SICK_LEAVE => LeaveVisibility::SICK,
			default => LeaveVisibility::ABSENT,
		}, $l);
		$date = static fn (string $day): string => (string)$l->l('date', new \DateTime($day . ' 12:00:00'), ['width' => 'long']);
		$message = $l->t('I\'m out of office until %s.', [$date($request->getEndDate())]);
		// Who covers today, and who takes over from them: the sync runs daily, so the
		// message moves on with each handover
		$replacements = $this->replacements->forRequest((int)$request->getId());
		$covering = ReplacementService::coveringOn($replacements, $today);
		$current = $covering === null ? null : $this->userManager->get($covering->getReplacementUid());
		$next = null;
		foreach ($replacements as $index => $replacement) {
			if ($replacement === $covering) {
				$next = $replacements[$index + 1] ?? null;
			}
		}
		$nextName = $next === null ? null : $this->userManager->get($next->getReplacementUid())?->getDisplayName();
		if ($current !== null && $covering !== null && $nextName !== null) {
			$message .= ' ' . $l->t('Please contact %1$s until %2$s, then %3$s.', [$current->getDisplayName(), $date($covering->getLastDay()), $nextName]);
		} elseif ($current !== null) {
			$message .= ' ' . $l->t('Please contact %s instead.', [$current->getDisplayName()]);
		}
		return [$status, $message, $current];
	}

	private static function sign(string $firstDay, string $lastDay, string $status, string $message, ?string $replacementUid): string {
		// The dav app stores no replacement as ''
		return sha1(json_encode([$firstDay, $lastDay, $status, $message, (string)$replacementUid], JSON_THROW_ON_ERROR));
	}

	/**
	 * Removes the person's out-of-office as the dav app's AbsenceService does,
	 * but only its own two start and end jobs: clearAbsence() of Nextcloud 35 and
	 * 36 removes those jobs of everybody, and other people's out-of-office then
	 * never starts or ends for the apps that listen.
	 */
	private function clear(IUser $user): bool {
		try {
			$mapper = $this->container->get(AbsenceMapper::class);
			$zones = $this->container->get(TimezoneService::class);
		} catch (\Throwable $e) {
			$this->logger->info('Absence: the dav app is not available, the out-of-office is left as it is', ['app' => 'absence', 'exception' => $e]);
			return false;
		}
		$uid = $user->getUID();
		try {
			$absence = $mapper->findByUserId($uid);
		} catch (DoesNotExistException) {
			return true;
		}
		$mapper->delete($absence);
		/** @var class-string<\OCP\BackgroundJob\IJob> $job */
		$job = OutOfOfficeEventDispatcherJob::class;
		foreach ([OutOfOfficeEventDispatcherJob::EVENT_START, OutOfOfficeEventDispatcherJob::EVENT_END] as $event) {
			// The argument AbsenceService scheduled them with
			$this->jobList->remove($job, ['id' => $absence->getId(), 'event' => $event]);
		}
		$this->dispatcher->dispatchTyped(new OutOfOfficeClearedEvent(
			$absence->toOutOufOfficeData($user, $zones->getUserTimezone($uid) ?? $zones->getDefaultTimezone()),
		));
		$this->coordinator->clearCache($uid);
		return true;
	}

	private function absenceService(): ?AbsenceService {
		try {
			return $this->container->get(AbsenceService::class);
		} catch (\Throwable $e) {
			$this->logger->info('Absence: the dav app is not available, the out-of-office is left as it is', ['app' => 'absence', 'exception' => $e]);
			return null;
		}
	}
}
