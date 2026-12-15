<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Notification;

use OCA\Absence\Service\CarryOverReminderService;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\NoticeService;
use OCA\Absence\Service\NotificationService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	/** The notifications that ask their recipient for a decision, with buttons to give it */
	private const DECIDING = [
		NotificationService::SUBJECT_NEW_REQUEST,
		NotificationService::SUBJECT_ESCALATION,
		// The reminder exists *because* the decision is overdue — it is the place
		// a one-click answer pays off most.
		NotificationService::SUBJECT_REMINDER,
		NotificationService::SUBJECT_WITHDRAWAL,
	];

	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
	) {
	}

	#[\Override]
	public function getID(): string {
		return ConfigService::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get(ConfigService::APP_ID)->t('Absence');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== ConfigService::APP_ID) {
			throw new UnknownNotificationException('Notification not from Absence');
		}
		$l = $this->l10nFactory->get(ConfigService::APP_ID, $languageCode);
		switch ($notification->getSubject()) {
			case NotificationService::SUBJECT_MISSING_REGION:
				return $this->prepareMissingRegion($notification, $l);
			case NotificationService::SUBJECT_CARRYOVER_EXPIRING:
				return $this->prepareCarryOverExpiring($notification, $l);
			case NotificationService::SUBJECT_MANAGER_CHANGED:
				return $this->prepareManagerChange($notification, $l);
			case NotificationService::SUBJECT_REGION_SET:
			case NotificationService::SUBJECT_REGION_PROPOSED:
			case NotificationService::SUBJECT_REGION_DECIDED:
				return $this->prepareRegionChange($notification, $l);
		}
		$params = $notification->getSubjectParameters();
		$employee = $this->displayName($l, (string)($params['employee'] ?? ''));
		$requestId = (string)($params['requestId'] ?? $notification->getObjectId());
		// Notifications stored before notes were carried have none of these keys.
		$note = trim((string)($params['note'] ?? ''));
		$noteAuthor = $this->displayName($l, (string)($params['noteAuthor'] ?? ''));
		$notice = isset($params['noticeDays'], $params['noticePeriod'])
			? ['days' => (int)$params['noticeDays'], 'noticePeriod' => (int)$params['noticePeriod']]
			: null;

		[$subject, $message] = match ($notification->getSubject()) {
			NotificationService::SUBJECT_NEW_REQUEST => [
				$notice !== null
					? $l->t('Short notice: leave request from %s', [$employee])
					: $l->t('New leave request from %s', [$employee]),
				$l->t('Review it in Absence.'),
			],
			NotificationService::SUBJECT_ESCALATION => [
				$notice !== null
					? $l->t('Short notice: leave request from %s needs HR', [$employee])
					: $l->t('Leave request from %s needs HR', [$employee]),
				$l->t('This request is with HR and needs approval.'),
			],
			NotificationService::SUBJECT_APPROVED => [
				$l->t('Your leave was approved 🎉'),
				$l->t('Enjoy your time off!'),
			],
			NotificationService::SUBJECT_REJECTED => [
				$l->t('Your leave request was declined'),
				'',
			],
			NotificationService::SUBJECT_REMINDER => [
				$notice !== null
					? $l->t('Short notice: %s is still waiting for approval', [$employee])
					: $l->t('Reminder: %s is waiting for approval', [$employee]),
				'',
			],
			NotificationService::SUBJECT_WITHDRAWAL => [
				$l->t('%s requested to withdraw approved leave', [$employee]),
				$l->t('Review the withdrawal in Absence.'),
			],
			NotificationService::SUBJECT_WITHDRAWAL_REJECTED => [
				$l->t('Your withdrawal request was declined'),
				$l->t('Your leave stays approved.'),
			],
			NotificationService::SUBJECT_REPLACEMENT_ASSIGNED => [
				$l->t('You are covering for %s 🌱', [$employee]),
				$l->t('They named you as their replacement while they are on leave.'),
			],
			NotificationService::SUBJECT_REPLACEMENT_CANCELLED => [
				$l->t('No longer covering for %s', [$employee]),
				$l->t('Their leave was cancelled.'),
			],
			NotificationService::SUBJECT_ABSENCE_RECORDED => [
				$this->absentSubject($l, $employee, (string)($params['start'] ?? ''), (string)($params['end'] ?? '')),
				$l->t('HR recorded this absence.'),
			],
			NotificationService::SUBJECT_SICK_REPORTED => [
				$l->t('%s reported sick leave', [$employee]),
				$this->absentSubject($l, $employee, (string)($params['start'] ?? ''), (string)($params['end'] ?? '')),
			],
			NotificationService::SUBJECT_SICK_OPEN => [
				$l->t('You are on sick leave'),
				$l->t('Get well soon. Click "I\'m back" when you return, nothing to do until then.'),
			],
			NotificationService::SUBJECT_SICK_BACK => [
				$l->t('%s is back', [$employee]),
				$this->absentSubject($l, $employee, (string)($params['start'] ?? ''), (string)($params['end'] ?? '')),
			],
			NotificationService::SUBJECT_SICK_EXPECTED_BACK => [
				$l->t('%s is expected back today', [$employee]),
				$l->t('Still off? Extend their sick leave after you hear from them.'),
			],
			NotificationService::SUBJECT_SICK_LONG => [
				$l->t('Long sick leave: %s', [$employee]),
				$l->t('Their sick leave within the last 12 months passed the limit HR set. A return-to-work talk may be due.'),
			],
			NotificationService::SUBJECT_SICK_DATES_CHANGED => [
				$l->t('Sick leave of %s changed', [$employee]),
				$this->absentSubject($l, $employee, (string)($params['start'] ?? ''), (string)($params['end'] ?? '')),
			],
			NotificationService::SUBJECT_SICK_CANCELLED => [
				$l->t('Sick leave of %s cancelled', [$employee]),
				$this->absentSubject($l, $employee, (string)($params['start'] ?? ''), (string)($params['end'] ?? '')),
			],
			NotificationService::SUBJECT_SICK_NOTE_PROVIDED => [
				$l->t('%s provided their doctor\'s note', [$employee]),
				$l->t('It went to HR with their sick leave.'),
			],
			NotificationService::SUBJECT_SICK_NOTE_MISSING => [
				$l->t('Please add your doctor\'s note'),
				$l->t('Your sick leave has no doctor\'s note yet. It is required: add it to your sick leave.'),
			],
			NotificationService::SUBJECT_SICK_STILL_OPEN => [
				$l->t('Is %s still on sick leave?', [$employee]),
				$l->t('Their sick leave has no end date. Confirm it goes on, or say they are back.'),
			],
			NotificationService::SUBJECT_COMMENT => [
				$noteAuthor !== ''
					? $l->t('%s commented on a leave request', [$noteAuthor])
					: $l->t('New comment on a leave request'),
				'',
			],
			default => throw new UnknownNotificationException('Unknown subject'),
		};

		// The substance beats the boilerplate that would otherwise fill this line:
		// "Review it in Absence." says nothing the Review button doesn't, while the
		// dates asked for, how short the notice is and what the employee wrote are
		// the reasons to look at all. The dates lead, as Approve answers for them;
		// the warning comes next, because it bears on the answer rather than the ask.
		$summary = in_array($notification->getSubject(), self::DECIDING, true) ? $this->requestSummary($l, $params) : '';
		$detail = implode(' ', array_filter([
			$notice !== null ? NoticeService::sentence($l, $notice) : '',
			$note,
		]));
		if ($summary !== '' || $detail !== '') {
			$message = implode(' · ', array_filter([$summary, $detail]));
		}

		$notification->setParsedSubject($subject);
		if ($message !== '') {
			$notification->setParsedMessage($message);
		}
		$notification->setIcon($this->icon());

		$link = $this->appLink('#/requests/' . $requestId);
		$notification->setLink($link);

		$this->addDecisionActions($notification, $l, $requestId, $link, (string)($params['updatedAt'] ?? ''));
		$this->addSickActions($notification, $l, $requestId, $link);

		return $notification;
	}

	/**
	 * Buttons for the people who still owe this request a decision.
	 *
	 * Approving is the common answer and the one that needs nothing typed, so it
	 * happens in place: the button POSTs to the same endpoint the app uses, and the
	 * notification disappears. Declining is deliberately *not* a one-click verdict —
	 * §5.2 requires a reason, and a manager who could reject someone's holiday from
	 * a toast without saying why would be a worse app, not a faster one. Its button
	 * therefore opens the request with the reason box already unfolded, which is
	 * still a step better than "Review" for someone who has decided to say no.
	 */
	private function addDecisionActions(INotification $notification, IL10N $l, string $requestId, string $link, string $updatedAt): void {
		$subject = $notification->getSubject();
		if (!in_array($subject, self::DECIDING, true)) {
			return;
		}

		// A withdrawal asks the opposite question, so the buttons have to read the
		// opposite way — the same wording the sidebar uses (RequestSidebar.vue).
		$isWithdrawal = $subject === NotificationService::SUBJECT_WITHDRAWAL;

		// The request as it was when this notification was sent: once it has been
		// edited, the click is refused rather than taken as a yes to the new dates.
		// A notification stored without it has no version to approve (§5.2).
		if ($updatedAt !== '') {
			$approve = $notification->createAction();
			$approve->setLabel('approve')
				->setParsedLabel($isWithdrawal ? $l->t('Approve withdrawal') : $l->t('Approve'))
				->setLink($this->urlGenerator->linkToOCSRouteAbsolute('absence.request.approve', ['id' => $requestId, 'updatedAt' => $updatedAt]), 'POST')
				->setPrimary(true);
			$notification->addParsedAction($approve);
		}

		$decline = $notification->createAction();
		$decline->setLabel('decline')
			->setParsedLabel($isWithdrawal ? $l->t('Keep leave') : $l->t('Decline'))
			// The query rides inside the hash, where the SPA router reads it.
			->setLink($link . '?decide=decline', 'WEB')
			->setPrimary(false);
		$notification->addParsedAction($decline);

		$open = $notification->createAction();
		$open->setLabel('open')
			->setParsedLabel($l->t('Review'))
			->setLink($link, 'WEB')
			->setPrimary(false);
		$notification->addParsedAction($open);
	}

	/**
	 * The answers to the questions about sick leave (§5.6). Confirming that it
	 * goes on needs nothing typed and happens in place; saying somebody is back
	 * asks for their first day, so it opens the request with that question.
	 */
	private function addSickActions(INotification $notification, IL10N $l, string $requestId, string $link): void {
		$subject = $notification->getSubject();
		if ($subject === NotificationService::SUBJECT_SICK_STILL_OPEN) {
			$confirm = $notification->createAction();
			$confirm->setLabel('confirm')
				->setParsedLabel($l->t('Still on sick leave'))
				->setLink($this->urlGenerator->linkToOCSRouteAbsolute('absence.sick.confirm', ['id' => $requestId]), 'POST')
				->setPrimary(true);
			$notification->addParsedAction($confirm);
		}
		if (in_array($subject, [NotificationService::SUBJECT_SICK_OPEN, NotificationService::SUBJECT_SICK_STILL_OPEN], true)) {
			$back = $notification->createAction();
			$back->setLabel('back')
				->setParsedLabel($subject === NotificationService::SUBJECT_SICK_OPEN ? $l->t('I\'m back') : $l->t('They are back'))
				->setLink($link . '?sick=back', 'WEB')
				->setPrimary($subject === NotificationService::SUBJECT_SICK_OPEN);
			$notification->addParsedAction($back);
		}
		if ($subject === NotificationService::SUBJECT_SICK_NOTE_MISSING) {
			$add = $notification->createAction();
			$add->setLabel('add')
				->setParsedLabel($l->t('Add the note'))
				->setLink($link, 'WEB')
				->setPrimary(true);
			$notification->addParsedAction($add);
		}
		if ($subject === NotificationService::SUBJECT_SICK_EXPECTED_BACK) {
			$extend = $notification->createAction();
			$extend->setLabel('extend')
				->setParsedLabel($l->t('Extend'))
				->setLink($link . '?sick=extend', 'WEB')
				->setPrimary(true);
			$notification->addParsedAction($extend);
		}
	}

	/**
	 * The employee reads that their manager changed, the new manager that the
	 * employee now reports to them, the former one that they no longer do (and
	 * lands on their team, as the profile may be closed to them by now). Older
	 * notifications HR got read whose manager changed. All read who changed it,
	 * from whom to whom.
	 */
	private function prepareMissingRegion(INotification $notification, IL10N $l): INotification {
		$code = (string)($notification->getSubjectParameters()['code'] ?? '');
		$example = (string)($notification->getSubjectParameters()['example'] ?? '');
		$incomplete = $code !== '';
		return $notification->setParsedSubject($incomplete ? $l->t('Please complete your public holiday region code') : $l->t('Please set your public holiday region code'))
			->setParsedMessage($incomplete
				? $l->t('HR asks you to add your region on your profile: %1$s has regional public holidays, so a code like %2$s decides which days are off for you.', [$code, $example])
				: $l->t('HR asks you to set it on your profile: it decides which public holidays are days off for you.'))
			->setIcon($this->icon())
			->setLink($this->appLink('#/profile'));
	}

	/**
	 * A region code someone set or asked for (§7.2): HR read it, and approve or
	 * reject a change; the person reads what HR decided.
	 */
	private function prepareRegionChange(INotification $notification, IL10N $l): INotification {
		$params = $notification->getSubjectParameters();
		$subject = $notification->getSubject();
		if ($subject === NotificationService::SUBJECT_REGION_DECIDED) {
			$code = (string)($params['code'] ?? '');
			return $notification->setParsedSubject(!empty($params['approved'])
				? $l->t('Your public holiday region is now %s', [$code])
				: $l->t('Your public holiday region stays as it was'))
				->setParsedMessage(!empty($params['approved'])
					? $l->t('%s approved the change you requested.', [$this->displayName($l, (string)($params['actor'] ?? ''))])
					: $l->t('%1$s did not approve %2$s. Ask HR if it should change.', [$this->displayName($l, (string)($params['actor'] ?? '')), $code]))
				->setIcon($this->icon())
				->setLink($this->appLink('#/profile'));
		}
		$uid = (string)($params['employee'] ?? '');
		if ($uid === '') {
			throw new UnknownNotificationException('Incomplete region change');
		}
		$name = $this->displayName($l, $uid);
		$before = (string)($params['before'] ?? '');
		$after = (string)($params['after'] ?? '');
		$notification->setIcon($this->icon())
			->setLink($this->appLink('#/profile/' . rawurlencode($uid)));
		if ($subject === NotificationService::SUBJECT_REGION_SET) {
			return $notification->setParsedSubject($l->t('%1$s set their public holiday region to %2$s', [$name, $after]))
				->setParsedMessage($before === '' ? $l->t('They had none before.') : $l->t('It was %s, without the region.', [$before]));
		}
		$notification->setParsedSubject($l->t('%1$s requested to change their public holiday region to %2$s', [$name, $after]))
			->setParsedMessage($l->t('It is %s now. It changes once you approve.', [$before]));
		foreach (['approve' => $l->t('Approve'), 'reject' => $l->t('Decline')] as $action => $label) {
			$button = $notification->createAction();
			$button->setLabel($action)
				->setParsedLabel($label)
				->setLink($this->urlGenerator->linkToOCSRouteAbsolute('absence.profile.' . $action . 'Region', ['uid' => $uid]), 'POST')
				->setPrimary($action === 'approve');
			$notification->addParsedAction($button);
		}
		return $notification;
	}

	private function prepareCarryOverExpiring(INotification $notification, IL10N $l): INotification {
		$days = (float)($notification->getSubjectParameters()['days'] ?? 0.0);
		$date = (string)($notification->getSubjectParameters()['date'] ?? '');
		if ($days <= 0.0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
			throw new UnknownNotificationException('Incomplete carry-over reminder');
		}
		return $notification->setParsedSubject(CarryOverReminderService::sentence($l, $days, $date))
			->setParsedMessage(CarryOverReminderService::hint($l))
			->setIcon($this->icon())
			->setLink($this->appLink('#/my'));
	}

	private function icon(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(ConfigService::APP_ID, 'app-dark.svg'));
	}

	/** The app's page, opened at a route of its own like '#/my' */
	private function appLink(string $fragment): string {
		return $this->urlGenerator->linkToRouteAbsolute('absence.page.index') . $fragment;
	}

	private function prepareManagerChange(INotification $notification, IL10N $l): INotification {
		$params = $notification->getSubjectParameters();
		$employeeUid = (string)($params['employee'] ?? '');
		if ($employeeUid === '') {
			throw new UnknownNotificationException('Incomplete manager change');
		}
		$user = $notification->getUser();
		$own = $user === $employeeUid;
		$name = $this->displayName($l, $employeeUid);
		$isNew = in_array($user, (array)($params['after'] ?? []), true);
		$isFormer = !$isNew && in_array($user, (array)($params['before'] ?? []), true);
		$subject = match (true) {
			$own => $l->t('Your manager was changed'),
			$isNew => $l->t('%s now reports to you', [$name]),
			$isFormer => $l->t('%s no longer reports to you', [$name]),
			default => $l->t('The manager of %s was changed', [$name]),
		};
		$link = $isFormer ? '#/team' : '#/profile' . ($own ? '' : '/' . rawurlencode($employeeUid));
		return $notification->setParsedSubject($subject)
			->setParsedMessage($l->t('%1$s changed it from %2$s to %3$s.', [
				$this->displayName($l, (string)($params['actor'] ?? '')),
				$this->names($l, $params['before'] ?? []),
				$this->names($l, $params['after'] ?? []),
			]))
			->setIcon($this->icon())
			->setLink($this->appLink($link));
	}

	private function names(IL10N $l, mixed $uids): string {
		$names = array_map(fn (mixed $uid): string => $this->displayName($l, (string)$uid), is_array($uids) ? $uids : []);
		return $names === [] ? $l->t('nobody') : implode(', ', $names);
	}

	private function absentSubject(IL10N $l, string $employee, string $start, string $end): string {
		if ($start === '' || $end === '') {
			return $l->t('%s is absent', [$employee]);
		}
		if ($start === $end) {
			return $l->t('%1$s is absent on %2$s', [$employee, $this->formatDate($l, $start)]);
		}
		return $l->t('%1$s is absent from %2$s to %3$s', [$employee, $this->formatDate($l, $start), $this->formatDate($l, $end)]);
	}

	private function formatDate(IL10N $l, string $date): string {
		return (string)$l->l('date', new \DateTime($date), ['width' => 'medium']);
	}

	/**
	 * What a decision is about, like "Jan 11, 2027 – Jan 22, 2027 · 10 days": the
	 * dates, and the working days where the notification carries them. Empty for
	 * a notification stored without dates. No leave type: it would have to be
	 * held back from managers on a confidential request (§5.7).
	 *
	 * @param array<array-key, mixed> $params
	 */
	private function requestSummary(IL10N $l, array $params): string {
		$start = (string)($params['start'] ?? '');
		$end = (string)($params['end'] ?? '');
		if ($start === '' || $end === '') {
			return '';
		}
		$range = $start === $end
			? $this->formatDate($l, $start)
			: $this->formatDate($l, $start) . ' – ' . $this->formatDate($l, $end);
		$days = is_numeric($params['workingDays'] ?? null) ? (float)$params['workingDays'] : 0.0;
		if ($days <= 0.0) {
			return $range;
		}
		// A fraction (a half day stored before §3.3) takes the plural: "1.5 days".
		$count = floor($days) === $days ? (int)$days : 2;
		return $range . ' · ' . $l->n('%s day', '%s days', $count, [$this->formatNumber($l, $days)]);
	}

	/** A count of days in the reader's locale, with at most one decimal: "1,5" in German. */
	private function formatNumber(IL10N $l, float $value): string {
		if (class_exists(\NumberFormatter::class)) {
			try {
				$formatter = new \NumberFormatter($l->getLocaleCode() ?: $l->getLanguageCode(), \NumberFormatter::DECIMAL);
				$formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 1);
				$formatted = $formatter->format($value);
				if ($formatted !== false) {
					return $formatted;
				}
			} catch (\Throwable) {
				// An unknown locale falls back to the plain number below.
			}
		}
		return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
	}

	private function displayName(IL10N $l, string $uid): string {
		if ($uid === '') {
			return '';
		}
		return $this->userManager->get($uid)?->getDisplayName() ?? $l->t('Deleted account');
	}
}
