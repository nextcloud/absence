<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## 1.0.0-rc.5 – 2026-12-21

### Added
* feat(contract): keep working patterns following on from the start date by @skjnldsv in [#470](https://github.com/nextcloud/absence/pull/470)
* feat(profile): vacation changes in the profile history, and a timeline per year by @skjnldsv in [#471](https://github.com/nextcloud/absence/pull/471)
* feat(navigation): big Record absence and Employees buttons for HR by @skjnldsv in [#472](https://github.com/nextcloud/absence/pull/472)
* feat(employees): one Save for the whole employee editor by @skjnldsv in [#473](https://github.com/nextcloud/absence/pull/473)
* feat(employees): show the outcome of an adjustment and let HR revert one by @skjnldsv in [#474](https://github.com/nextcloud/absence/pull/474)
* feat(profile): let managers adjust their reports' days by @skjnldsv in [#475](https://github.com/nextcloud/absence/pull/475)
* feat(profile): show next year's estimated vacation days and carry-over by @skjnldsv in [#476](https://github.com/nextcloud/absence/pull/476)
* feat(profile): calmer timeline with one sentence per event and HR filters by @skjnldsv in [#479](https://github.com/nextcloud/absence/pull/479)

### Changed
* feat(ui): fill the active navigation icons by @AndyScherzinger in [#464](https://github.com/nextcloud/absence/pull/464)
* feat(ui): use the Material Symbols download icon by @AndyScherzinger in [#465](https://github.com/nextcloud/absence/pull/465)
* fix(ui): material design icons instead of emojis by @skjnldsv in [#480](https://github.com/nextcloud/absence/pull/480)

### Fixed
* fix: skip disabled accounts in batch changes, close the sidebar on another profile by @skjnldsv in [#469](https://github.com/nextcloud/absence/pull/469)
* fix(ui): give the status chip's emoji room at the start by @skjnldsv in [#478](https://github.com/nextcloud/absence/pull/478)
* fix(sick-leave): keep the dialog in place when picking a tile by @skjnldsv in [#487](https://github.com/nextcloud/absence/pull/487)

### Other
* Bump sass from 1.108.2 to 1.109.0
* Bump semver from 7.8.5 to 7.8.6
* Bump vimeo/psalm from 7.25.1 to 7.32.0
* Bump vite from 8.4.1 to 8.4.2
* Bump vue-tsc from 3.3.14 to 3.4.1
* Bump webdav from 5.11.0 to 5.12.0
* Update nextcloud/ocp

## 1.0.0-rc.4 – 2026-12-17

### Added
* feat: show the balance of both years for leave over New Year by @skjnldsv in [#451](https://github.com/nextcloud/absence/pull/451)
* feat(hr): batch changes for many employees at once by @skjnldsv in [#455](https://github.com/nextcloud/absence/pull/455)

### Fixed
* fix(api): keep the contract end out of the availability by @karlitschek in [#415](https://github.com/nextcloud/absence/pull/415)
* fix(sick): let longer sick leave take its days from vacation by @karlitschek in [#417](https://github.com/nextcloud/absence/pull/417)
* fix(sick): give vacation days back in the status they had when sick leave is cancelled by @karlitschek in [#423](https://github.com/nextcloud/absence/pull/423)
* fix: write dates in the reader's locale in activity, mails and history by @skjnldsv in [#449](https://github.com/nextcloud/absence/pull/449)
* fix: show leave in the months it is taken in the monthly charts by @skjnldsv in [#450](https://github.com/nextcloud/absence/pull/450)
* fix: call the month with the most leave "most days off" by @skjnldsv in [#452](https://github.com/nextcloud/absence/pull/452)
* fix: check the working days against the dates when editing and reviewing by @skjnldsv in [#453](https://github.com/nextcloud/absence/pull/453)
* fix: leave the working days out of rows that take nothing from the balance by @skjnldsv in [#454](https://github.com/nextcloud/absence/pull/454)

### Other
* refactor: declare routes as controller attributes by @skjnldsv in [#456](https://github.com/nextcloud/absence/pull/456)
* refactor: drop the deprecated user config and CSV calls by @skjnldsv in [#457](https://github.com/nextcloud/absence/pull/457)
* build: add rector with the Nextcloud rules by @skjnldsv in [#458](https://github.com/nextcloud/absence/pull/458)
* refactor: describe the migrations with attributes by @skjnldsv in [#459](https://github.com/nextcloud/absence/pull/459)

## 1.0.0-rc.3 – 2026-12-15

> [!IMPORTANT]
> Notifications no longer approve or decline: they open the request, and the
> decision is made with the balance, coverage and comments in view. While a
> manager is on leave, a request only goes to HR when they are not back in time
> to decide it. Approved leave is locked for the employee once it is over.

### Added
* feat: show how leave over New Year shares its days between the two years by @skjnldsv in [#441](https://github.com/nextcloud/absence/pull/441)
* feat: send a request to HR only when the manager on leave can't decide it in time by @skjnldsv in [#445](https://github.com/nextcloud/absence/pull/445)

### Fixed
* fix(settings): keep a full base when the default changes, take pro rata as an adjustment by @skjnldsv in [#413](https://github.com/nextcloud/absence/pull/413)
* fix(approvals): move on to the next request after a decision by @karlitschek in [#418](https://github.com/nextcloud/absence/pull/418)
* fix(notifications): name the dates and days a decision is about by @karlitschek in [#420](https://github.com/nextcloud/absence/pull/420)
* fix(attachments): take only PDF and common pictures, typed by content by @karlitschek in [#421](https://github.com/nextcloud/absence/pull/421)
* fix(requests): route an edit of approved leave to HR while the manager is away by @karlitschek in [#425](https://github.com/nextcloud/absence/pull/425)
* fix(requests): cancel a pending edit along with the leave HR cancels by @karlitschek in [#426](https://github.com/nextcloud/absence/pull/426)
* fix(timeline): open absence details from a pill on touch and keyboard by @karlitschek in [#427](https://github.com/nextcloud/absence/pull/427)
* fix(requests): ask before cancelling or withdrawing one's own leave by @karlitschek in [#430](https://github.com/nextcloud/absence/pull/430)
* fix(calendar): start weeks on the user's first day of the week by @karlitschek in [#431](https://github.com/nextcloud/absence/pull/431)
* fix(settings): pick the carry-over expiry from a month and a day by @karlitschek in [#432](https://github.com/nextcloud/absence/pull/432)
* fix(coverage): count the team a lead leads, not the other leads by @skjnldsv in [#433](https://github.com/nextcloud/absence/pull/433)
* fix(my-leave): count the leave charts like the balance, in whole working days by @skjnldsv in [#435](https://github.com/nextcloud/absence/pull/435)
* fix(carry-over): follow changes to last year in what it carried in by @skjnldsv in [#436](https://github.com/nextcloud/absence/pull/436)
* fix: lock approved leave for the employee once it is over by @skjnldsv in [#439](https://github.com/nextcloud/absence/pull/439)
* fix: a year without vacation days keeps its leave over New Year by @skjnldsv in [#440](https://github.com/nextcloud/absence/pull/440)
* fix: say "Requested today" like the rest of the app by @skjnldsv in [#442](https://github.com/nextcloud/absence/pull/442)
* fix: use one set of words for the vacation balance by @skjnldsv in [#444](https://github.com/nextcloud/absence/pull/444)
* fix(ui): say decline, approval, requested and with HR everywhere by @skjnldsv in [#446](https://github.com/nextcloud/absence/pull/446)
* fix(notifications): open the request instead of deciding it from the notification by @skjnldsv in [#447](https://github.com/nextcloud/absence/pull/447)

### Other
* test: accept the status going away entirely once a leave ends by @skjnldsv in [#443](https://github.com/nextcloud/absence/pull/443)

## 1.0.0-rc.2 – 2026-12-14

> [!IMPORTANT]
> Base days are the yearly default every following year starts with. In the
> employee editor, the pro rata of a joiner now goes in as an adjustment with a
> note, so the next year starts from the full base again.

### Changed
* fix(wording): drop "my" from the region field, exclamation marks and "Confirm" buttons by @skjnldsv in [#410](https://github.com/nextcloud/absence/pull/410)

### Fixed
* fix(entitlements): keep the base as the yearly default, take pro rata as an adjustment by @skjnldsv in [#412](https://github.com/nextcloud/absence/pull/412)
* fix(navigation): show Approvals in the manager and HR sections by @skjnldsv in [#409](https://github.com/nextcloud/absence/pull/409)

### Other
* docs: retake the screenshots for 1.0.0-rc.1, add the sick leave, approvals and HR views by @skjnldsv in [#408](https://github.com/nextcloud/absence/pull/408)

## 1.0.0-rc.1 – 2026-12-13

> [!IMPORTANT]
> Every employee now has a stored vacation row for the running year, written by
> the daily job, and HR is warned in the navigation about employees missing a
> contract, a region or vacation days. Changing the default vacation days asks
> first whether only new employees get it or everyone, scaled to their contract,
> from this year or the next. Exports say who entered, approved, declined or
> cancelled a request.

### Added
* feat(employees): flag people without vacation days for the year by @skjnldsv in [#394](https://github.com/nextcloud/absence/pull/394)
* feat(navigation): warn HR about employees with missing data by @skjnldsv in [#395](https://github.com/nextcloud/absence/pull/395)
* feat(entitlements): store this year's vacation days for everyone who works it by @skjnldsv in [#404](https://github.com/nextcloud/absence/pull/404)
* feat(links): open a linked request over the profile of its person by @skjnldsv in [#390](https://github.com/nextcloud/absence/pull/390)
* feat(export): say who entered a request and who approved it by @skjnldsv in [#391](https://github.com/nextcloud/absence/pull/391)
* feat(export): say who declined or cancelled a request by @skjnldsv in [#392](https://github.com/nextcloud/absence/pull/392)

### Changed
* feat(settings): ask who gets a new default before saving it by @skjnldsv in [#406](https://github.com/nextcloud/absence/pull/406)
* chore: nc-vue 9.15, NcChip status chips and grid spacing by @skjnldsv in [#403](https://github.com/nextcloud/absence/pull/403)
* fix(style): current radius tokens, no hard-coded shadows, RTL arrows, outlined icons by @skjnldsv in [#402](https://github.com/nextcloud/absence/pull/402)

### Fixed
* fix(sick): only alert on long sick leave while it goes on by @skjnldsv in [#386](https://github.com/nextcloud/absence/pull/386)
* fix(sick): HR correcting past sick leave tells nobody by @skjnldsv in [#387](https://github.com/nextcloud/absence/pull/387)
* fix(sick): a missed day no longer skips the "still sick?" question by @skjnldsv in [#388](https://github.com/nextcloud/absence/pull/388)
* fix(history): show the current year on the default, hide years outside the contract by @skjnldsv in [#389](https://github.com/nextcloud/absence/pull/389)
* fix(employees-json): store the years the list sets, export what is stored by @skjnldsv in [#393](https://github.com/nextcloud/absence/pull/393)
* fix(navigation): label the navigation, group its lists under their headings by @skjnldsv in [#398](https://github.com/nextcloud/absence/pull/398)
* fix(a11y): use NcSelectUsers for the user pickers and label every select by @skjnldsv in [#399](https://github.com/nextcloud/absence/pull/399)
* fix(a11y): use the nc-vue form components the way they're meant by @skjnldsv in [#401](https://github.com/nextcloud/absence/pull/401)

### Other
* test(upgrade): drop the upgrade-from-older-versions check by @skjnldsv in [#385](https://github.com/nextcloud/absence/pull/385)
* refactor(dialogs): use NcDialog for the form and info dialogs by @skjnldsv in [#400](https://github.com/nextcloud/absence/pull/400)
* Bump @nextcloud/vite-config from 3.0.0-beta.1 to 3.0.0-beta.2
* Bump @nextcloud/vue from 9.14.0 to 9.15.0

## 1.0.0-beta.13 – 2026-12-10

> [!IMPORTANT]
> Employees can report their own sick leave once HR turns on "Employees can
> report their own sick leave" (off by default): an "I'm sick" button, sick
> leave with no end date, a doctor's note reminder and the manager and HR told
> of every change. People still set a missing region code themselves, but
> changing a complete one now waits for HR. Admin audit log entries carry an
> operation id on Nextcloud 36 and CSV exports and attachment downloads are
> logged too.

### Added
* feat(sick): let employees report their own sick leave by @skjnldsv in [#338](https://github.com/nextcloud/absence/pull/338)
* feat(sick): an "I'm sick" button and dialog to report sick leave by @skjnldsv in [#341](https://github.com/nextcloud/absence/pull/341)
* feat(sick): open-ended sick leave, back at work and the manager's follow-ups by @skjnldsv in [#342](https://github.com/nextcloud/absence/pull/342)
* feat(sick): managers record the sick leave of their reports by @skjnldsv in [#343](https://github.com/nextcloud/absence/pull/343)
* feat(sick): sick leave takes its days back from vacation by @skjnldsv in [#344](https://github.com/nextcloud/absence/pull/344)
* feat(sick): tell HR and the manager about long sick leave by @skjnldsv in [#345](https://github.com/nextcloud/absence/pull/345)
* feat(sick): who is off sick today, for HR and managers by @skjnldsv in [#346](https://github.com/nextcloud/absence/pull/346)
* feat(sick): ask when the doctor's note comes, remind of it, tell the manager it was provided by @skjnldsv in [#375](https://github.com/nextcloud/absence/pull/375)
* feat(sick): tell the manager and HR of every change to sick leave by @skjnldsv in [#376](https://github.com/nextcloud/absence/pull/376)
* feat(types): a description HR writes for each leave type by @skjnldsv in [#340](https://github.com/nextcloud/absence/pull/340)
* feat: a compensatory day off leave type by @skjnldsv in [#358](https://github.com/nextcloud/absence/pull/358)
* feat: let HR set someone's region code from the employee list by @skjnldsv in [#350](https://github.com/nextcloud/absence/pull/350)
* feat: suggest a holiday region from the locale and time zone by @skjnldsv in [#351](https://github.com/nextcloud/absence/pull/351)
* feat: a list of their team's absences for managers by @skjnldsv in [#353](https://github.com/nextcloud/absence/pull/353)
* feat(statistics): show everybody with vacation still to take by @skjnldsv in [#349](https://github.com/nextcloud/absence/pull/349)
* feat: adjustments with a note in the employees JSON by @skjnldsv in [#360](https://github.com/nextcloud/absence/pull/360)
* feat: names link to the profile where the viewer may open it by @skjnldsv in [#362](https://github.com/nextcloud/absence/pull/362)
* feat: export leave by month, people, type and status by @skjnldsv in [#363](https://github.com/nextcloud/absence/pull/363)
* feat: filter Who's off and the statistics by group, manager and region by @skjnldsv in [#364](https://github.com/nextcloud/absence/pull/364)
* feat: record an absence from someone's profile by @skjnldsv in [#365](https://github.com/nextcloud/absence/pull/365)
* feat: vacation by year on the profile by @skjnldsv in [#366](https://github.com/nextcloud/absence/pull/366)
* feat(replacements): a list of replacements who take over from one another by @skjnldsv in [#369](https://github.com/nextcloud/absence/pull/369)
* feat(replacements): show who covers in the calendars by @skjnldsv in [#370](https://github.com/nextcloud/absence/pull/370)
* feat(audit): log CSV exports and attachment downloads by @AndyScherzinger in [#383](https://github.com/nextcloud/absence/pull/383)

### Changed
* feat(region): a change of a complete region code waits for HR by @skjnldsv in [#379](https://github.com/nextcloud/absence/pull/379)
* feat(sick): show the categories of sick leave to the person and their manager by @skjnldsv in [#339](https://github.com/nextcloud/absence/pull/339)
* feat(sick): say the work prohibition is for pregnancy, approved or rejected by by @skjnldsv in [#374](https://github.com/nextcloud/absence/pull/374)
* feat(sick): the doctor's note choice as two big tiles by @skjnldsv in [#381](https://github.com/nextcloud/absence/pull/381)
* feat: one employee editor for the list and the profile by @skjnldsv in [#352](https://github.com/nextcloud/absence/pull/352)
* feat: leave over New Year takes the rest from the next year by @skjnldsv in [#356](https://github.com/nextcloud/absence/pull/356)
* feat(audit): add operation ids to admin audit log entries by @AndyScherzinger in [#382](https://github.com/nextcloud/absence/pull/382)

### Fixed
* fix(notifications): one-click buttons post to the API again by @skjnldsv in [#380](https://github.com/nextcloud/absence/pull/380)
* fix(sick): "I'm back" only on sick leave with no end date by @skjnldsv in [#378](https://github.com/nextcloud/absence/pull/378)
* fix(employees): leave disabled accounts out everywhere but HR's employees list by @skjnldsv in [#348](https://github.com/nextcloud/absence/pull/348)
* fix: show an overdrawn balance in red, not in the type's colour by @skjnldsv in [#354](https://github.com/nextcloud/absence/pull/354)
* fix: say working days where a request's day count is shown by @skjnldsv in [#355](https://github.com/nextcloud/absence/pull/355)
* fix: share leave over a month end between its months in the trends by @skjnldsv in [#357](https://github.com/nextcloud/absence/pull/357)
* fix: the leave import asks for the note a type requires by @skjnldsv in [#359](https://github.com/nextcloud/absence/pull/359)
* fix: leave out the years without vacation days in the vacation history by @skjnldsv in [#372](https://github.com/nextcloud/absence/pull/372)
* fix: accept vacation days of any past year in the employees JSON by @skjnldsv in [#373](https://github.com/nextcloud/absence/pull/373)

### Other
* test: list the vacation history route in the access matrix by @skjnldsv in [#368](https://github.com/nextcloud/absence/pull/368)

## 1.0.0-beta.12 – 2026-12-07

> [!IMPORTANT]
> Colleagues and other apps now only see "Vacation", "Sick" or "Absent" for
> somebody's leave; the person, their manager and HR still see the real type.
> The admin setting that revealed every leave type is replaced by "Colleagues
> may see sick leave", and the seeded "Annual leave" type is renamed "Vacation"
> unless HR renamed it already.

### Added
* feat(team): list the whole team on the timeline by @skjnldsv in [#330](https://github.com/nextcloud/absence/pull/330)
* feat(employees): filter people with missing contract data by @skjnldsv in [#335](https://github.com/nextcloud/absence/pull/335)

### Changed
* feat(visibility): colleagues see "Vacation", "Sick" or "Absent" by @skjnldsv in [#331](https://github.com/nextcloud/absence/pull/331)

### Fixed
* fix(contract): no stray padding before the change date, weekdays on one line by @skjnldsv in [#336](https://github.com/nextcloud/absence/pull/336)
* fix(team): centre the icon of a one-day leave by @skjnldsv in [#337](https://github.com/nextcloud/absence/pull/337)

### Other
* refactor: clean up dead code and duplication, audit the tests by @skjnldsv in [#332](https://github.com/nextcloud/absence/pull/332)
* Fix npm audit

## 1.0.0-beta.11 – 2026-12-04

> [!IMPORTANT]
> The status and out-of-office sync is safer for what people set themselves:
> working hours they set are only reduced to their contract days, the
> out-of-office is written the day before a leave starts, not at approval, and
> it no longer says "Sick".

### Fixed
* fix(calendar): a darker default colour for the team calendar by @skjnldsv in [#327](https://github.com/nextcloud/absence/pull/327)
* fix(presence): make the status and out-of-office sync safe for what people set themselves by @skjnldsv in [#328](https://github.com/nextcloud/absence/pull/328)

## 1.0.0-beta.10 – 2026-12-04

> [!IMPORTANT]
> Approved leave now sets people's user status and their out-of-office in
> Settings > Availability, with the replacement from the request, and their
> contract's working days go into their working hours. A status or out-of-office
> they set themselves is kept. Admins can switch this off on the Settings page.

### Added
* feat(types): family leave as a second parent of confidential types by @skjnldsv in [#320](https://github.com/nextcloud/absence/pull/320)
* feat(profile): month calendar of the person's absences by @skjnldsv in [#321](https://github.com/nextcloud/absence/pull/321)
* feat(carryover): let HR override the carry-over rule per employee by @skjnldsv in [#322](https://github.com/nextcloud/absence/pull/322)
* feat(status): show approved leave in the user status and out-of-office by @skjnldsv in [#323](https://github.com/nextcloud/absence/pull/323)

### Changed
* feat(employees): keep disabled accounts under their own filter by @skjnldsv in [#324](https://github.com/nextcloud/absence/pull/324)

### Fixed
* fix(l10n): always say public holiday by @skjnldsv in [#318](https://github.com/nextcloud/absence/pull/318)
* fix(hr): stop showing the current balance on every absence by @skjnldsv in [#319](https://github.com/nextcloud/absence/pull/319)
* fix(calendar): call the personal calendar "My absences" by @skjnldsv in [#325](https://github.com/nextcloud/absence/pull/325)

## 1.0.0-beta.9 – 2026-12-04

> [!IMPORTANT]
> The Absence API for other apps is now what 1.0.0 keeps: `getAvailability()`,
> `getWorkingTimeShares()`, `getWorkingDaysSettings()` and `getPublicHolidays()`.
> `getAbsencesForUsers()`, `getAbsencesForEveryone()` and `getContracts()` are gone.
> The working time percentage only goes to the apps chosen in Settings > Other apps.

### Added
* feat(api): describe the requests with OpenAPI by @skjnldsv in [#304](https://github.com/nextcloud/absence/pull/304)
* feat(api): describe the people endpoints with OpenAPI by @skjnldsv in [#305](https://github.com/nextcloud/absence/pull/305)
* feat(api): describe the setup endpoints with OpenAPI by @skjnldsv in [#306](https://github.com/nextcloud/absence/pull/306)
* feat(api): describe the HR data endpoints with OpenAPI by @skjnldsv in [#307](https://github.com/nextcloud/absence/pull/307)
* feat(api): share the working time percentage with the apps HR allows by @skjnldsv in [#308](https://github.com/nextcloud/absence/pull/308)
* feat(calendar): show the weekdays people do not work in the team calendar by @skjnldsv in [#311](https://github.com/nextcloud/absence/pull/311)

### Changed
* chore(api)!: drop getContracts() by @skjnldsv in [#310](https://github.com/nextcloud/absence/pull/310)
* chore(api)!: drop getAbsencesForUsers() and getAbsencesForEveryone() by @skjnldsv in [#312](https://github.com/nextcloud/absence/pull/312)

### Fixed
* fix(audit): write audit lines only once the change is saved by @skjnldsv in [#313](https://github.com/nextcloud/absence/pull/313)
* fix(employees): refuse a JSON apply when the data changed since the review by @skjnldsv in [#314](https://github.com/nextcloud/absence/pull/314)
* fix(config): never store an empty holiday region by @skjnldsv in [#316](https://github.com/nextcloud/absence/pull/316)

### Other
* Bump cross-spawn from 7.0.6 to 7.1.2
* Bump dompurify from 3.4.17 to 3.5.1
* Bump fast-xml-parser from 5.12.0 to 5.12.1
* Bump php-cs-fixer/shim from 3.95.32 to 3.95.33
* Bump typescript-eslint from 8.73.0 to 8.74.0
* Bump vimeo/psalm from 7.12.0 to 7.25.1
* Bump vite from 8.3.8 to 8.4.1
* Bump vitest from 5.1.1 to 5.1.2
* Bump vue from 3.5.46 to 3.5.47
* Bump vue-router from 5.5.1 to 5.6.1

## 1.0.0-beta.8 – 2026-12-03

> [!IMPORTANT]
> The personal "Absence" calendar 1.0.12 left in people's accounts is gone after
> the upgrade, also where they had created events in it themselves: those events
> move to their default calendar. Other apps using the Absence API should switch
> to `getAvailability()`: the methods returning absences and contracts are
> deprecated and go before 1.0.0.

### Added
* feat(api): other apps ask whether someone works on a day by @skjnldsv in [#297](https://github.com/nextcloud/absence/pull/297)
* feat(api): describe the API with OpenAPI, starting with the session by @skjnldsv in [#298](https://github.com/nextcloud/absence/pull/298)

### Fixed
* fix(calendar): move people's own events out of the 1.0.12 calendar by @skjnldsv in [#296](https://github.com/nextcloud/absence/pull/296)

## 1.0.0-beta.7 – 2026-12-03

> [!IMPORTANT]
> Fewer notifications and emails. Nobody the app is not enabled for hears from
> it any more. HR gets one email a day listing what waits for them instead of
> one per escalated request, withdrawals and manager changes go to the managers
> rather than the whole HR team, and leave HR enters for days already over is
> recorded without notifying anyone.

### Added
* feat(profile): link HR to the person's leave by @skjnldsv in [#288](https://github.com/nextcloud/absence/pull/288)
* feat(notifications): one daily email of what waits for HR by @skjnldsv in [#294](https://github.com/nextcloud/absence/pull/294)

### Changed
* fix(notifications): a withdrawal goes to the manager first by @skjnldsv in [#291](https://github.com/nextcloud/absence/pull/291)
* fix(notifications): tell the managers about a manager change, not HR by @skjnldsv in [#292](https://github.com/nextcloud/absence/pull/292)
* fix(notifications): comments reach the HR members who took the request up by @skjnldsv in [#293](https://github.com/nextcloud/absence/pull/293)

### Fixed
* fix(requests): HR entering past leave records it, pinging nobody by @skjnldsv in [#289](https://github.com/nextcloud/absence/pull/289)
* fix(notifications): only tell people who have the app by @skjnldsv in [#290](https://github.com/nextcloud/absence/pull/290)

## 1.0.0-beta.6 – 2026-11-26

> [!IMPORTANT]
> Disabled accounts now count as people who left. HR still sees them on the
> Employees page, marked, and keeps their records and exports, but they are left
> out of Insights, the reports, coverage, the pickers, the team calendar, the
> reminders and the year rollover.

### Added
* feat(profile): pick the holiday region from a list by @skjnldsv in [#277](https://github.com/nextcloud/absence/pull/277)
* feat(profile): show what one's vacation days are made of by @skjnldsv in [#279](https://github.com/nextcloud/absence/pull/279)
* feat(employees): show 200 people before "Load more" by @skjnldsv in [#283](https://github.com/nextcloud/absence/pull/283)

### Changed
* fix(employees): treat disabled accounts as people who left by @skjnldsv in [#280](https://github.com/nextcloud/absence/pull/280)

### Fixed
* fix(ui): same status chips, centred in the request rows by @skjnldsv in [#278](https://github.com/nextcloud/absence/pull/278)
* fix(holidays): open on one's own region for HR too by @skjnldsv in [#281](https://github.com/nextcloud/absence/pull/281)
* fix(employees): room around the warning chips in the list by @skjnldsv in [#282](https://github.com/nextcloud/absence/pull/282)

## 1.0.0-beta.5 – 2026-11-26

> [!IMPORTANT]
> Upgrading from 1.0.12 deletes the personal "Absence" calendars that version
> wrote leave into. The built-in calendar shows the same leave and follows every
> change. Events people added to that calendar themselves are kept.

### Fixed
* fix(migration): remove the personal calendars 1.0.12 stored by @skjnldsv in [#275](https://github.com/nextcloud/absence/pull/275)

## 1.0.0-beta.4 – 2026-11-20

### Changed
* feat(insights): list the most sick days instead of the Bradford Factor by @skjnldsv in [#268](https://github.com/nextcloud/absence/pull/268)

### Fixed
* fix(notifications): no error on a carry-over reminder to a deleted account by @skjnldsv in [#269](https://github.com/nextcloud/absence/pull/269)

### Other
* ci: sync workflow templates by @skjnldsv in [#271](https://github.com/nextcloud/absence/pull/271)
* Bump php-cs-fixer/shim from 3.95.17 to 3.95.32
* Bump phpunit/phpunit from 11.5.56 to 11.5.58
* Bump sass from 1.108.1 to 1.108.2
* Bump vimeo/psalm from 7.0.2 to 7.12.0
* Bump vitest from 5.1.0 to 5.1.1
* Bump vue from 3.5.45 to 3.5.46
* Bump vue-router from 5.4.0 to 5.5.1

## 1.0.0-beta.3 – 2026-11-19

> [!IMPORTANT]
> Attachments are now encrypted with the instance secret. A background job
> encrypts the existing ones after the upgrade. Changing `secret` in
> `config.php` makes them unreadable.
>
> The shared team calendar is deleted on upgrade. Each employee and HR member
> now gets their own read-only "Team absences" calendar instead, as long as
> the team calendar is on.
>
> Other apps reading absences through the integration API only get the leave
> type when the visibility setting shows it, and no longer get the
> `confidential` flag.

### Added
* feat(notifications): setting to leave the text out of emails by @skjnldsv in [#257](https://github.com/nextcloud/absence/pull/257)
* feat(retention): delete old leave and former employees after set years by @skjnldsv in [#260](https://github.com/nextcloud/absence/pull/260)
* feat(gdpr): add Absence data to the personal data export by @skjnldsv in [#261](https://github.com/nextcloud/absence/pull/261)

### Changed
* fix(calendar): serve the team calendar in each viewer's calendar home by @skjnldsv in [#252](https://github.com/nextcloud/absence/pull/252)
* fix(calendar): delete the stored team calendar by @skjnldsv in [#253](https://github.com/nextcloud/absence/pull/253)
* fix(privacy): drop two note columns that no screen reads by @skjnldsv in [#255](https://github.com/nextcloud/absence/pull/255)
* fix(api)!: name leave types to other apps only under reveal by @skjnldsv in [#256](https://github.com/nextcloud/absence/pull/256)
* feat(calendar): use #ff6f59 as the default calendar colour by @skjnldsv in [#266](https://github.com/nextcloud/absence/pull/266)

### Fixed
* fix(ui): no scrollbar on the Settings entry of the navigation by @skjnldsv in [#244](https://github.com/nextcloud/absence/pull/244)
* fix(privacy): answer away only for leave in force by @skjnldsv in [#245](https://github.com/nextcloud/absence/pull/245)
* fix(attachments): 404 for attachments you may not see by @skjnldsv in [#246](https://github.com/nextcloud/absence/pull/246)
* fix(privacy): keep confidential content out of messages and history by @skjnldsv in [#247](https://github.com/nextcloud/absence/pull/247)
* fix(logging): mark free-text parameters sensitive by @skjnldsv in [#248](https://github.com/nextcloud/absence/pull/248)
* fix(gdpr): retry and complete the purge of deleted accounts by @skjnldsv in [#249](https://github.com/nextcloud/absence/pull/249)
* fix(coverage): count the employee's current team by @skjnldsv in [#250](https://github.com/nextcloud/absence/pull/250)
* fix(privacy): small logging and browser storage cleanups by @skjnldsv in [#251](https://github.com/nextcloud/absence/pull/251)
* fix(privacy): keep the free text of the request history for HR by @skjnldsv in [#254](https://github.com/nextcloud/absence/pull/254)
* fix(privacy): record every change of an employee's manager by @skjnldsv in [#258](https://github.com/nextcloud/absence/pull/258)
* fix(attachments): encrypt the stored files by @skjnldsv in [#259](https://github.com/nextcloud/absence/pull/259)
* fix(settings): leave-type switch also works with the team calendar off by @skjnldsv in [#263](https://github.com/nextcloud/absence/pull/263)
* fix(gdpr): take back manager-change notifications with the person's data by @skjnldsv in [#264](https://github.com/nextcloud/absence/pull/264)

### Other
* docs: retake the screenshots for 1.0.0-beta.2 by @skjnldsv in [#243](https://github.com/nextcloud/absence/pull/243)
* docs: privacy notes for admins and works councils by @skjnldsv in [#265](https://github.com/nextcloud/absence/pull/265)

## 1.0.0-beta.2 – 2026-11-17

> [!IMPORTANT]
> Leave is now taken and granted in full days only. Half days stored by an
> earlier version keep their value.
>
> Upgrading from 1.0.12 keeps every request, entitlement, comment and
> attachment. The working days each person set for themselves become a
> contract that starts on January 1 of the current year.

### Added
* feat(approvals): show what a decision needs on each queued request by @skjnldsv in [#210](https://github.com/nextcloud/absence/pull/210)
* feat(notifications): batch the comment e-mails by @skjnldsv in [#217](https://github.com/nextcloud/absence/pull/217)
* feat(replacement): offer teammates first and warn when they are away by @skjnldsv in [#220](https://github.com/nextcloud/absence/pull/220)
* feat(settings): links to the sections of the settings page by @skjnldsv in [#232](https://github.com/nextcloud/absence/pull/232)
* feat(team): show the employee's own manager in the Team view by @skjnldsv in [#233](https://github.com/nextcloud/absence/pull/233)

### Changed
* fix: take leave and set entitlements in full days only by @skjnldsv in [#219](https://github.com/nextcloud/absence/pull/219)
* fix(config): no HR group until an admin chooses one by @skjnldsv in [#222](https://github.com/nextcloud/absence/pull/222)
* fix(entitlements): nobody changes their own entitlement by @skjnldsv in [#223](https://github.com/nextcloud/absence/pull/223)

### Fixed
* fix(request): let the browser check the request form by @skjnldsv in [#193](https://github.com/nextcloud/absence/pull/193)
* fix(l10n): no em dashes in the app's strings by @skjnldsv in [#194](https://github.com/nextcloud/absence/pull/194)
* fix(settings): admins no longer see the HR group as locked by @skjnldsv in [#195](https://github.com/nextcloud/absence/pull/195)
* fix(permissions): keep the app closed outside the employees group on the server by @skjnldsv in [#200](https://github.com/nextcloud/absence/pull/200)
* fix(requests): keep confidential history and comments with HR by @skjnldsv in [#201](https://github.com/nextcloud/absence/pull/201)
* fix(requests): store and compare user ids in the account's own spelling by @skjnldsv in [#202](https://github.com/nextcloud/absence/pull/202)
* fix(profile): answer unknown accounts like forbidden ones and keep confidential leave off the profile by @skjnldsv in [#203](https://github.com/nextcloud/absence/pull/203)
* fix(settings): refuse links, numbers and expiry days that do not hold by @skjnldsv in [#204](https://github.com/nextcloud/absence/pull/204)
* fix(requests): keep an HR member's own leave with a second person by @skjnldsv in [#205](https://github.com/nextcloud/absence/pull/205)
* fix(requests): require the reason and refuse HR edits of closed requests by @skjnldsv in [#206](https://github.com/nextcloud/absence/pull/206)
* fix(attachments): cap the stored attachments of one employee at 200 MB by @skjnldsv in [#207](https://github.com/nextcloud/absence/pull/207)
* fix(rollover): leave carry-over imported with occ alone by @skjnldsv in [#208](https://github.com/nextcloud/absence/pull/208)
* fix(requests): keep the leave type and remove the replacement on edit by @skjnldsv in [#209](https://github.com/nextcloud/absence/pull/209)
* fix(ui): make list rows, page headers and page widths consistent by @skjnldsv in [#211](https://github.com/nextcloud/absence/pull/211)
* fix(ui): explain a refused profile, an empty sick chart and comment times by @skjnldsv in [#212](https://github.com/nextcloud/absence/pull/212)
* fix(l10n): stop stripping and escaping names that Vue renders as text by @skjnldsv in [#213](https://github.com/nextcloud/absence/pull/213)
* fix(timeline): show the whole month and label withheld leave by @skjnldsv in [#214](https://github.com/nextcloud/absence/pull/214)
* fix(balance): show one available figure everywhere by @skjnldsv in [#215](https://github.com/nextcloud/absence/pull/215)
* fix(charts): readable labels, one tile style and Material icons on HR pages by @skjnldsv in [#216](https://github.com/nextcloud/absence/pull/216)
* fix(request-dialog): reorder fields and keep the buttons in view by @skjnldsv in [#218](https://github.com/nextcloud/absence/pull/218)
* fix(balance): no default entitlement or carry-over outside the contract by @skjnldsv in [#221](https://github.com/nextcloud/absence/pull/221)
* fix(requests): require updatedAt to approve or reject by @skjnldsv in [#224](https://github.com/nextcloud/absence/pull/224)
* fix(requests): keep a leave type disabled since on an employee's edit by @skjnldsv in [#225](https://github.com/nextcloud/absence/pull/225)
* fix(ui): line up the figures of the year summary by @skjnldsv in [#226](https://github.com/nextcloud/absence/pull/226)
* fix(ui): one type scale for the whole app by @skjnldsv in [#227](https://github.com/nextcloud/absence/pull/227)
* fix(holidays): show employees their own holidays by @skjnldsv in [#228](https://github.com/nextcloud/absence/pull/228)
* fix(profile): a shorter own profile by @skjnldsv in [#229](https://github.com/nextcloud/absence/pull/229)
* fix(hr): employees list flags only real gaps by @skjnldsv in [#230](https://github.com/nextcloud/absence/pull/230)
* fix(hr): clearer Bradford bars, team names and durations on Insights by @skjnldsv in [#231](https://github.com/nextcloud/absence/pull/231)
* fix(ui): request rows wrap on narrow screens by @skjnldsv in [#234](https://github.com/nextcloud/absence/pull/234)
* fix(ui): regular weight for the values in the request panel by @skjnldsv in [#235](https://github.com/nextcloud/absence/pull/235)
* fix(api): refuse invalid dates and years on read endpoints by @skjnldsv in [#236](https://github.com/nextcloud/absence/pull/236)
* fix(requests): answer unknown and hidden requests alike by @skjnldsv in [#237](https://github.com/nextcloud/absence/pull/237)
* fix(export): quote every CSV field and neutralise formulas by @skjnldsv in [#238](https://github.com/nextcloud/absence/pull/238)
* fix(hr): no entitlement editor on HR's own row by @skjnldsv in [#239](https://github.com/nextcloud/absence/pull/239)
* fix(employees): JSON export follows the contract years by @skjnldsv in [#240](https://github.com/nextcloud/absence/pull/240)
* fix(migration): keep data entered on 1.0.12 through the upgrade by @skjnldsv in [#241](https://github.com/nextcloud/absence/pull/241)

### Other
* chore: stop committing the compiled assets by @skjnldsv in [#196](https://github.com/nextcloud/absence/pull/196)
* ci(dependabot): ignore TypeScript 7 until the tooling supports it by @skjnldsv in [#197](https://github.com/nextcloud/absence/pull/197)
* Bump sass from 1.106.1 to 1.108.1
* Bump vimeo/psalm from 6.20.3 to 7.0.2
* Bump vitest from 5.0.5 to 5.1.0
* Bump vue from 3.5.44 to 3.5.45

## 1.0.0-beta.1 – 2026-11-13

First public beta of Absence, a self-service leave-management app: employees
apply for leave, line managers approve, and HR gets the company-wide overview.
Employees are your Nextcloud users, HR is a Nextcloud group, and line managers
come from the `manager` account property your LDAP or Active Directory already
fills in.

### For employees
- Apply for annual, sick, unpaid or special leave, or any leave type HR
  defines, with a reason, a replacement colleague and attachments
- The working-day count is prefilled from your contract and the public
  holidays of your region, counts in half days, and stays editable
- A live balance preview before sending, and a warning (never a block) when
  the request goes past your balance
- The colleagues already off during the dates you pick, and a warning when
  booking would leave the team short
- A leave across New Year can be split at 31 December from the form
- **My leave**: a *next break* countdown, one balance ring per leave type with
  its full breakdown (base, carry-over, adjustment, used, pending, available),
  monthly charts and your request history
- Edit or cancel a pending request; withdrawing approved leave asks your
  manager first
- A profile page with your vacation, next leave, region code and this year's
  holidays, contract and sick days
- A warning before carried-over days expire
- A dashboard widget with your balance and upcoming leave, plus pending
  decisions for managers and escalations for HR

### For line managers
- Approve, decline or review straight from the notification, without opening
  the app. Declining always asks for a reason
- Each request shows who else on the team is off, a short-notice warning, the
  reason, a comment thread and the full history
- A Gantt-style **team timeline** of your reports, with weekends and each
  person's public holidays shaded, and a team balances table
- Requests you leave open are reminded, then escalated to HR. When you are on
  leave yourself they go to HR right away
- You hear about absences HR records for your reports, with the dates only

### For HR
- Every absence, filterable by employee, type, status and year, and
  correctable or cancellable. Cancelled records are kept for the audit trail
- **Record absences** such as sick leave directly, with no approval step
- **Confidential categories** (maternity leave, parental leave, child sick
  leave, medical work prohibition, doctor's note) that only HR sees. Everyone
  else, the employee included, sees a neutral "Absent". An HR-only disability
  flag on annual leave for the extra statutory entitlement
- **Attachments** such as doctor's notes, seen by HR and the employee only,
  never the manager
- An **Employees** page with everyone's region code, working days, contract,
  start date, manager and this year's days, flagging missing data. Contract
  data and vacation days can be edited per person or for everyone at once as
  JSON, with a review step
- Entitlements per person or in bulk for a group, each change with a note and
  a history. A pro rata suggestion for people who start mid-year or work part
  time
- **Public holidays** kept as a list per region code (`DE`, `DE-BY`), edited
  on a page or imported per year. HR can let everyone edit single holidays,
  with a full history, and remind people whose region code is missing
- **Statistics**: leave and sick days over time and by type, the busiest
  month, and who has the most vacation still to take
- **Insights**: approval times and escalations per manager, the Bradford
  Factor for sick leave, leave taken per team with a "not off in a while"
  watchlist, outstanding leave and carry-over at risk
- A sick-leave overview and a company-wide **who's off** timeline
- **CSV exports** of requests and balances for payroll, filtered by date range
  and group, with account id and e-mail
- **Import past leave** from a shared calendar or another tool as JSON, with a
  review before anything is written
- Links to your own handbooks, for example Collectives pages, in the app
  navigation

### For administrators
- All settings on a Settings page inside the app, open to HR and admins: HR
  and employees groups, default entitlement, escalation and reminder windows,
  carry-over policy, cap and expiry, notice period, coverage threshold,
  calendar options and leave types with their colours and rules
- Approved leave shown in a read-only Absence calendar of each employee, and
  written to a shared team calendar over CalDAV. The team calendar is shared
  read-only with the employees and HR groups, and shows a neutral "Absent"
  unless you choose otherwise
- Notifications, e-mail and Activity for every step
- Every action recorded in the admin audit log
- Background jobs for escalation, reminders, the year rollover with
  carry-over, and missing calendar events
- `occ` commands: `absence:import-entitlements`, `absence:import-employees`,
  `absence:export-employees`, `absence:import-holidays`,
  `absence:export-holidays`, `absence:import-leave` and `absence:rollover`
- An API for other apps: who is away, working days, contracts and public
  holidays through `IAbsenceProvider`, and `LeaveRequestChangedEvent` on every
  change. Confidential types stay hidden
- Permissions enforced on every endpoint, rate limiting, and GDPR handling
  when an account is deleted
- MySQL/MariaDB, PostgreSQL, SQLite and Oracle
