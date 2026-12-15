<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit\Notification;

use OCA\Absence\Notification\Notifier;
use OCA\Absence\Service\ConfigService;
use OCA\Absence\Service\NotificationService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a recipient actually reads in the notification area. The subject line is the
 * only part guaranteed to be seen, so these pin down what lands there.
 */
class NotifierTest extends TestCase {
	private Notifier $notifier;
	private string $locale = 'en';
	private string $parsedSubject = '';
	private string $parsedMessage = '';
	private string $link = '';
	/** @var list<array{label:string,link:string,verb:string,primary:bool}> */
	private array $actions = [];

	protected function setUp(): void {
		parent::setUp();
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => $parameters === [] ? $text : vsprintf($text, (array)$parameters),
		);
		$l->method('n')->willReturnCallback(
			static function (string $singular, string $plural, int $count, array $parameters = []): string {
				$text = str_replace('%n', (string)$count, $count === 1 ? $singular : $plural);
				return $parameters === [] ? $text : vsprintf($text, $parameters);
			},
		);
		// Dates stay recognisable without depending on the locale data of the machine.
		$l->method('l')->willReturnCallback(
			static fn (string $type, \DateTime $date): string => $date->format('Y-m-d'),
		);
		$l->method('getLocaleCode')->willReturnCallback(fn (): string => $this->locale);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l);

		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(
			function (string $uid): ?IUser {
				if ($uid === '' || $uid === 'gone') {
					return null;
				}
				$user = $this->createMock(IUser::class);
				$user->method('getDisplayName')->willReturn(ucfirst($uid));
				return $user;
			},
		);

		// Routing is what the buttons are: a mislabelled one is cosmetic, a
		// mis-routed one silently approves nothing (or the wrong thing).
		$urlGenerator = $this->createMock(IURLGenerator::class);
		// As the real one: an API route is an OCS route, which linkToRouteAbsolute()
		// does not find and answers with the bare server URL
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route): string => $route === 'absence.page.index' ? 'https://cloud.example/apps/absence/' : 'https://cloud.example/',
		);
		$urlGenerator->method('linkToOCSRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $args = []): string => match ($route) {
				'absence.request.approve' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/requests/' . $args['id'] . '/approve'
					. (count($args) > 1 ? '?' . http_build_query(array_diff_key($args, ['id' => 0])) : ''),
				'absence.sick.confirm' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/requests/' . $args['id'] . '/confirm',
				'absence.profile.approveRegion' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/profiles/' . $args['uid'] . '/region/approve',
				'absence.profile.rejectRegion' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/profiles/' . $args['uid'] . '/region/reject',
				default => 'https://cloud.example/ocs/v2.php/' . $route,
			},
		);

		$this->notifier = new Notifier($l10nFactory, $urlGenerator, $userManager);
		$this->actions = [];
	}

	/** @param array<string,mixed> $parameters */
	private function prepare(string $subject, array $parameters, string $recipient = 'someone'): void {
		// Tests that prepare more than one notification assert on the last of them.
		$this->actions = [];
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn(ConfigService::APP_ID);
		$notification->method('getUser')->willReturn($recipient);
		$notification->method('setIcon')->willReturnSelf();
		$notification->method('setLink')->willReturnCallback(
			function (string $link) use ($notification): INotification {
				$this->link = $link;
				return $notification;
			},
		);
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn($parameters);
		$notification->method('getObjectId')->willReturn('7');
		// Each action is built with a fluent chain, so every setter returns it; the
		// ones that carry meaning are recorded as they are called.
		$notification->method('createAction')->willReturnCallback(
			function (): IAction {
				$slot = count($this->actions);
				$this->actions[] = ['label' => '', 'link' => '', 'verb' => '', 'primary' => false];
				$action = $this->createMock(IAction::class);
				$action->method(self::anything())->willReturnSelf();
				$action->method('setParsedLabel')->willReturnCallback(
					function (string $label) use ($action, $slot): IAction {
						$this->actions[$slot]['label'] = $label;
						return $action;
					},
				);
				$action->method('setLink')->willReturnCallback(
					function (string $link, string $verb) use ($action, $slot): IAction {
						$this->actions[$slot]['link'] = $link;
						$this->actions[$slot]['verb'] = $verb;
						return $action;
					},
				);
				$action->method('setPrimary')->willReturnCallback(
					function (bool $primary) use ($action, $slot): IAction {
						$this->actions[$slot]['primary'] = $primary;
						return $action;
					},
				);
				return $action;
			},
		);
		$notification->method('setParsedSubject')->willReturnCallback(
			function (string $text) use ($notification): INotification {
				$this->parsedSubject = $text;
				return $notification;
			},
		);
		$notification->method('setParsedMessage')->willReturnCallback(
			function (string $text) use ($notification): INotification {
				$this->parsedMessage = $text;
				return $notification;
			},
		);

		$this->notifier->prepare($notification, 'en');
	}

	public function testCarryOverReminderSaysHowManyDaysAndWhen(): void {
		$this->prepare(NotificationService::SUBJECT_CARRYOVER_EXPIRING, ['days' => 2.5, 'date' => '2032-03-31']);
		self::assertSame('2.5 carried-over days expire on 2032-03-31.', $this->parsedSubject);
		self::assertSame('Leave that starts on or before that date uses them up first.', $this->parsedMessage);
		self::assertSame('https://cloud.example/apps/absence/#/my', $this->link);
		self::assertSame([], $this->actions);

		$this->prepare(NotificationService::SUBJECT_CARRYOVER_EXPIRING, ['days' => 1, 'date' => '2032-03-31']);
		self::assertSame('1 carried-over day expires on 2032-03-31.', $this->parsedSubject);
	}

	public function testTheRegionReminderOpensTheProfile(): void {
		$this->prepare(NotificationService::SUBJECT_MISSING_REGION, []);
		self::assertSame('Please set your public holiday region code', $this->parsedSubject);
		self::assertSame('HR asks you to set it on your profile: it decides which public holidays are days off for you.', $this->parsedMessage);
		self::assertSame('https://cloud.example/apps/absence/#/profile', $this->link);

		$this->prepare(NotificationService::SUBJECT_MISSING_REGION, ['code' => 'DE', 'example' => 'DE-BY']);
		self::assertSame('Please complete your public holiday region code', $this->parsedSubject);
		self::assertSame('HR asks you to add your region on your profile: DE has regional public holidays, so a code like DE-BY decides which days are off for you.', $this->parsedMessage);
		self::assertSame([], $this->actions);
	}

	public function testShortNoticeSaysSoInTheSubjectLine(): void {
		// The subject is the one line that is always read, and a manager scanning the
		// notification area has to be able to tell this one apart from the rest.
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, [
			'employee' => 'emp',
			'requestId' => '7',
			'noticeDays' => 5,
			'noticePeriod' => 14,
		]);

		self::assertSame('Short notice: leave request from Emp', $this->parsedSubject);
		self::assertSame('The leave starts in 5 days, less than the 14 days of notice expected.', $this->parsedMessage);
	}

	public function testAmpleNoticeReadsAsAnOrdinaryRequest(): void {
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, [
			'employee' => 'emp',
			'requestId' => '7',
			'noticeDays' => null,
			'noticePeriod' => null,
		]);

		self::assertSame('New leave request from Emp', $this->parsedSubject);
		self::assertSame('Review it in Absence.', $this->parsedMessage);
	}

	public function testTheWarningLeadsAndTheReasonFollows(): void {
		// Both matter and neither may swallow the other: the warning bears on the
		// answer, the reason on the ask.
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, [
			'employee' => 'emp',
			'requestId' => '7',
			'note' => 'Family wedding abroad.',
			'noteAuthor' => 'emp',
			'noticeDays' => 1,
			'noticePeriod' => 14,
		]);

		self::assertSame(
			'The leave starts in 1 day, less than the 14 days of notice expected. Family wedding abroad.',
			$this->parsedMessage,
		);
	}

	public function testANotificationStoredBeforeThisFeatureStillParses(): void {
		// Rows already in the database carry none of the new parameters, and a notifier
		// that threw on them would break every pending notification on upgrade.
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, ['employee' => 'emp']);

		self::assertSame('New leave request from Emp', $this->parsedSubject);
		self::assertSame('Review it in Absence.', $this->parsedMessage);
	}

	public function testTheEscalationAndReminderCarryTheWarningToo(): void {
		// HR hears about a request through the escalation, and the reminder fires days
		// later still — by which point the notice given is shorter, not longer.
		$this->prepare(NotificationService::SUBJECT_ESCALATION, [
			'employee' => 'emp', 'noticeDays' => 2, 'noticePeriod' => 14,
		]);
		self::assertSame('Short notice: leave request from Emp needs HR', $this->parsedSubject);

		$this->prepare(NotificationService::SUBJECT_REMINDER, [
			'employee' => 'emp', 'noticeDays' => 0, 'noticePeriod' => 14,
		]);
		self::assertSame('Short notice: Emp is still waiting for a decision', $this->parsedSubject);
		self::assertSame('The leave starts today, with none of the 14 days of notice expected.', $this->parsedMessage);
	}

	/** @return array<string, array{string}> */
	public static function decidingSubjects(): array {
		return [
			'new request' => [NotificationService::SUBJECT_NEW_REQUEST],
			'escalation' => [NotificationService::SUBJECT_ESCALATION],
			'reminder' => [NotificationService::SUBJECT_REMINDER],
			'withdrawal' => [NotificationService::SUBJECT_WITHDRAWAL],
		];
	}

	/**
	 * Approve sits right next to the text, so the text has to say what it approves:
	 * two weeks in August are not two weeks in January.
	 */
	#[DataProvider('decidingSubjects')]
	public function testADecisionNamesTheDatesAndDaysItAnswers(string $subject): void {
		$this->prepare($subject, [
			'employee' => 'emp',
			'requestId' => '7',
			'start' => '2027-01-11',
			'end' => '2027-01-22',
			'workingDays' => 10.0,
			'updatedAt' => '2026-12-01T09:00:00+00:00',
		]);

		self::assertSame('2027-01-11 – 2027-01-22 · 10 days', $this->parsedMessage);
		self::assertTrue($this->actions[0]['primary']);
	}

	public function testOneDayIsNamedOnce(): void {
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, [
			'employee' => 'emp', 'start' => '2027-01-11', 'end' => '2027-01-11', 'workingDays' => 1,
		]);

		self::assertSame('2027-01-11 · 1 day', $this->parsedMessage);
	}

	public function testTheDatesLeadTheWarningAndTheReason(): void {
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, [
			'employee' => 'emp',
			'start' => '2027-01-11',
			'end' => '2027-01-22',
			'workingDays' => 10.0,
			'note' => 'Family wedding abroad.',
			'noteAuthor' => 'emp',
			'noticeDays' => 1,
			'noticePeriod' => 14,
		]);

		self::assertSame(
			'2027-01-11 – 2027-01-22 · 10 days · The leave starts in 1 day, less than the 14 days of notice expected. Family wedding abroad.',
			$this->parsedMessage,
		);
	}

	public function testAHalfDayIsWrittenTheWayTheReaderWritesNumbers(): void {
		$this->locale = 'de_DE';
		$this->prepare(NotificationService::SUBJECT_REMINDER, [
			'employee' => 'emp', 'start' => '2027-01-11', 'end' => '2027-01-12', 'workingDays' => 1.5,
		]);

		self::assertSame('2027-01-11 – 2027-01-12 · 1,5 days', $this->parsedMessage);
	}

	public function testANotificationStoredWithoutTheDaysStillNamesTheDates(): void {
		$this->prepare(NotificationService::SUBJECT_ESCALATION, [
			'employee' => 'emp', 'start' => '2027-01-11', 'end' => '2027-01-22',
		]);

		self::assertSame('2027-01-11 – 2027-01-22', $this->parsedMessage);
	}

	public function testAnOutcomeKeepsItsOwnMessage(): void {
		// Nothing is decided on these, and they say what happened in their own words.
		$this->prepare(NotificationService::SUBJECT_APPROVED, [
			'employee' => 'emp', 'start' => '2027-01-11', 'end' => '2027-01-22', 'workingDays' => 10.0,
		]);

		self::assertSame('Enjoy your time off!', $this->parsedMessage);
	}

	public function testTheApproveButtonAnswersTheVersionTheNotificationWasSentFor(): void {
		// An edit after this notification makes the click a 409 instead of a yes to
		// dates the manager never saw.
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, ['employee' => 'emp', 'requestId' => '7', 'updatedAt' => '2026-02-01T09:00:00+00:00']);

		self::assertSame(
			'https://cloud.example/ocs/v2.php/apps/absence/api/v1/requests/7/approve?updatedAt=2026-02-01T09%3A00%3A00%2B00%3A00',
			$this->actions[0]['link'],
		);
	}

	public function testApprovingIsOneClickAndDoesNotOpenTheApp(): void {
		// The whole point: the common answer costs a click, not a page load. If this
		// ever became a WEB link the feature would still look right and do nothing.
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, ['employee' => 'emp', 'requestId' => '7', 'updatedAt' => '2026-02-01T09:00:00+00:00']);

		self::assertSame(
			['Approve', 'Decline', 'Review'],
			array_column($this->actions, 'label'),
		);
		self::assertSame([
			'label' => 'Approve',
			'link' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/requests/7/approve?updatedAt=2026-02-01T09%3A00%3A00%2B00%3A00',
			'verb' => 'POST',
			'primary' => true,
		], $this->actions[0]);
	}

	public function testANotificationWithoutTheVersionOffersNoApproveButton(): void {
		// Approving needs the version the decider saw, and older notifications
		// were stored without it: they open the request instead.
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, ['employee' => 'emp', 'requestId' => '7']);

		self::assertSame(['Decline', 'Review'], array_column($this->actions, 'label'));
	}

	public function testDecliningOpensTheReasonFormRatherThanDecidingOutright(): void {
		// A reason is mandatory (§5.2), so "Decline" may not be a verdict — it is a
		// deep link that lands in the form with the box open.
		$this->prepare(NotificationService::SUBJECT_NEW_REQUEST, ['employee' => 'emp', 'requestId' => '7', 'updatedAt' => '2026-02-01T09:00:00+00:00']);

		self::assertSame('WEB', $this->actions[1]['verb']);
		self::assertSame('https://cloud.example/apps/absence/#/requests/7?decide=decline', $this->actions[1]['link']);
		self::assertFalse($this->actions[1]['primary']);
	}

	public function testTheOverdueReminderCarriesTheSameButtons(): void {
		// The reminder fires precisely because nobody has decided yet, so it is the
		// notification where a one-click answer is worth the most.
		$this->prepare(NotificationService::SUBJECT_REMINDER, ['employee' => 'emp', 'requestId' => '7', 'updatedAt' => '2026-02-01T09:00:00+00:00']);

		self::assertSame(['Approve', 'Decline', 'Review'], array_column($this->actions, 'label'));
	}

	public function testAWithdrawalAsksTheOppositeQuestion(): void {
		// Here "approve" cancels the leave and "decline" keeps it — labelling both
		// the usual way round would have managers clicking the opposite of what they mean.
		$this->prepare(NotificationService::SUBJECT_WITHDRAWAL, ['employee' => 'emp', 'requestId' => '7', 'updatedAt' => '2026-02-01T09:00:00+00:00']);

		self::assertSame(['Approve withdrawal', 'Keep leave', 'Review'], array_column($this->actions, 'label'));
	}

	public function testAnEmployeeGetsNoDecisionButtonsOnTheirOwnOutcome(): void {
		// Nothing is owed on these, and an Approve button on "your leave was
		// approved" would point at an endpoint the recipient may not even call.
		$this->prepare(NotificationService::SUBJECT_APPROVED, ['employee' => 'emp', 'requestId' => '7']);
		self::assertSame([], $this->actions);

		$this->prepare(NotificationService::SUBJECT_COMMENT, ['employee' => 'emp', 'requestId' => '7']);
		self::assertSame([], $this->actions);
	}

	public function testAnApprovalReadsCalmly(): void {
		$this->prepare(NotificationService::SUBJECT_APPROVED, ['employee' => 'emp', 'requestId' => '7']);
		self::assertSame('Enjoy your time off.', $this->parsedMessage);
	}

	public function testADeletedAccountIsNamedAsSuchNotByItsUid(): void {
		$this->prepare(NotificationService::SUBJECT_COMMENT, ['employee' => 'emp', 'requestId' => '7', 'noteAuthor' => 'gone']);
		self::assertSame('Deleted account commented on a leave request', $this->parsedSubject);

		$this->prepare(NotificationService::SUBJECT_WITHDRAWAL, ['employee' => 'gone', 'requestId' => '7']);
		self::assertSame('Deleted account asked to withdraw approved leave', $this->parsedSubject);
	}

	public function testAnAbsenceRecordedByHrSaysWhoAndWhenOnly(): void {
		// Everything the service stores for it, see NotificationServiceTest: there is
		// no type or reason to print, whatever the leave type.
		$this->prepare(NotificationService::SUBJECT_ABSENCE_RECORDED, [
			'employee' => 'emp',
			'requestId' => '7',
			'start' => '2026-02-10',
			'end' => '2026-02-12',
			'actionable' => false,
			'note' => '',
			'noteAuthor' => '',
		]);

		self::assertSame('Emp is absent from 2026-02-10 to 2026-02-12', $this->parsedSubject);
		self::assertSame('HR recorded this absence.', $this->parsedMessage);
		self::assertSame([], $this->actions);
	}

	public function testAOneDayAbsenceRecordedByHrNamesTheDayOnce(): void {
		$this->prepare(NotificationService::SUBJECT_ABSENCE_RECORDED, [
			'employee' => 'emp',
			'requestId' => '7',
			'start' => '2026-02-10',
			'end' => '2026-02-10',
		]);

		self::assertSame('Emp is absent on 2026-02-10', $this->parsedSubject);
	}

	public function testTheEmployeeReadsThatTheirManagerChangedAndWhoChangedIt(): void {
		$this->prepare(NotificationService::SUBJECT_MANAGER_CHANGED, [
			'employee' => 'emp',
			'actor' => 'carol',
			'before' => ['boss'],
			'after' => ['carol'],
		], 'emp');

		self::assertSame('Your manager was changed', $this->parsedSubject);
		self::assertSame('Carol changed it from Boss to Carol.', $this->parsedMessage);
		self::assertSame('https://cloud.example/apps/absence/#/profile', $this->link);
		self::assertSame([], $this->actions);
	}

	public function testHrReadsWhoseManagerChangedAndOpensTheirProfile(): void {
		$this->prepare(NotificationService::SUBJECT_MANAGER_CHANGED, [
			'employee' => 'emp',
			'actor' => 'admin',
			'before' => [],
			'after' => ['carol', 'boss'],
		], 'hr1');

		self::assertSame('The manager of Emp was changed', $this->parsedSubject);
		self::assertSame('Admin changed it from nobody to Carol, Boss.', $this->parsedMessage);
		self::assertSame('https://cloud.example/apps/absence/#/profile/emp', $this->link);
	}

	public function testTheNewManagerReadsThatTheEmployeeNowReportsToThem(): void {
		$this->prepare(NotificationService::SUBJECT_MANAGER_CHANGED, [
			'employee' => 'emp',
			'actor' => 'admin',
			'before' => ['boss'],
			'after' => ['carol'],
		], 'carol');

		self::assertSame('Emp now reports to you', $this->parsedSubject);
		self::assertSame('https://cloud.example/apps/absence/#/profile/emp', $this->link);
	}

	public function testTheFormerManagerReadsThatTheEmployeeNoLongerReportsToThemAndOpensTheirTeam(): void {
		$this->prepare(NotificationService::SUBJECT_MANAGER_CHANGED, [
			'employee' => 'emp',
			'actor' => 'admin',
			'before' => ['boss'],
			'after' => ['carol'],
		], 'boss');

		self::assertSame('Emp no longer reports to you', $this->parsedSubject);
		self::assertSame('https://cloud.example/apps/absence/#/team', $this->link);
	}

	public function testHrApproveOrRejectARegionChangeFromTheNotification(): void {
		$this->prepare(NotificationService::SUBJECT_REGION_PROPOSED, ['employee' => 'emp', 'before' => 'DE-BY', 'after' => 'DE-BE'], 'hr');

		self::assertSame('Emp asks to change their public holiday region to DE-BE', $this->parsedSubject);
		self::assertSame([
			['label' => 'Approve', 'link' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/profiles/emp/region/approve', 'verb' => 'POST', 'primary' => true],
			['label' => 'Reject', 'link' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/profiles/emp/region/reject', 'verb' => 'POST', 'primary' => false],
		], $this->actions);
	}

	public function testARegionSetWhereNoneWasOnlyInformsHr(): void {
		$this->prepare(NotificationService::SUBJECT_REGION_SET, ['employee' => 'emp', 'before' => '', 'after' => 'DE-BE'], 'hr');

		self::assertSame(['Emp set their public holiday region to DE-BE', [], 'https://cloud.example/apps/absence/#/profile/emp'], [$this->parsedSubject, $this->actions, $this->link]);
	}

	public function testThePersonReadsWhatHrDecided(): void {
		$this->prepare(NotificationService::SUBJECT_REGION_DECIDED, ['code' => 'DE-BE', 'approved' => false, 'actor' => 'hr'], 'emp');

		self::assertSame(['Your public holiday region stays as it was', 'Hr did not approve DE-BE. Ask HR if it should change.'], [$this->parsedSubject, $this->parsedMessage]);
	}

	public function testStillOnSickLeaveIsConfirmedInPlace(): void {
		$this->prepare(NotificationService::SUBJECT_SICK_STILL_OPEN, ['employee' => 'emp', 'requestId' => '7', 'startDate' => '2026-12-01', 'endDate' => '2026-12-10'], 'boss');

		self::assertSame(
			['label' => 'Still on sick leave', 'link' => 'https://cloud.example/ocs/v2.php/apps/absence/api/v1/requests/7/confirm', 'verb' => 'POST', 'primary' => true],
			$this->actions[0],
		);
	}
}
