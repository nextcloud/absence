<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Service;

use OCA\Absence\Db\CommentMailMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\RequestComment;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Sends Nextcloud notifications and emails for request lifecycle events (spec §11).
 * Every send is best-effort — a mail/notification failure never breaks the workflow.
 */
class NotificationService {
	// Notification subject keys, parsed by the Notifier.
	public const SUBJECT_NEW_REQUEST = 'new_request';
	public const SUBJECT_ESCALATION = 'escalation';
	public const SUBJECT_APPROVED = 'approved';
	public const SUBJECT_REJECTED = 'rejected';
	public const SUBJECT_REMINDER = 'reminder';
	public const SUBJECT_WITHDRAWAL = 'withdrawal';
	public const SUBJECT_WITHDRAWAL_REJECTED = 'withdrawal_rejected';
	public const SUBJECT_REPLACEMENT_ASSIGNED = 'replacement_assigned';
	public const SUBJECT_REPLACEMENT_CANCELLED = 'replacement_cancelled';
	public const SUBJECT_COMMENT = 'comment_added';
	public const SUBJECT_ABSENCE_RECORDED = 'absence_recorded';
	public const SUBJECT_SICK_REPORTED = 'sick_reported';
	public const SUBJECT_SICK_OPEN = 'sick_open';
	public const SUBJECT_SICK_BACK = 'sick_back';
	public const SUBJECT_SICK_EXPECTED_BACK = 'sick_expected_back';
	public const SUBJECT_SICK_NOTE_MISSING = 'sick_note_missing';
	public const SUBJECT_SICK_DATES_CHANGED = 'sick_dates_changed';
	public const SUBJECT_SICK_CANCELLED = 'sick_cancelled';
	public const SUBJECT_SICK_NOTE_PROVIDED = 'sick_note_provided';
	public const SUBJECT_SICK_STILL_OPEN = 'sick_still_open';
	public const SUBJECT_SICK_LONG = 'sick_long';
	public const SUBJECT_MISSING_REGION = 'missing_region';
	public const SUBJECT_REGION_SET = 'region_set';
	public const SUBJECT_REGION_PROPOSED = 'region_proposed';
	public const SUBJECT_REGION_DECIDED = 'region_decided';
	public const SUBJECT_CARRYOVER_EXPIRING = 'carryover_expiring';
	public const SUBJECT_MANAGER_CHANGED = 'manager_changed';
	private const OBJECT_REGION = 'absence_region';
	/** HR's notices of a region code someone changed or asked for, by that person */
	private const OBJECT_REGION_CHANGE = 'absence_region_change';
	private const OBJECT_CARRYOVER = 'absence_carryover';
	private const OBJECT_MANAGER = 'absence_manager';

	/**
	 * How much of a note survives into a Nextcloud notification. The free text is
	 * copied into every recipient's notification row and rendered on a single line
	 * there, so the notification carries a readable opening and the email, which
	 * has room for it, carries the whole thing unless the admin keeps it out of
	 * emails ({@see ConfigService::isMailQuoteTextEnabled()}).
	 */
	private const NOTE_PREVIEW_LENGTH = 200;

	public function __construct(
		private INotificationManager $notificationManager,
		private IMailer $mailer,
		private IUserManager $userManager,
		private IURLGenerator $urlGenerator,
		private IFactory $l10nFactory,
		private NoticeService $notice,
		private LoggerInterface $logger,
		private CommentMailMapper $commentMails,
		private PermissionService $permission,
		private ConfigService $config,
		private IAppManager $appManager,
		private IUserConfig $userConfig,
	) {
	}

	public function notifyNewRequest(LeaveRequest $request, string $managerUid): void {
		$this->send($managerUid, self::SUBJECT_NEW_REQUEST, $request, true, $request->getReason(), $request->getEmployeeUid(), $this->notice->warningFor($request));
	}

	/** @param string[] $hrUids */
	public function notifyEscalation(LeaveRequest $request, array $hrUids): void {
		$notice = $this->notice->warningFor($request);
		// Nobody decides their own request, so an HR member is not asked about theirs.
		$hrUids = array_diff($hrUids, [$request->getEmployeeUid()]);
		if ($hrUids === []) {
			$this->logger->warning('Absence: an escalated leave request has nobody in HR to decide it', [
				'app' => 'absence',
				'requestId' => $request->getId(),
			]);
		}
		// In-app at once; the email waits for the daily digest of everything that
		// waits for HR ({@see \OCA\Absence\BackgroundJob\EscalationDigestJob}),
		// so a team of several HR members does not get one mail each per request.
		foreach ($hrUids as $uid) {
			$this->send($uid, self::SUBJECT_ESCALATION, $request, true, $request->getReason(), $request->getEmployeeUid(), $notice, email: false);
		}
	}

	/**
	 * One email listing the requests that wait for HR, oldest first, instead of
	 * one email per escalation. Who and when only, like the notification's
	 * subject: the reasons are in the app.
	 *
	 * @param list<LeaveRequest> $requests
	 */
	public function sendEscalationDigest(string $recipientUid, array $requests): void {
		$user = $this->userManager->get($recipientUid);
		if ($requests === [] || $user === null || !$this->canReceive($recipientUid)) {
			return;
		}
		$email = $user->getEMailAddress();
		if (!$email) {
			return;
		}
		try {
			$l = $this->l10nFor($user);
			$heading = $l->n('%n leave request waits for HR', '%n leave requests wait for HR', count($requests));
			$template = $this->mailer->createEMailTemplate('absence.escalation_digest');
			$template->setSubject($heading);
			$template->addHeader();
			$template->addHeading($heading);
			foreach ($requests as $request) {
				$line = $this->displayName($l, $request->getEmployeeUid()) . ': ' . LocaleFormat::range($l, $request->getStartDate(), $request->getEndDate());
				if ($this->notice->warningFor($request) !== null) {
					$line .= ' · ' . $l->t('short notice');
				}
				$template->addBodyListItem($line);
			}
			$template->addBodyButton(
				$l->t('Open Absence'),
				$this->urlGenerator->linkToRouteAbsolute('absence.page.index') . '#/approvals',
			);
			$template->addFooter();
			$message = $this->mailer->createMessage();
			$message->setTo([$email => $user->getDisplayName()]);
			$message->useTemplate($template);
			$this->mailer->send($message);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: email failed', ['exception' => $e]);
		}
	}

	public function notifyDecision(LeaveRequest $request, bool $approved): void {
		// The decision comment is the whole substance of the message for a rejection
		// and the manager's note on an approval — read it off the request the caller
		// just wrote rather than making every call site pass it again.
		$this->send(
			$request->getEmployeeUid(),
			$approved ? self::SUBJECT_APPROVED : self::SUBJECT_REJECTED,
			$request,
			false,
			$request->getDecisionComment(),
			$request->getDecidedBy(),
		);
	}

	public function notifyReminder(LeaveRequest $request, string $managerUid): void {
		// Warn again, and by now more sharply: the reminder fires days after the
		// request arrived, so whatever notice it gave has shrunk since.
		$this->send($managerUid, self::SUBJECT_REMINDER, $request, true, $request->getReason(), $request->getEmployeeUid(), $this->notice->warningFor($request));
	}

	/** @param string[] $recipientUids */
	public function notifyWithdrawal(LeaveRequest $request, array $recipientUids): void {
		foreach ($recipientUids as $uid) {
			$this->send($uid, self::SUBJECT_WITHDRAWAL, $request, true);
		}
	}

	/**
	 * Tell the employee their withdrawal was declined. The leave stays approved.
	 * The reason lives in a comment rather than on the request (see
	 * {@see RequestService::reject()}), so the caller has to hand it over.
	 */
	public function notifyWithdrawalRejected(LeaveRequest $request, #[\SensitiveParameter] ?string $comment = null, ?string $actorUid = null): void {
		$this->send($request->getEmployeeUid(), self::SUBJECT_WITHDRAWAL_REJECTED, $request, false, $comment, $actorUid);
	}

	/**
	 * Tell the other people on a request that someone commented on it. Without
	 * this a comment only exists behind the request's Comments tab, which nobody
	 * opens unless they already know there is something to read.
	 *
	 * The notification goes out right away. The e-mail waits in a queue, so that
	 * a back-and-forth arrives as one mail per recipient once the thread is quiet
	 * ({@see \OCA\Absence\BackgroundJob\CommentMailJob}).
	 *
	 * @param string[] $recipientUids
	 */
	public function notifyComment(LeaveRequest $request, #[\SensitiveParameter] RequestComment $comment, array $recipientUids): void {
		$authorUid = $comment->getAuthorUid();
		$queued = [];
		foreach (array_unique(array_filter($recipientUids)) as $uid) {
			if ($uid === $authorUid || !$this->canReceive($uid)) {
				continue;
			}
			$this->sendNotification($uid, self::SUBJECT_COMMENT, $request, false, trim($comment->getBody()), $authorUid, null);
			$queued[] = $uid;
		}
		try {
			$this->commentMails->queue($comment, $queued);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: could not queue the comment email', ['exception' => $e]);
		}
	}

	/**
	 * Mail one recipient the comments of a request they have not been mailed yet.
	 *
	 * @param list<RequestComment> $comments oldest first
	 */
	public function sendCommentMail(LeaveRequest $request, string $recipientUid, #[\SensitiveParameter] array $comments): void {
		if ($comments === [] || !$this->canReceive($recipientUid)) {
			return;
		}
		$notes = array_map(static fn (RequestComment $comment): array => [
			'author' => $comment->getAuthorUid(),
			'text' => trim($comment->getBody()),
		], $comments);
		$this->sendEmail($recipientUid, self::SUBJECT_COMMENT, $request, $notes, null);
	}

	/**
	 * Tell the colleagues named to cover that they now do (§5.1).
	 *
	 * @param list<Replacement> $replacements
	 */
	public function notifyReplacementAssigned(LeaveRequest $request, array $replacements): void {
		foreach ($replacements as $replacement) {
			$this->send($replacement->getReplacementUid(), self::SUBJECT_REPLACEMENT_ASSIGNED, self::coveredPart($request, $replacement), false);
		}
	}

	/**
	 * Tell the colleagues who covered that the leave was cancelled and they no longer need to.
	 *
	 * @param list<Replacement> $replacements
	 */
	public function notifyReplacementCancelled(LeaveRequest $request, array $replacements): void {
		foreach ($replacements as $replacement) {
			$this->send($replacement->getReplacementUid(), self::SUBJECT_REPLACEMENT_CANCELLED, self::coveredPart($request, $replacement), false);
		}
	}

	/**
	 * The leave with the dates one replacement covers, so that each is told their
	 * own days. Never saved.
	 */
	private static function coveredPart(LeaveRequest $request, Replacement $replacement): LeaveRequest {
		$part = clone $request;
		$part->setStartDate($replacement->getFirstDay());
		$part->setEndDate($replacement->getLastDay());
		return $part;
	}

	/**
	 * Tell the line manager that HR recorded an absence for one of their reports
	 * (§5.6). Who and when only, for every leave type: that is what the team
	 * timeline shows them, and saying more for some types would give away which
	 * ones are confidential (§5.7).
	 */
	public function notifyAbsenceRecorded(LeaveRequest $request, string $managerUid): void {
		$this->send($managerUid, self::SUBJECT_ABSENCE_RECORDED, $request, false);
	}

	/**
	 * Tell the manager and HR that an employee reported their own sick leave
	 * (§5.6), with the message they left. Sick leave and its categories the
	 * manager sees in the app too, never an HR-only type.
	 *
	 * @param list<string> $recipientUids
	 */
	public function notifySickReported(LeaveRequest $request, array $recipientUids): void {
		foreach ($recipientUids as $uid) {
			$this->send($uid, self::SUBJECT_SICK_REPORTED, $request, false, $request->getReason(), $request->getEmployeeUid());
		}
	}

	/**
	 * Leave the person on open-ended sick leave one notification, there when
	 * they come back, with "I'm back" (§5.6). No email: nobody should read mail
	 * while sick.
	 */
	public function notifySickLeaveOpen(LeaveRequest $request): void {
		$this->send($request->getEmployeeUid(), self::SUBJECT_SICK_OPEN, $request, false, email: false);
	}

	/**
	 * The person is back from sick leave (§5.6): their manager and HR are told,
	 * and the notifications asking about it go.
	 *
	 * @param list<string> $recipientUids
	 */
	public function notifySickBack(LeaveRequest $request, array $recipientUids): void {
		$this->dismissSickFollowUps((int)$request->getId());
		foreach ($recipientUids as $uid) {
			$this->send($uid, self::SUBJECT_SICK_BACK, $request, false);
		}
	}

	/** Sick leave ended yesterday: the manager hears the person is expected back today (§5.6). */
	public function notifySickExpectedBack(LeaveRequest $request, string $recipientUid): void {
		$this->send($recipientUid, self::SUBJECT_SICK_EXPECTED_BACK, $request, false);
	}

	/** A day after reporting sick leave, the person is reminded of the doctor's note they have not added (§5.6). */
	public function notifySickNoteMissing(LeaveRequest $request): void {
		$this->send($request->getEmployeeUid(), self::SUBJECT_SICK_NOTE_MISSING, $request, true);
	}

	/**
	 * Sick leave changed after it was reported (§5.6): its days moved, it was
	 * cancelled, or the doctor's note came.
	 *
	 * @param self::SUBJECT_SICK_DATES_CHANGED|self::SUBJECT_SICK_CANCELLED|self::SUBJECT_SICK_NOTE_PROVIDED $subject
	 * @param list<string> $recipientUids
	 */
	public function notifySickChanged(LeaveRequest $request, string $subject, array $recipientUids): void {
		foreach ($recipientUids as $uid) {
			$this->send($uid, $subject, $request, false);
		}
	}

	/** The doctor's note is in: its reminder goes (§5.6). */
	public function dismissSickNoteMissing(int $requestId): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setObject('absence_request', (string)$requestId)
				->setSubject(self::SUBJECT_SICK_NOTE_MISSING);
			$this->notificationManager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Absence: could not dismiss notifications', ['exception' => $e]);
		}
	}

	/**
	 * Open-ended sick leave has run a while without anybody saying it goes on
	 * (§5.6): the manager and HR confirm it, or say the person is back.
	 *
	 * @param list<string> $recipientUids
	 */
	public function notifySickStillOpen(LeaveRequest $request, array $recipientUids): void {
		foreach ($recipientUids as $uid) {
			$this->send($uid, self::SUBJECT_SICK_STILL_OPEN, $request, true);
		}
	}

	/**
	 * Someone's sick leave within 12 months reached the configured weeks: HR
	 * and the manager are told (§5.6). Linked to their latest sick leave.
	 *
	 * @param list<string> $recipientUids
	 */
	public function notifyLongSickLeave(LeaveRequest $latest, array $recipientUids): void {
		foreach ($recipientUids as $uid) {
			$this->send($uid, self::SUBJECT_SICK_LONG, $latest, false);
		}
	}

	/** Takes back what asked about sick leave that has been settled: "I'm back", "still going on?" */
	public function dismissSickFollowUps(int $requestId): void {
		foreach ([self::SUBJECT_SICK_OPEN, self::SUBJECT_SICK_STILL_OPEN, self::SUBJECT_SICK_EXPECTED_BACK] as $subject) {
			try {
				$notification = $this->notificationManager->createNotification();
				$notification->setApp(ConfigService::APP_ID)
					->setObject('absence_request', (string)$requestId)
					->setSubject($subject);
				$this->notificationManager->markProcessed($notification);
			} catch (\Throwable $e) {
				$this->logger->debug('Absence: could not dismiss notifications', ['exception' => $e]);
			}
		}
	}

	/**
	 * Whether somebody can be told anything by this app: an existing, enabled
	 * account for which the app is enabled. An admin can restrict the app to
	 * some groups, for example while it is introduced team by team; everyone
	 * else must not get its notifications or emails, which lead to a page they
	 * cannot open.
	 */
	private function canReceive(string $uid): bool {
		$user = $this->userManager->get($uid);
		return $user !== null && $user->isEnabled() && $this->appManager->isEnabledForUser(ConfigService::APP_ID, $user);
	}

	/**
	 * @param ?string $note free text written by a person that the recipient would
	 *                      otherwise only find by opening the request: the
	 *                      applicant's reason, a decision comment, or a comment
	 *                      left on the request
	 * @param ?string $noteAuthorUid who wrote $note, so it can be attributed
	 * @param ?array{days:int,noticePeriod:int} $notice from {@see NoticeService::warningFor()}
	 *
	 * Only the messages that ask somebody to decide carry a $notice, and they carry
	 * the numbers rather than a finished sentence: the notification is phrased later,
	 * in whatever language the person who opens it reads.
	 *
	 * On a confidential request (§5.7) only HR gets $note and its author, as in the app.
	 */
	private function send(string $recipientUid, string $subject, LeaveRequest $request, bool $actionable, #[\SensitiveParameter] ?string $note = null, ?string $noteAuthorUid = null, ?array $notice = null, bool $email = true): void {
		if (!$this->canReceive($recipientUid)) {
			return;
		}
		if ($this->permission->isHrOnlyRequest($request) && !$this->permission->isHr($recipientUid)) {
			$note = null;
			$noteAuthorUid = null;
		}
		$note = trim((string)$note);
		$this->sendNotification($recipientUid, $subject, $request, $actionable, $note, $noteAuthorUid, $notice);
		if ($email) {
			$this->sendEmail($recipientUid, $subject, $request, $note !== '' ? [['author' => $noteAuthorUid, 'text' => $note]] : [], $notice);
		}
	}

	/** @param ?array{days:int,noticePeriod:int} $notice */
	private function sendNotification(string $recipientUid, string $subject, LeaveRequest $request, bool $actionable, #[\SensitiveParameter] string $note, ?string $noteAuthorUid, ?array $notice): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setUser($recipientUid)
				->setDateTime(new \DateTime())
				->setObject('absence_request', (string)$request->getId())
				->setSubject($subject, [
					'employee' => $request->getEmployeeUid(),
					'requestId' => (string)$request->getId(),
					'start' => $request->getStartDate(),
					'end' => $request->getEndDate(),
					'workingDays' => $request->getWorkingDays(),
					'actionable' => $actionable,
					'note' => $this->preview($note),
					'noteAuthor' => (string)$noteAuthorUid,
					'noticeDays' => $notice['days'] ?? null,
					'noticePeriod' => $notice['noticePeriod'] ?? null,
					// What the Approve button of this notification answers, see Notifier.
					'updatedAt' => $request->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
				]);
			$this->notificationManager->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: notification failed', ['exception' => $e]);
		}
	}

	/**
	 * Squeeze a note onto the single line a notification gives it: collapse the
	 * line breaks it may contain and cut it to length. The email carries the rest.
	 */
	private function preview(#[\SensitiveParameter] string $note): string {
		$note = trim((string)preg_replace('/\s+/u', ' ', $note));
		if (mb_strlen($note) <= self::NOTE_PREVIEW_LENGTH) {
			return $note;
		}
		return mb_substr($note, 0, self::NOTE_PREVIEW_LENGTH - 1) . '…';
	}

	/**
	 * @param list<array{author:?string,text:string}> $notes what people wrote, quoted in full where the admin allows it
	 * @param ?array{days:int,noticePeriod:int} $notice
	 */
	private function sendEmail(string $recipientUid, string $subject, LeaveRequest $request, #[\SensitiveParameter] array $notes, ?array $notice): void {
		$user = $this->userManager->get($recipientUid);
		if (!$user instanceof IUser) {
			return;
		}
		$email = $user->getEMailAddress();
		if (!$email) {
			return;
		}
		try {
			$l = $this->l10nFor($user);
			[$heading, $body] = $this->emailContent($l, $subject, $request, $notes, $notice !== null);

			$template = $this->mailer->createEMailTemplate('absence.' . $subject);
			$template->setSubject($heading);
			$template->addHeader();
			$template->addHeading($heading);
			$template->addBodyText($body);
			// Ahead of the note, because it bears on whether to say yes at all rather
			// than on what the employee wants.
			if ($notice !== null) {
				$template->addBodyText(NoticeService::sentence($l, $notice));
			}
			// Quote the notes verbatim under the summary, attributed. addBodyListItem
			// escapes the text and keeps its line breaks, so a comment written as
			// several lines still reads as several lines. Without quoting, the summary
			// and the button lead to the request, where the text is.
			if ($this->config->isMailQuoteTextEnabled()) {
				foreach ($notes as $note) {
					$template->addBodyListItem(
						$note['text'],
						$note['author'] !== null && $note['author'] !== ''
							? $l->t('%s wrote:', [$this->displayName($l, $note['author'])])
							: $l->t('Comment:'),
					);
				}
			}
			$template->addBodyButton(
				$l->t('Open Absence'),
				$this->urlGenerator->linkToRouteAbsolute('absence.page.index') . '#/requests/' . $request->getId(),
			);
			$template->addFooter();

			$message = $this->mailer->createMessage();
			$message->setTo([$email => $user->getDisplayName()]);
			$message->useTemplate($template);
			$this->mailer->send($message);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: email failed', ['exception' => $e]);
		}
	}

	/**
	 * @param list<array{author:?string,text:string}> $notes
	 * @return array{0:string,1:string} heading and body
	 */
	private function emailContent(IL10N $l, string $subject, LeaveRequest $request, #[\SensitiveParameter] array $notes, bool $shortNotice): array {
		$employee = $this->displayName($l, $request->getEmployeeUid());
		$noteAuthorUid = $notes[0]['author'] ?? null;
		$author = $noteAuthorUid !== null && $noteAuthorUid !== '' ? $this->displayName($l, $noteAuthorUid) : '';
		$range = LocaleFormat::range($l, $request->getStartDate(), $request->getEndDate());
		// The heading is also the mail's subject line, so a short-notice request says
		// so in the inbox — where the decider still has time to act on it.
		return match ($subject) {
			self::SUBJECT_NEW_REQUEST => [
				$shortNotice
					? $l->t('Short notice: leave request from %s', [$employee])
					: $l->t('New leave request from %s', [$employee]),
				$l->t('%1$s requested leave for %2$s. Please review it in Absence.', [$employee, $range]),
			],
			self::SUBJECT_ESCALATION => [
				$shortNotice
					? $l->t('Short notice: leave request awaiting HR: %s', [$employee])
					: $l->t('Leave request awaiting HR: %s', [$employee]),
				$l->t('A leave request from %1$s for %2$s has been escalated and needs an HR decision.', [$employee, $range]),
			],
			self::SUBJECT_APPROVED => [
				$l->t('Your leave was approved'),
				$l->t('Your leave request for %s has been approved. Enjoy your time off.', [$range]),
			],
			self::SUBJECT_REJECTED => [
				$l->t('Your leave was declined'),
				// The reason follows as the quoted note; it is required on a rejection.
				$l->t('Your leave request for %s was declined.', [$range]),
			],
			self::SUBJECT_REMINDER => [
				$shortNotice
					? $l->t('Short notice: %s is still waiting for a decision', [$employee])
					: $l->t('Reminder: leave request from %s', [$employee]),
				$l->t('%1$s is still waiting for a decision on their leave for %2$s.', [$employee, $range]),
			],
			self::SUBJECT_WITHDRAWAL => [
				$l->t('Withdrawal requested: %s', [$employee]),
				$l->t('%1$s asked to withdraw approved leave for %2$s. Please review it in Absence.', [$employee, $range]),
			],
			self::SUBJECT_WITHDRAWAL_REJECTED => [
				$l->t('Your withdrawal request was declined'),
				// The refusal reason is recorded as a comment on the request, not in
				// decision_comment (that still holds the original approval note) — it
				// is passed in as the note and quoted below, so there is no need to
				// send the employee looking for it.
				$l->t('Your request to withdraw the leave for %s was declined. The leave stays approved.', [$range]),
			],
			self::SUBJECT_REPLACEMENT_ASSIGNED => [
				$l->t('You are covering for %s', [$employee]),
				$l->t('%1$s will be on leave for %2$s and has named you as their replacement.', [$employee, $range]),
			],
			self::SUBJECT_REPLACEMENT_CANCELLED => [
				$l->t('No longer covering for %s', [$employee]),
				$l->t('%1$s\'s leave for %2$s was cancelled. You no longer need to cover.', [$employee, $range]),
			],
			self::SUBJECT_ABSENCE_RECORDED => [
				$l->t('%s is absent', [$employee]),
				$l->t('HR recorded an absence for %1$s for %2$s.', [$employee, $range]),
			],
			self::SUBJECT_SICK_REPORTED => [
				$l->t('%s reported sick leave', [$employee]),
				$l->t('%1$s reported sick leave for %2$s.', [$employee, $range]),
			],
			self::SUBJECT_SICK_BACK => [
				$l->t('%s is back', [$employee]),
				$l->t('%1$s is back from sick leave. It lasted %2$s.', [$employee, $range]),
			],
			self::SUBJECT_SICK_EXPECTED_BACK => [
				$l->t('%s is expected back today', [$employee]),
				$l->t('The sick leave of %1$s ended yesterday (%2$s). If they are still off, extend it in Absence.', [$employee, $range]),
			],
			self::SUBJECT_SICK_LONG => [
				$l->t('Long sick leave: %s', [$employee]),
				$l->t('%s has been on sick leave for more weeks within the last 12 months than the limit HR set. A return-to-work talk may be due.', [$employee]),
			],
			self::SUBJECT_SICK_DATES_CHANGED => [
				$l->t('Sick leave of %s changed', [$employee]),
				$l->t('The sick leave of %1$s now runs %2$s.', [$employee, $range]),
			],
			self::SUBJECT_SICK_CANCELLED => [
				$l->t('Sick leave of %s cancelled', [$employee]),
				$l->t('The sick leave of %1$s (%2$s) was cancelled.', [$employee, $range]),
			],
			self::SUBJECT_SICK_NOTE_PROVIDED => [
				$l->t('%s provided their doctor\'s note', [$employee]),
				$l->t('%1$s provided the doctor\'s note for their sick leave (%2$s) to HR.', [$employee, $range]),
			],
			self::SUBJECT_SICK_NOTE_MISSING => [
				$l->t('Please add your doctor\'s note'),
				$l->t('Your sick leave (%s) has no doctor\'s note yet. It is required: please add it to your sick leave in Absence.', [$range]),
			],
			self::SUBJECT_SICK_STILL_OPEN => [
				$l->t('Is %s still on sick leave?', [$employee]),
				$l->t('The sick leave of %1$s has no end date and runs since %2$s. Confirm it goes on, or say they are back, in Absence.', [$employee, LocaleFormat::date($l, $request->getStartDate())]),
			],
			self::SUBJECT_COMMENT => count($notes) > 1 ? [
				$l->t('New comments on the leave request of %s', [$employee]),
				$l->n('There is %n new comment on the leave request of %1$s for %2$s.', 'There are %n new comments on the leave request of %1$s for %2$s.', count($notes), [$employee, $range]),
			] : [
				$author !== '' ? $l->t('New comment from %s', [$author]) : $l->t('New comment on a leave request'),
				$l->t('There is a new comment on the leave request of %1$s for %2$s.', [$employee, $range]),
			],
			default => [$l->t('Absence update'), $l->t('There is an update on a leave request.')],
		};
	}

	/**
	 * The recipient's language and locale. Mails are sent from background jobs
	 * and while somebody else is signed in, whose locale is not the recipient's.
	 */
	private function l10nFor(IUser $user): IL10N {
		$locale = $this->userConfig->getValueString($user->getUID(), 'core', 'locale');
		return $this->l10nFactory->get(ConfigService::APP_ID, $this->l10nFactory->getUserLanguage($user), $locale !== '' ? $locale : null);
	}

	private function displayName(IL10N $l, string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $l->t('Deleted account');
	}

	/**
	 * Asks someone to set their holiday region code (§7.2), on HR's behalf, or
	 * to complete it when it only names their country ($code, with $example
	 * one of its regions).
	 */
	public function notifyMissingRegion(string $uid, string $code = '', ?string $example = null): void {
		if (!$this->canReceive($uid)) {
			return;
		}
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setUser($uid)
				->setDateTime(new \DateTime())
				->setObject(self::OBJECT_REGION, $uid)
				->setSubject(self::SUBJECT_MISSING_REGION, ['code' => $code, 'example' => (string)$example]);
			$this->notificationManager->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: notification failed', ['exception' => $e]);
		}
	}

	/** Someone set their missing or incomplete region code (§7.2): HR hear of it. */
	public function notifyRegionSet(string $uid, string $before, string $after): void {
		$this->notifyHrOfRegion(self::SUBJECT_REGION_SET, $uid, $before, $after);
	}

	/** Someone asks to change their region code (§7.2): HR approve or reject it. */
	public function notifyRegionProposed(string $uid, string $before, string $after): void {
		$this->notifyHrOfRegion(self::SUBJECT_REGION_PROPOSED, $uid, $before, $after);
	}

	/** HR decided the region code someone asked for (§7.2): they hear which way. */
	public function notifyRegionDecided(string $uid, string $code, bool $approved, string $actorUid): void {
		if (!$this->canReceive($uid)) {
			return;
		}
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setUser($uid)
				->setDateTime(new \DateTime())
				->setObject(self::OBJECT_REGION, $uid)
				->setSubject(self::SUBJECT_REGION_DECIDED, ['code' => $code, 'approved' => $approved, 'actor' => $actorUid]);
			$this->notificationManager->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: notification failed', ['exception' => $e]);
		}
	}

	/** Takes back HR's notices of someone's region change, once it is decided or withdrawn. */
	public function dismissRegionProposal(string $uid): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setObject(self::OBJECT_REGION_CHANGE, $uid);
			$this->notificationManager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Absence: could not dismiss notifications', ['exception' => $e]);
		}
	}

	private function notifyHrOfRegion(string $subject, string $uid, string $before, string $after): void {
		foreach ($this->permission->getHrUids() as $hrUid) {
			if ($hrUid === $uid || !$this->canReceive($hrUid)) {
				continue;
			}
			try {
				$notification = $this->notificationManager->createNotification();
				$notification->setApp(ConfigService::APP_ID)
					->setUser($hrUid)
					->setDateTime(new \DateTime())
					->setObject(self::OBJECT_REGION_CHANGE, $uid)
					->setSubject($subject, ['employee' => $uid, 'before' => $before, 'after' => $after]);
				$this->notificationManager->notify($notification);
			} catch (\Throwable $e) {
				$this->logger->warning('Absence: notification failed', ['exception' => $e]);
			}
		}
	}

	/**
	 * Removes the region code reminder once the person has set one.
	 */
	public function dismissMissingRegion(string $uid): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setUser($uid)
				->setObject(self::OBJECT_REGION, $uid);
			$this->notificationManager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Absence: could not dismiss notifications', ['exception' => $e]);
		}
	}

	/**
	 * Tells an employee how many of their carried-over days are about to expire
	 * (§6.2), by notification and by email.
	 *
	 * @param string $expiryDate 'YYYY-MM-DD'
	 */
	public function notifyCarryOverExpiring(string $uid, float $days, string $expiryDate): void {
		if (!$this->canReceive($uid)) {
			return;
		}
		$user = $this->userManager->get($uid);
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setUser($uid)
				->setDateTime(new \DateTime())
				->setObject(self::OBJECT_CARRYOVER, $expiryDate)
				->setSubject(self::SUBJECT_CARRYOVER_EXPIRING, ['days' => $days, 'date' => $expiryDate]);
			$this->notificationManager->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: notification failed', ['exception' => $e]);
		}
		if (!$user instanceof IUser) {
			return;
		}
		$email = $user->getEMailAddress();
		if (!$email) {
			return;
		}
		try {
			$l = $this->l10nFor($user);
			$heading = $l->t('Carried-over days are about to expire');
			$template = $this->mailer->createEMailTemplate('absence.' . self::SUBJECT_CARRYOVER_EXPIRING);
			$template->setSubject($heading);
			$template->addHeader();
			$template->addHeading($heading);
			$template->addBodyText(CarryOverReminderService::sentence($l, $days, $expiryDate) . ' ' . CarryOverReminderService::hint($l));
			$template->addBodyButton(
				$l->t('Open Absence'),
				$this->urlGenerator->linkToRouteAbsolute('absence.page.index') . '#/my',
			);
			$template->addFooter();

			$message = $this->mailer->createMessage();
			$message->setTo([$email => $user->getDisplayName()]);
			$message->useTemplate($template);
			$this->mailer->send($message);
		} catch (\Throwable $e) {
			$this->logger->warning('Absence: email failed', ['exception' => $e]);
		}
	}

	/**
	 * Tells the employee, their new managers and their former ones that the
	 * employee's manager changed (§2.1), and who changed it. Not HR: the change
	 * is in the person's history, where HR looks. The notification carries uids
	 * only; the names are read when it is shown. Nobody is told about their own
	 * change.
	 *
	 * @param list<string> $before
	 * @param list<string> $after
	 */
	public function notifyManagerChanged(string $employeeUid, array $before, array $after, string $actorUid): void {
		foreach (array_unique([$employeeUid, ...$after, ...$before]) as $uid) {
			if ($uid === $actorUid || !$this->canReceive($uid)) {
				continue;
			}
			try {
				$notification = $this->notificationManager->createNotification();
				$notification->setApp(ConfigService::APP_ID)
					->setUser($uid)
					->setDateTime(new \DateTime())
					->setObject(self::OBJECT_MANAGER, $employeeUid)
					->setSubject(self::SUBJECT_MANAGER_CHANGED, ['employee' => $employeeUid, 'actor' => $actorUid, 'before' => $before, 'after' => $after]);
				$this->notificationManager->notify($notification);
			} catch (\Throwable $e) {
				$this->logger->warning('Absence: notification failed', ['exception' => $e]);
			}
		}
	}

	/**
	 * Takes back the notifications about changes of an employee's manager (§2.1),
	 * once the history they point to is gone with the employee's data.
	 */
	public function dismissManagerChanges(string $employeeUid): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setObject(self::OBJECT_MANAGER, $employeeUid);
			$this->notificationManager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Absence: could not dismiss notifications', ['exception' => $e]);
		}
	}

	/**
	 * Takes back the comment notifications on a request. The notifications app
	 * picks them by request and subject, not by who wrote the comment, so this
	 * covers every comment on it; the comments themselves stay on the request.
	 */
	public function dismissComments(int $requestId): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setObject('absence_request', (string)$requestId)
				->setSubject(self::SUBJECT_COMMENT);
			$this->notificationManager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Absence: could not dismiss notifications', ['exception' => $e]);
		}
	}

	public function dismiss(LeaveRequest $request): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(ConfigService::APP_ID)
				->setObject('absence_request', (string)$request->getId());
			$this->notificationManager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Absence: could not dismiss notifications', ['exception' => $e]);
		}
	}
}
