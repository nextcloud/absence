<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\UserStatus\Service\StatusService;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUser;
use OCP\UserStatus\IManager;
use OCP\UserStatus\IUserStatus;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sets the predefined user status of someone on leave (§10.1) and gives them
 * back their own once it ends.
 *
 * The status is set with a backup of the one the person had, as calls and
 * office hours do, so reverting it restores theirs. A status the person picks
 * themselves during the leave is theirs: it is neither replaced nor reverted.
 * One another automation took away is set again.
 *
 * IUserStatus tells neither the message id nor who set a status, so reading
 * goes through user_status's own StatusService, fetched from the container.
 */
class UserStatusSync {
	public const VACATIONING = IUserStatus::MESSAGE_VACATION;
	public const SICK_LEAVE = 'sick-leave';
	public const OUT_OF_OFFICE = IUserStatus::MESSAGE_OUT_OF_OFFICE;

	/**
	 * The icon user_status shows for each predefined status (PredefinedStatusService,
	 * the same on Nextcloud 35 and 36): IUserStatus has no message id, the icon tells
	 * whether the status is still the one the app set.
	 */
	private const ICONS = [
		self::VACATIONING => '🌴',
		self::SICK_LEAVE => '🤒',
		self::OUT_OF_OFFICE => '🛑',
	];

	/**
	 * Statuses other automations set with a backup: out-of-office from the
	 * Availability settings, office hours and calendar events. Reverted first, so
	 * that the backup of the leave status is the person's own. A status the person
	 * picks has no backup, and reverting leaves it alone.
	 */
	private const AUTOMATED = [
		IUserStatus::MESSAGE_OUT_OF_OFFICE,
		IUserStatus::MESSAGE_AVAILABILITY,
		IUserStatus::MESSAGE_CALENDAR_BUSY,
		IUserStatus::MESSAGE_CALENDAR_BUSY_TENTATIVE,
	];

	public function __construct(
		private IManager $manager,
		private IAppManager $appManager,
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Brings the person's status in line with their leave.
	 *
	 * @param ?string $set the message id the app set and has not reverted yet
	 * @param ?string $wanted the message id the leave asks for today, null for none
	 * @return ?string the message id the app has set now
	 */
	public function sync(IUser $user, ?string $set, ?string $wanted): ?string {
		if ($set === $wanted && $wanted === null) {
			return null;
		}
		if (!$this->appManager->isEnabledForUser('user_status', $user)) {
			$this->logger->debug('Absence: user_status is not enabled, the status is left as it is', ['app' => 'absence']);
			return $set;
		}
		$uid = $user->getUID();
		if ($set === $wanted) {
			if (!$this->wasTakenAway($uid, $wanted)) {
				return $set;
			}
			// Nothing of the app's is left to revert
			$set = null;
		}
		if ($set !== null) {
			$this->revert($uid, $set);
		}
		if ($wanted === null) {
			return null;
		}
		foreach (self::AUTOMATED as $messageId) {
			$this->manager->revertUserStatus($uid, $messageId, IUserStatus::DND);
		}
		$this->manager->setUserStatus($uid, $wanted, IUserStatus::DND, true);
		if (!$this->isShowing($uid, $wanted)) {
			// Another automated status holds the backup (a call): next run
			$this->logger->debug('Absence: the leave status could not be set yet', ['app' => 'absence']);
			return null;
		}
		return $wanted;
	}

	/**
	 * Whether the leave status the app set is gone without the person having
	 * picked another: another automation reverted it, as the office hours one
	 * does to an out-of-office status while no out-of-office is in effect.
	 *
	 * What is there instead tells the two apart only in part. No status at all,
	 * a status of another automation, or one without a message that the person
	 * never chose (user_status keeps `isUserDefined` on whatever they pick, and
	 * on the leave status) was not picked during the leave. Anything else may be
	 * the status they had before coming back or one they just picked: it is left
	 * alone.
	 */
	private function wasTakenAway(string $uid, string $wanted): bool {
		try {
			$status = $this->container->get(StatusService::class)->findByUserId($uid);
		} catch (DoesNotExistException) {
			return true;
		} catch (\Throwable) {
			// Without user_status's own service nothing tells: it stays as it is
			return false;
		}
		$messageId = $status->getMessageId();
		if ($messageId === $wanted) {
			return false;
		}
		return in_array($messageId, self::AUTOMATED, true)
			|| ($messageId === null && (string)$status->getCustomMessage() === '' && !$status->getIsUserDefined());
	}

	/**
	 * Gives the person back the status they had. Where there is none to go back
	 * to, the leave status is removed: they had none before, or they switched
	 * between online and away during the leave, which drops the backup and keeps
	 * the leave's message. Then only the message goes.
	 */
	private function revert(string $uid, string $messageId): void {
		try {
			$service = $this->container->get(StatusService::class);
			if ($service->revertUserStatus($uid, $messageId) !== null) {
				return;
			}
			$status = $service->findByUserId($uid);
			if ($status->getMessageId() !== $messageId) {
				// A status of their own
				return;
			}
			if ($status->getStatus() === IUserStatus::DND) {
				$service->removeUserStatus($uid);
			} else {
				$service->clearMessage($uid);
			}
		} catch (DoesNotExistException) {
			// No status at all
		} catch (\Throwable $e) {
			$this->manager->revertUserStatus($uid, $messageId, IUserStatus::DND);
			$this->logger->info('Absence: user_status could not remove a leave status that has no backup', ['app' => 'absence', 'exception' => $e]);
		}
	}

	private function isShowing(string $uid, string $messageId): bool {
		$status = $this->manager->getUserStatuses([$uid])[$uid] ?? null;
		return $status !== null
			&& $status->getStatus() === IUserStatus::DND
			&& $status->getIcon() === self::ICONS[$messageId];
	}
}
