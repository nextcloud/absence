<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Service;

use OCA\Absence\Db\CommentMailMapper;
use OCA\Absence\Db\LeaveRequest;
use OCA\Absence\Db\Replacement;
use OCA\Absence\Db\RequestComment;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\NoticeService;
use OCA\Absence\Service\NotificationService;
use OCA\Absence\Service\PermissionService;
use OCA\Absence\Tests\Unit\TraceArgumentsTrait;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The comments people leave on a request are the substance of the workflow — a
 * rejection reason, a manager's question, HR's answer. These tests pin down that
 * they actually travel out with the notification and the email instead of only
 * living behind the request's Comments tab.
 */
class NotificationServiceTest extends TestCase {
	use TraceArgumentsTrait;

	private INotificationManager&MockObject $notificationManager;
	private IMailer&MockObject $mailer;
	private IUserManager&MockObject $userManager;
	private IEMailTemplate&MockObject $template;
	private NoticeService&MockObject $notice;
	private LoggerInterface&MockObject $logger;
	private NotificationService $service;

	/** Subject parameters of every notification the service pushed. */
	private array $pushed = [];
	/** Recipient of every notification the service built. */
	private array $recipients = [];
	/** Quoted note blocks added to the email, as [text, metaInfo] pairs. */
	private array $emailNotes = [];
	/** Paragraphs added to the email body. */
	private array $emailBody = [];
	/** The email's subject line. */
	private string $emailSubject = '';
	/** Recipients whose comment email was queued. */
	private array $queued = [];
	/** Whether the request is of a confidential type (§5.7). */
	private bool $confidential = false;
	/** Links of the buttons added to the email. */
	private array $emailButtons = [];
	/** The setting that lets emails quote what people wrote. */
	private bool $quoteText = true;
	private IAppManager&MockObject $appManager;
	private IUserConfig&MockObject $userConfig;
	/** Nextcloud locales of the accounts, by uid; the others have none set. */
	private array $locales = [];

	protected function setUp(): void {
		parent::setUp();
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->mailer = $this->createMock(IMailer::class);
		$this->userManager = $this->createMock(IUserManager::class);
		// Names come from the accounts a test hands out
		$this->userManager->method('getDisplayName')->willReturnCallback(fn (string $uid): ?string => $this->userManager->get($uid)?->getDisplayName());
		// Everyone has the app but the accounts whose uid ends in `-noapp`
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('isEnabledForUser')->willReturnCallback(
			static fn (string $app, ?IUser $user): bool => $user !== null && !str_ends_with($user->getUID(), '-noapp'),
		);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example.com/apps/absence/');
		$l10nFactory = $this->createMock(IFactory::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$notification = $this->createMock(INotification::class);
		$notification->method(self::anything())->willReturnSelf();
		$notification->method('setSubject')->willReturnCallback(
			function (string $subject, array $parameters) use ($notification): INotification {
				$this->pushed[] = $parameters;
				return $notification;
			},
		);
		$notification->method('setUser')->willReturnCallback(
			function (string $uid) use ($notification): INotification {
				$this->recipients[] = $uid;
				return $notification;
			},
		);
		$this->notificationManager->method('createNotification')->willReturn($notification);

		// One translator per locale, formatting dates and numbers as that locale
		// does, so a test sees which reader's locale a mail was written in. Without
		// a locale the server falls back to the instance's, here en_US.
		$l10nFactory->method('getUserLanguage')->willReturn('en');
		$l10nFactory->method('get')->willReturnCallback(fn (string $app, ?string $lang = null, ?string $locale = null): IL10N => $this->l10n($locale ?? 'en_US'));

		$this->template = $this->createMock(IEMailTemplate::class);
		$this->template->method('setSubject')->willReturnCallback(
			function (string $subject): void {
				$this->emailSubject = $subject;
			},
		);
		$this->template->method('addBodyText')->willReturnCallback(
			function (string $text): void {
				$this->emailBody[] = $text;
			},
		);
		$this->template->method('addBodyListItem')->willReturnCallback(
			function (string $text, string $metaInfo = ''): void {
				$this->emailNotes[] = [$text, $metaInfo];
			},
		);
		$this->template->method('addBodyButton')->willReturnCallback(
			function (string $text, string $url): void {
				$this->emailButtons[] = $url;
			},
		);
		$this->mailer->method('createEMailTemplate')->willReturn($this->template);
		$this->mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));

		// Notice sufficient unless a test says otherwise. The wording itself comes from
		// the real static NoticeService::sentence(), so these tests check the message a
		// recipient actually gets rather than a stub of it.
		$this->notice = $this->createMock(NoticeService::class);

		$config = $this->createMock(ConfigService::class);
		$config->method('isMailQuoteTextEnabled')->willReturnCallback(fn (): bool => $this->quoteText);

		$commentMails = $this->createMock(CommentMailMapper::class);
		$commentMails->method('queue')->willReturnCallback(
			function (RequestComment $comment, array $recipientUids): void {
				$this->queued = [...$this->queued, ...$recipientUids];
			},
		);

		// HR are the uids starting with `hr`.
		$permission = $this->createMock(PermissionService::class);
		$permission->method('isHrOnlyRequest')->willReturnCallback(fn (): bool => $this->confidential);
		$permission->method('isHr')->willReturnCallback(static fn (string $uid): bool => str_starts_with($uid, 'hr'));

		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->userConfig->method('getValueString')->willReturnCallback(
			fn (string $uid, string $app, string $key): string => $app === 'core' && $key === 'locale' ? ($this->locales[$uid] ?? '') : '',
		);

		$this->service = new NotificationService(
			$this->notificationManager,
			$this->mailer,
			$this->userManager,
			$urlGenerator,
			$l10nFactory,
			$this->notice,
			$this->logger,
			$commentMails,
			$permission,
			$config,
			$this->appManager,
			$this->userConfig,
		);
	}

	private function l10n(string $locale): IL10N {
		$l10n = $this->createMock(IL10N::class);
		// Interpolate for real, so a mismatch between a format string and its
		// arguments shows up here rather than in a recipient's inbox.
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => $parameters === [] ? $text : vsprintf($text, (array)$parameters),
		);
		// Mirrors L10N::n: pick the form by count, substitute %n, then vsprintf the rest.
		$l10n->method('n')->willReturnCallback(
			static function (string $singular, string $plural, int $count, array $parameters = []): string {
				$text = str_replace('%n', (string)$count, $count === 1 ? $singular : $plural);
				return $parameters === [] ? $text : vsprintf($text, $parameters);
			},
		);
		$l10n->method('getLocaleCode')->willReturn($locale);
		// The medium date of the two locales the tests use
		$l10n->method('l')->willReturnCallback(
			static fn (string $type, \DateTime $date): string => $date->format($locale === 'de_DE' ? 'd.m.Y' : 'M j, Y'),
		);
		return $l10n;
	}

	/**
	 * Everyone named here exists, has mail configured and has a display name.
	 * A uid ending in `-disabled` is a disabled account, one ending in `-noapp`
	 * an account the app is not enabled for.
	 */
	private function withUsers(string ...$uids): void {
		$this->userManager->method('get')->willReturnCallback(
			function (string $uid) use ($uids): ?IUser {
				if (!in_array($uid, $uids, true)) {
					return null;
				}
				$user = $this->createMock(IUser::class);
				$user->method('getUID')->willReturn($uid);
				$user->method('isEnabled')->willReturn(!str_ends_with($uid, '-disabled'));
				$user->method('getEMailAddress')->willReturn($uid . '@example.com');
				$user->method('getDisplayName')->willReturn(ucfirst($uid));
				return $user;
			},
		);
	}

	private function request(): LeaveRequest {
		$request = new LeaveRequest();
		$request->setId(7);
		$request->setEmployeeUid('emp');
		$request->setManagerUid('boss');
		$request->setStartDate('2026-02-10');
		$request->setEndDate('2026-02-12');
		$request->setStatus(LeaveRequest::STATUS_PENDING);
		return $request;
	}

	private function comment(string $authorUid, string $body): RequestComment {
		$comment = new RequestComment();
		$comment->setId(3);
		$comment->setRequestId(7);
		$comment->setAuthorUid($authorUid);
		$comment->setBody($body);
		return $comment;
	}

	public function testACommentIsPushedToTheOthersWithItsTextAndAuthorAndMailedLater(): void {
		$this->withUsers('emp', 'boss', 'hr-disabled');

		$this->service->notifyComment($this->request(), $this->comment('boss', 'Can you move this a day later?'), ['emp', 'boss', 'hr-disabled']);

		// One notification, to the employee: the author does not need telling.
		self::assertCount(1, $this->pushed);
		self::assertSame('Can you move this a day later?', $this->pushed[0]['note']);
		self::assertSame('boss', $this->pushed[0]['noteAuthor']);
		self::assertSame([], $this->emailNotes);
		self::assertSame(['emp'], $this->queued);
	}

	public function testTheCommentMailNamesADeletedAuthorAsSuch(): void {
		$this->withUsers('emp');

		$this->service->sendCommentMail($this->request(), 'emp', [$this->comment('gone', 'Can you move this a day later?')]);

		self::assertSame('New comment from Deleted account', $this->emailSubject);
		self::assertSame([['Can you move this a day later?', 'Deleted account wrote:']], $this->emailNotes);
	}

	public function testTheCommentNotificationsOfARequestAreTakenBackFromEveryone(): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects(self::once())->method('setApp')->with('absence')->willReturnSelf();
		$notification->expects(self::once())->method('setObject')->with('absence_request', '7')->willReturnSelf();
		$notification->expects(self::once())->method('setSubject')->with(NotificationService::SUBJECT_COMMENT)->willReturnSelf();
		$notification->expects(self::never())->method('setUser');
		$manager = $this->createMock(INotificationManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->expects(self::once())->method('markProcessed')->with($notification);

		$this->serviceWith($manager)->dismissComments(7);
	}

	public function testTheManagerChangeNotificationsAboutSomeoneAreTakenBackFromEveryone(): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects(self::once())->method('setApp')->with('absence')->willReturnSelf();
		$notification->expects(self::once())->method('setObject')->with('absence_manager', 'carol')->willReturnSelf();
		$notification->expects(self::never())->method('setSubject');
		$notification->expects(self::never())->method('setUser');
		$manager = $this->createMock(INotificationManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->expects(self::once())->method('markProcessed')->with($notification);

		$this->serviceWith($manager)->dismissManagerChanges('carol');
	}

	private function serviceWith(INotificationManager $manager): NotificationService {
		return new NotificationService(
			$manager,
			$this->mailer,
			$this->userManager,
			$this->createMock(IURLGenerator::class),
			$this->createMock(IFactory::class),
			$this->notice,
			$this->createMock(LoggerInterface::class),
			$this->createMock(CommentMailMapper::class),
			$this->createMock(PermissionService::class),
			$this->createMock(ConfigService::class),
			$this->appManager,
			$this->createMock(IUserConfig::class),
		);
	}

	public function testTheCommentMailQuotesEveryCommentWithItsAuthor(): void {
		$this->withUsers('emp', 'boss', 'hr');

		$this->service->sendCommentMail($this->request(), 'emp', [
			$this->comment('boss', 'Can you move this a day later?'),
			$this->comment('hr', 'Or split it in two.'),
		]);

		self::assertSame('New comments on the leave request of Emp', $this->emailSubject);
		self::assertSame([['Can you move this a day later?', 'Boss wrote:'], ['Or split it in two.', 'Hr wrote:']], $this->emailNotes);
	}

	public function testALongCommentIsShortenedForTheNotificationButNotForTheEmail(): void {
		// A notification renders on one line; the email has room for the whole thing.
		$this->withUsers('emp', 'boss');
		$comment = $this->comment('boss', str_repeat('a', 500));

		$this->service->notifyComment($this->request(), $comment, ['emp']);
		$this->service->sendCommentMail($this->request(), 'emp', [$comment]);

		self::assertSame(str_repeat('a', 199) . '…', $this->pushed[0]['note']);
		self::assertSame(str_repeat('a', 500), $this->emailNotes[0][0]);
		self::assertSame('New comment from Boss', $this->emailSubject);
	}

	public function testAMultilineCommentIsFlattenedForTheNotificationOnly(): void {
		$this->withUsers('emp', 'boss');
		$comment = $this->comment('boss', "First line.\n\nSecond line.");

		$this->service->notifyComment($this->request(), $comment, ['emp']);
		$this->service->sendCommentMail($this->request(), 'emp', [$comment]);

		self::assertSame('First line. Second line.', $this->pushed[0]['note']);
		self::assertSame("First line.\n\nSecond line.", $this->emailNotes[0][0]);
	}

	public function testWithoutQuotingTheCommentMailCountsTheCommentsAndLinksToThem(): void {
		$this->quoteText = false;
		$this->withUsers('emp', 'boss', 'hr');

		$this->service->sendCommentMail($this->request(), 'emp', [
			$this->comment('boss', 'Can you move this a day later?'),
			$this->comment('hr', 'Or split it in two.'),
		]);

		self::assertSame('New comments on the leave request of Emp', $this->emailSubject);
		self::assertSame(['There are 2 new comments on the leave request of Emp for Feb 10, 2026 – Feb 12, 2026.'], $this->emailBody);
		self::assertSame([], $this->emailNotes);
		self::assertSame(['https://cloud.example.com/apps/absence/#/requests/7'], $this->emailButtons);
	}

	public function testWithoutQuotingASingleCommentMailSaysThereIsOne(): void {
		$this->quoteText = false;
		$this->withUsers('emp', 'boss');

		$this->service->sendCommentMail($this->request(), 'emp', [$this->comment('boss', 'Can you move this a day later?')]);

		self::assertSame('New comment from Boss', $this->emailSubject);
		self::assertSame(['There is a new comment on the leave request of Emp for Feb 10, 2026 – Feb 12, 2026.'], $this->emailBody);
		self::assertSame([], $this->emailNotes);
	}

	public function testWithoutQuotingTheNotificationKeepsItsPreview(): void {
		$this->quoteText = false;
		$this->withUsers('emp', 'boss');
		$comment = $this->comment('boss', str_repeat('a', 500));

		$this->service->notifyComment($this->request(), $comment, ['emp']);

		self::assertSame(str_repeat('a', 199) . '…', $this->pushed[0]['note']);
		self::assertSame('boss', $this->pushed[0]['noteAuthor']);
	}

	public function testADecisionNotificationRemembersTheVersionItAsksAbout(): void {
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setUpdatedAt(new \DateTime('2026-02-01T09:00:00+00:00'));

		$this->service->notifyNewRequest($request, 'boss');

		self::assertSame('2026-02-01T09:00:00+00:00', $this->pushed[0]['updatedAt']);
	}

	public function testADecisionNotificationCarriesTheWorkingDaysItAsksAbout(): void {
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setWorkingDays(3.0);

		$this->service->notifyNewRequest($request, 'boss');

		self::assertSame('2026-02-10', $this->pushed[0]['start']);
		self::assertSame('2026-02-12', $this->pushed[0]['end']);
		self::assertSame(3.0, $this->pushed[0]['workingDays']);
	}

	public function testTheApplicantsReasonTravelsWithTheNewRequestNotification(): void {
		// Without it the manager is asked to decide on a request whose stated reason
		// they can only read by opening the app.
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setReason('Family wedding abroad.');

		$this->service->notifyNewRequest($request, 'boss');

		self::assertSame('Family wedding abroad.', $this->pushed[0]['note']);
		self::assertSame('emp', $this->pushed[0]['noteAuthor']);
		self::assertSame([['Family wedding abroad.', 'Emp wrote:']], $this->emailNotes);
	}

	public function testADisabledAccountIsNeitherNotifiedNorMailed(): void {
		$this->withUsers('emp', 'boss-disabled');
		$this->mailer->expects(self::never())->method('send');

		$this->service->notifyNewRequest($this->request(), 'boss-disabled');

		self::assertSame([], $this->pushed);
	}

	public function testSomebodyWithoutTheAppIsNeitherNotifiedNorMailed(): void {
		$this->withUsers('emp', 'boss-noapp', 'robin-noapp', 'carol-noapp');
		$this->mailer->expects(self::never())->method('send');

		$this->service->notifyNewRequest($this->request(), 'boss-noapp');
		$this->service->notifyCarryOverExpiring('robin-noapp', 3.0, '2032-03-31');
		$this->service->notifyMissingRegion('carol-noapp');
		$this->service->notifyManagerChanged('carol-noapp', [], ['boss'], 'hr');

		self::assertSame([], $this->pushed);
	}

	public function testTheDecisionCommentTravelsWithTheOutcome(): void {
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setDecidedBy('boss');
		$request->setDecisionComment('Approved, but please brief Sam first.');

		$this->service->notifyDecision($request, true);

		self::assertSame('Approved, but please brief Sam first.', $this->pushed[0]['note']);
		self::assertSame('boss', $this->pushed[0]['noteAuthor']);
		self::assertSame([['Approved, but please brief Sam first.', 'Boss wrote:']], $this->emailNotes);
	}

	public function testARejectionEmailStatesTheReasonOnceOnly(): void {
		// The reason used to be pasted into the summary sentence; it is now quoted
		// below it, and quoting it twice would read as a mistake.
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setStatus(LeaveRequest::STATUS_REJECTED);
		$request->setDecidedBy('boss');
		$request->setDecisionComment('Too many people out that week.');

		$this->service->notifyDecision($request, false);

		self::assertSame(['Your leave request for Feb 10, 2026 – Feb 12, 2026 was declined.'], $this->emailBody);
		self::assertSame([['Too many people out that week.', 'Boss wrote:']], $this->emailNotes);
	}

	public function testWithoutQuotingADeclineMailKeepsItsSummaryButNotTheReason(): void {
		$this->quoteText = false;
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setStatus(LeaveRequest::STATUS_REJECTED);
		$request->setDecidedBy('boss');
		$request->setDecisionComment('Too many people out that week.');

		$this->service->notifyDecision($request, false);

		self::assertSame('Your leave was declined', $this->emailSubject);
		self::assertSame(['Your leave request for Feb 10, 2026 – Feb 12, 2026 was declined.'], $this->emailBody);
		self::assertSame([], $this->emailNotes);
		self::assertSame(['https://cloud.example.com/apps/absence/#/requests/7'], $this->emailButtons);
		self::assertSame('Too many people out that week.', $this->pushed[0]['note']);
	}

	public function testWithoutQuotingTheShortNoticeWarningStaysButTheReasonGoes(): void {
		$this->quoteText = false;
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setReason('Family wedding abroad.');
		$this->notice->method('warningFor')->willReturn(['days' => 5, 'noticePeriod' => 14]);

		$this->service->notifyNewRequest($request, 'boss');

		self::assertSame([
			'Emp requested leave for Feb 10, 2026 – Feb 12, 2026. Please review it in Absence.',
			'The leave starts in 5 days, less than the 14 days of notice expected.',
		], $this->emailBody);
		self::assertSame([], $this->emailNotes);
		self::assertSame('Family wedding abroad.', $this->pushed[0]['note']);
	}

	public function testADeclinedWithdrawalCarriesTheReasonItRecordedAsAComment(): void {
		$this->withUsers('emp', 'boss');

		$this->service->notifyWithdrawalRejected($this->request(), 'We have nobody to cover.', 'boss');

		self::assertSame('We have nobody to cover.', $this->pushed[0]['note']);
		self::assertSame([['We have nobody to cover.', 'Boss wrote:']], $this->emailNotes);
	}

	public function testAMessageWithNothingWrittenOnItQuotesNothing(): void {
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setDecidedBy('boss');
		$request->setDecisionComment(null);

		$this->service->notifyDecision($request, true);

		self::assertSame('', $this->pushed[0]['note']);
		self::assertSame([], $this->emailNotes);
	}

	public function testShortNoticeIsInTheMailSubjectAndTheNotification(): void {
		// The heading doubles as the mail's subject line, so short notice is visible in
		// the inbox — while the decider still has time to do something about it.
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setReason('Family wedding abroad.');
		$this->notice->method('warningFor')->willReturn(['days' => 5, 'noticePeriod' => 14]);

		$this->service->notifyNewRequest($request, 'boss');

		self::assertSame('Short notice: leave request from Emp', $this->emailSubject);
		self::assertContains(
			'The leave starts in 5 days, less than the 14 days of notice expected.',
			$this->emailBody,
		);
		self::assertSame(5, $this->pushed[0]['noticeDays']);
		self::assertSame(14, $this->pushed[0]['noticePeriod']);
	}

	public function testTheReasonStillTravelsAlongsideTheWarning(): void {
		// The two are separate concerns and the warning must not displace the note.
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setReason('Family wedding abroad.');
		$this->notice->method('warningFor')->willReturn(['days' => 5, 'noticePeriod' => 14]);

		$this->service->notifyNewRequest($request, 'boss');

		self::assertSame([['Family wedding abroad.', 'Emp wrote:']], $this->emailNotes);
		self::assertSame('Family wedding abroad.', $this->pushed[0]['note']);
	}

	public function testAmpleNoticeSaysNothingAboutNotice(): void {
		$this->withUsers('emp', 'boss');
		$this->notice->method('warningFor')->willReturn(null);

		$this->service->notifyNewRequest($this->request(), 'boss');

		self::assertSame('New leave request from Emp', $this->emailSubject);
		self::assertNull($this->pushed[0]['noticeDays']);
		self::assertSame(
			['Emp requested leave for Feb 10, 2026 – Feb 12, 2026. Please review it in Absence.'],
			$this->emailBody,
		);
	}

	public function testADecisionCarriesNoNoticeWarning(): void {
		// Telling the employee their leave was approved is not the moment to point out
		// how late they asked; nobody is being asked to decide anything.
		$this->withUsers('emp', 'boss');
		$this->notice->expects(self::never())->method('warningFor');
		$request = $this->request();
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setDecidedBy('boss');

		$this->service->notifyDecision($request, true);

		self::assertNull($this->pushed[0]['noticeDays']);
	}

	public function testTheReplacementIsNotToldWhyTheEmployeeIsAway(): void {
		// Cover duty does not come with a right to read the reason, which can be
		// medical. The replacement gets the dates and nothing else.
		$this->withUsers('emp', 'stand-in');
		$request = $this->request();
		$request->setReason('Surgery.');

		$this->service->notifyReplacementAssigned($request, [Replacement::covering('stand-in', $request->getStartDate(), $request->getEndDate())]);

		self::assertSame('', $this->pushed[0]['note']);
		self::assertSame([], $this->emailNotes);
	}

	public function testAnEscalationIsNotSentToThePersonItIsAbout(): void {
		// An HR member cannot decide their own request, so they are not asked to.
		// The email waits for the daily digest.
		$this->withUsers('emp', 'hr1');
		$this->mailer->expects(self::never())->method('send');

		$this->service->notifyEscalation($this->request(), ['emp', 'hr1']);

		self::assertCount(1, $this->pushed);
	}

	public function testTheLineManagerIsToldWhoIsAbsentAndWhenAndNothingElse(): void {
		// The same message for every leave type: a confidential one (§5.7) must not
		// stand out, and its type and reason must not be stored for the manager.
		$this->withUsers('emp', 'boss');
		$this->mailer->expects(self::once())->method('send');
		$request = $this->request();
		$request->setTypeId(9);
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setReason('Parental leave, second child.');

		$this->service->notifyAbsenceRecorded($request, 'boss');

		self::assertCount(1, $this->pushed);
		self::assertSame('emp', $this->pushed[0]['employee']);
		self::assertSame('2026-02-10', $this->pushed[0]['start']);
		self::assertSame('2026-02-12', $this->pushed[0]['end']);
		self::assertFalse($this->pushed[0]['actionable']);
		self::assertSame('', $this->pushed[0]['note']);
		self::assertArrayNotHasKey('typeId', $this->pushed[0]);
		$stored = json_encode($this->pushed[0], JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('Parental', $stored);

		self::assertSame('Emp is absent', $this->emailSubject);
		self::assertSame(['HR recorded an absence for Emp for Feb 10, 2026 – Feb 12, 2026.'], $this->emailBody);
		self::assertSame([], $this->emailNotes);
	}

	/**
	 * @return array<string,array{0:\Closure(NotificationService,LeaveRequest):void}>
	 */
	public static function messagesToSomeoneOutsideHr(): array {
		return [
			'approval' => [static fn (NotificationService $service, LeaveRequest $request) => $service->notifyDecision($request, true)],
			'rejection' => [static fn (NotificationService $service, LeaveRequest $request) => $service->notifyDecision($request, false)],
			'declined withdrawal' => [static fn (NotificationService $service, LeaveRequest $request) => $service->notifyWithdrawalRejected($request, 'Itest written note.', 'hr1')],
			'reminder' => [static fn (NotificationService $service, LeaveRequest $request) => $service->notifyReminder($request, 'boss')],
		];
	}

	/**
	 * The employee and the manager see the dates and the status of a confidential
	 * request (§5.7), not what was written on it or who wrote it.
	 *
	 * @param \Closure(NotificationService,LeaveRequest):void $send
	 */
	#[DataProvider('messagesToSomeoneOutsideHr')]
	public function testAConfidentialRequestReachesSomeoneOutsideHrWithoutWhatWasWritten(\Closure $send): void {
		$this->withUsers('emp', 'boss', 'hr1');
		$this->confidential = true;
		$this->mailer->expects(self::once())->method('send');
		$request = $this->request();
		$request->setReason('Itest written note.');
		$request->setDecidedBy('hr1');
		$request->setDecisionComment('Itest written note.');

		$send($this->service, $request);

		self::assertCount(1, $this->pushed);
		self::assertSame('', $this->pushed[0]['note']);
		self::assertSame('', $this->pushed[0]['noteAuthor']);
		self::assertSame([], $this->emailNotes);
		self::assertStringNotContainsString('Itest written note', json_encode([$this->pushed, $this->emailBody], JSON_THROW_ON_ERROR));
	}

	public function testHrReadWhatWasWrittenOnAConfidentialRequest(): void {
		$this->withUsers('emp', 'hr1');
		$this->confidential = true;
		$request = $this->request();
		$request->setReason('Itest written note.');

		$this->service->notifyEscalation($request, ['hr1']);

		self::assertSame('Itest written note.', $this->pushed[0]['note']);
		self::assertSame('emp', $this->pushed[0]['noteAuthor']);
	}

	public function testTheDigestListsWhoWaitsForHrAndWhenWithoutWhatWasWritten(): void {
		$this->withUsers('emp', 'hr1');
		$request = $this->request();
		$request->setReason('Itest written note.');
		$this->mailer->expects(self::once())->method('send');

		$this->service->sendEscalationDigest('hr1', [$request]);

		// Who and when, not the reason
		self::assertSame('1 leave request waits for HR', $this->emailSubject);
		self::assertSame([['Emp: Feb 10, 2026 – Feb 12, 2026', '']], $this->emailNotes);
	}

	public function testAMailThatFailsLogsATraceWithoutTheComment(): void {
		$this->keepTraceArguments();
		$this->withUsers('emp', 'boss');
		$this->mailer->method('send')->willReturnCallback(static function (): never {
			throw new \RuntimeException('Itest mail server unreachable');
		});
		$logged = null;
		$this->logger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged = $context['exception'] ?? null;
		});

		$this->service->notifyWithdrawalRejected($this->request(), 'Itest private refusal', 'boss');

		self::assertInstanceOf(\RuntimeException::class, $logged);
		$arguments = $this->traceArguments($logged);
		self::assertContains('emp', $arguments);
		self::assertSame([], array_filter($arguments, static fn ($value): bool => is_string($value) && str_contains($value, 'Itest private')));
	}

	public function testCarryOverReminderGoesOutAsNotificationAndEmail(): void {
		$this->withUsers('robin');
		$this->mailer->expects(self::once())->method('send');

		$this->service->notifyCarryOverExpiring('robin', 3.0, '2032-03-31');

		self::assertSame([['days' => 3.0, 'date' => '2032-03-31']], $this->pushed);
		self::assertSame('Carried-over days are about to expire', $this->emailSubject);
		self::assertStringStartsWith('3 carried-over days expire on ', $this->emailBody[0]);
	}

	public function testCarryOverDaysAndDateAreMailedInTheRecipientsLocale(): void {
		$this->withUsers('robin');
		$this->locales = ['robin' => 'de_DE'];

		$this->service->notifyCarryOverExpiring('robin', 2.5, '2032-03-31');

		self::assertSame(['2,5 carried-over days expire on 31.03.2032. Leave that starts on or before that date uses them up first.'], $this->emailBody);
	}

	public function testARequestMailGivesTheDatesInTheRecipientsLocaleNotTheEmployees(): void {
		// The mail goes out while the employee is signed in, in their locale
		$this->withUsers('emp', 'boss');
		$this->locales = ['emp' => 'en_US', 'boss' => 'de_DE'];

		$this->service->notifyNewRequest($this->request(), 'boss');

		self::assertSame(['Emp requested leave for 10.02.2026 – 12.02.2026. Please review it in Absence.'], $this->emailBody);
	}

	public function testTheDigestGivesTheDatesInTheRecipientsLocale(): void {
		$this->withUsers('emp', 'hr1');
		$this->locales = ['hr1' => 'de_DE'];

		$this->service->sendEscalationDigest('hr1', [$this->request()]);

		self::assertSame([['Emp: 10.02.2026 – 12.02.2026', '']], $this->emailNotes);
	}

	public function testAOneDayLeaveIsMailedAsThatDayAndCalmly(): void {
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setEndDate('2026-02-10');
		$request->setStatus(LeaveRequest::STATUS_APPROVED);
		$request->setDecidedBy('boss');

		$this->service->notifyDecision($request, true);

		self::assertSame('Your leave was approved', $this->emailSubject);
		self::assertSame(['Your leave request for Feb 10, 2026 has been approved. Enjoy your time off.'], $this->emailBody);
	}

	public function testOpenEndedSickLeaveIsMailedAsRunningSinceItsFirstDay(): void {
		$this->withUsers('emp', 'boss');
		$request = $this->request();
		$request->setOpenEnded(true);

		$this->service->notifySickStillOpen($request, ['boss']);

		self::assertSame(['The sick leave of Emp has no end date and runs since Feb 10, 2026. Confirm it goes on, or say they are back, in Absence.'], $this->emailBody);
	}

	public function testCarryOverReminderSkipsADisabledAccount(): void {
		$this->withUsers('robin-disabled');
		$this->mailer->expects(self::never())->method('send');

		$this->service->notifyCarryOverExpiring('robin-disabled', 3.0, '2032-03-31');

		self::assertSame([], $this->pushed);
	}

	public function testCarryOverReminderSendsNoEmailForAnAccountThatIsGone(): void {
		$this->withUsers();
		$this->mailer->expects(self::never())->method('send');

		$this->service->notifyCarryOverExpiring('robin', 3.0, '2032-03-31');
	}

	public function testAManagerChangeIsToldToTheEmployeeAndTheirManagersButNotToWhoeverMadeIt(): void {
		$this->withUsers('emp', 'boss', 'carol', 'dave-disabled', 'hr2');
		$this->mailer->expects(self::never())->method('send');

		$this->service->notifyManagerChanged('emp', ['boss', 'hr2'], ['carol', 'dave-disabled'], 'hr2');

		self::assertSame(['emp', 'carol', 'boss'], $this->recipients);
		self::assertSame(['employee' => 'emp', 'actor' => 'hr2', 'before' => ['boss', 'hr2'], 'after' => ['carol', 'dave-disabled']], $this->pushed[0]);
	}
}
