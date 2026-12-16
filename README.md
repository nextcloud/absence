<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<div align="center">

# Absence 🌴

### Vacation approval that lives where your company already works

**Employees apply. Managers approve in one click. HR sees everything.**
No spreadsheets, no per-seat SaaS bill, no employee data leaving your server.

[![Nextcloud 34–36](https://img.shields.io/badge/Nextcloud-34%E2%80%9336-0082c9?logo=nextcloud&logoColor=white)](https://nextcloud.com)
[![Licence: AGPL-3.0](https://img.shields.io/badge/licence-AGPL--3.0-blue)](LICENSE)
[![Built to a spec](https://img.shields.io/badge/built%20to-SPECIFICATION.md-success)](./SPECIFICATION.md)

![My leave](screenshots/my-leave.png)

</div>

---

## Why a leave app on Nextcloud

Leave management is one of the few HR processes that touches **every** employee,
every year — and it is usually the one still run on a shared spreadsheet, an email
thread, or a €4-per-user-per-month product that wants your entire staff directory.

Absence puts it on infrastructure you already run and already trust:

- **Your data stays on your server.** Who is off, who is sick, and why they asked —
  none of it is replicated to a third party. For many companies that alone decides
  the question.
- **No per-seat licence.** AGPL-3.0, free for as many employees as you have.
- **It already knows your company.** Employees are your Nextcloud users, HR is a
  Nextcloud group, and line managers come from the `manager` account property your
  LDAP or Active Directory already fills in. There is no second org chart to
  maintain and no import to keep in sync.
- **It lands where people already look.** Approvals arrive as Nextcloud
  notifications and email, approved leave appears in Nextcloud Calendar, and the
  balance sits on the Nextcloud dashboard. Nobody has to remember a new tool exists.
- **It is auditable by design.** Every decision is written to the request's own
  history, the Activity feed, and the admin audit log.

---

## Contents

- [At a glance](#at-a-glance)
- [On the dashboard](#on-the-dashboard)
- [For employees](#for-employees)
- [For line managers](#for-line-managers)
- [For HR](#for-hr)
- [For administrators](#for-administrators)
- [Roles](#roles)
- [Privacy, security & compliance](#privacy-security--compliance)
- [Requirements & installation](#requirements--installation)
- [Configuration](#configuration)
- [Audit logging](#audit-logging)
- [What is not in the box](#what-is-not-in-the-box-yet)
- [Architecture](#architecture)
- [Development](#development)

---

## At a glance

| | |
|---|---|
| 🌴 **Leave types you define** | Annual, sick, unpaid and special leave are seeded; add your own with colour, emoji, and flags for balance-counting, approval, mandatory note and mandatory replacement |
| ⚖️ **Real balance tracking** | Entitlement, used, pending, remaining, carry-over and manual adjustments — per employee, per type, per year |
| ✅ **One-click approval** | Approve straight from the notification, without opening the app |
| ⏰ **Nothing gets stuck** | Ignored requests are reminded, then escalated to HR — immediately when the app knows the manager is on leave themselves |
| 📎 **Attachments** | Doctor's notes and other documents on the request — visible to HR and the employee, never the manager |
| 👥 **Coverage warnings** | Both the employee booking and the manager approving are told who else is already off |
| 📅 **Calendar sync** | Approved leave in two read-only calendars over CalDAV: each employee's own, and a team calendar for every employee and HR member |
| 🔔 **Four channels** | Notification, email, Activity feed and audit log — carrying what people actually wrote |
| 📊 **HR overview** | Company-wide balances, statistics, sick-leave ranking, who's-off timeline and CSV export |
| 🔁 **Year rollover** | Carry-over computed automatically, with a cap and an optional expiry date |
| 🌍 **Localised** | Every string translatable; dates, numbers and week-start follow the user's locale |
| 🌗 **Native and beautiful** | Vue 3 built on `@nextcloud/vue`, so it looks and behaves like the rest of your Nextcloud — dark-mode aware, and every animation stops under `prefers-reduced-motion` |

---

## On the dashboard

![Dashboard widget](screenshots/dashboard.png)

Most people should not have to open a leave app to use one. The **dashboard widget**
is role-aware and shows each person exactly what is theirs to know: every employee
sees their balance and upcoming leave, line managers additionally see the requests
waiting on their decision, and HR sees the escalated queue across the company.

For a lot of employees, that widget *is* the app — right next to their files and
calendar, on the page they already open every morning.

---

## For employees

> *"How many days do I have left, and can I take them in August?"* — answered on one
> screen, in about three seconds.

![Filling in the request-time-off form: picking a leave type, a date range, and watching the working-day count, balance preview and coverage warning fill in](screenshots/request-form.gif)

**Booking leave takes four fields and tells you everything you need before you send
it.** Pick a type and a date range, and the app:

- **prefills the working-day count** from your availability and your country's public
  holidays — weekends and bank holidays are already excluded, and the number stays
  editable because only you know about that Tuesday you owe the office;
- shows a **live balance preview** — `18 → 13 days available` with a fill bar — so you
  never submit blind;
- **names the colleagues already off** during those dates while you can still cheaply
  pick different ones, and warns you if booking would leave the team thin;
- warns — but never blocks — if you would go past your balance. HR may still approve
  it, and the app does not pretend otherwise;
- remembers the **replacement colleague** you nominated last time.

HR can link a **handbook** for everyone and one for HR (for example Collectives
pages they keep up to date); both show up in the navigation.

**My leave** is the home screen: a *next break* hero that counts the days down — and
ticks second by second over the final 48 hours — above one animated **balance ring**
per leave type, each with a full breakdown ledger (base + carry-over ± adjustment →
available), monthly charts of leave taken and sick days, and your request history.

You can **edit or cancel** a pending request outright. Withdrawing leave that has
already been approved politely asks your manager first, because they planned around it.

![Report sick leave dialog](screenshots/sick-report.png)

**Off sick, one button.** Once HR turns it on, *I'm sick* in the navigation reports
sick leave for today or the last few days, with or without an end date. Your manager
and HR are told right away, and the dialog asks whether the doctor's note is already
there or comes later, with a reminder for later. Colleagues only ever see "Sick" or
"Absent".

![Public holidays](screenshots/public-holidays.png)

**Public holidays** lists the days off for your region and the ones for everyone, the
same days the working-day count of a request leaves out.

---

## For line managers

![Request detail with approve/decline](screenshots/request-detail.png)

**The common answer costs one click.** A request arrives as a Nextcloud notification
with **Approve**, **Decline** and **Review** buttons; approving happens in place and
the notification disappears. Declining opens the request with the reason box ready —
because a decline needs a reason, and a manager should not be able to reject somebody's
leave from a toast without giving one.

When you do open a request, the sidebar gives you the whole picture:

- a **progress stepper** — Requested → Review → Approved / Declined / Withdrawing;
- a **coverage panel**: exactly who else on the team is off during those dates, and a
  warning when approving would take the team to the concurrent-absence limit you set;
- a **short-notice warning** when the leave starts sooner than the notice period your
  company expects — leading the notification, the email subject line and the Details
  tab, because how little warning you were given bears on the answer;
- the employee's **reason**, the full **comment thread**, and a complete **history**
  of every edit, escalation and decision.

![Approvals waiting for a decision](screenshots/approvals.png)

**Approvals** collects every request waiting for you, with how long it has waited, the
balance left afterwards and who else is off then. The navigation counts them.

![Team timeline](screenshots/team-timeline.png)

**Team timeline** is a Gantt-style month view of your direct reports: continuous
leave pills, hatched while still pending, with weekend shading and a *today* line —
the view you want open when somebody asks "can I take that week?" Below it, a
**team balances table** shows each report's entitlement, used, pending and available
days for the current year — the other half of "can I take that week?", answered on
the same screen.

![Team absences](screenshots/team-absences.png)

**Team absences** lists every absence of your reports for the year, filterable by
person, type and status.

Everything a manager needs sits on the request itself — coverage, notice, reason,
history — so approving never means going looking for context elsewhere.

---

## For HR

HR sees the whole company and can correct anything — with every correction on the record.

### Every absence, filterable and correctable

Filter by employee, leave type, status and year. Selecting a record opens the same
detail sidebar, where HR can fix the dates, type or working days, or cancel it.
**Cancelling keeps the record and its history** for the audit trail — there is
deliberately no delete.

### Sick leave at a glance

![Sick leave per employee](screenshots/hr-sick-leave.png)

**Sick leave** shows the sick days of everyone for the year: days, absences, the
longest stretch and the most recent one, with the totals on top. HR and the manager
are told about long sick leave while it goes on.

### Confidential categories, HR-only

**Maternity leave**, **parental leave**, **child sick leave**, **medical work
prohibition** and **doctor's note** ship as confidential categories: when HR picks *Sick leave* in the Record absence dialog,
a *Category* selector appears offering them (general sick leave being the
default). Only HR ever sees what they are.
To the line manager and even in the employee's own app, such an absence is a
neutral *"Absent"* — dates and status, no category, no notes. The team timeline
and coverage warnings still count the absence (colleagues plan around the person
being away, not the reason), the team calendar says *"Absent"*, and non-HR
browsers never receive so much as the category names. Enforced by the API, not merely hidden in the UI.

### Record absences directly

![Record absence dialog](screenshots/record-absence.png)

Sick leave is not something anyone applies for in advance. HR books it (or any type)
on an employee's behalf, straight to approved, with no approval step — and the
employee, their manager and their replacement are told.

### Onboarding from a spreadsheet

`occ absence:import-entitlements balances.csv --dry-run` validates and imports
current entitlements (base days, carry-over, adjustments with notes) in one
audited, all-or-nothing pass — uids or e-mail addresses, comma- or
semicolon-separated, straight out of Excel.

### Balances and entitlements

![HR employees list](screenshots/hr-employees.png)

Per-employee entitlement, used, pending, remaining and available, per year and type,
filterable by group. Set entitlements individually or **in bulk for a whole group**.
Filters show who is missing a contract, a region or vacation days for the year, and a
warning sign next to *Employees* in the navigation tells HR there is something to fill in.

![Edit entitlement dialog](screenshots/edit-entitlement.png)

Every entitlement is a **base allowance plus an explicit adjustment with a note**, so
"why does Ada have 27 days?" always has an answer written down next to the number.

### Statistics

![HR statistics](screenshots/hr-statistics.png)

Stat tiles — approved leave days, **average sick days per employee across the
calendar year**, the busiest month, leave types used — plus an absence-days trend
over time and days by leave type: hand-written, theme-aware SVG charts that follow
your Nextcloud theme and look right in dark mode, with no charting dependency
shipped. A **"most vacation still to take"** list ranks who has the most unplanned
days left in the year (flagging anyone with more than half their entitlement
untouched), so nudging people to plan their leave takes one glance. A separate
**sick-leave overview** ranks employees by days lost for a chosen year and drills
down to the individual days.

### Insights

![HR insights](screenshots/hr-insights.png)

Where *Statistics* describes what happened, **Insights** is diagnostic. **Approval
health** shows the median (and 95th-percentile) time from request to decision and
which managers hold requests up or keep escalating. **Most sick days** lists the ten
people with the most recorded sick days and how many absences they came in, so HR
can see who could use some support.
**Leave utilisation** shows how much of their entitlement
people actually take, per team, with a watchlist of anyone who has not been off in a
while (an early burnout signal). **Leave liability** totals the accrued-but-untaken
leave carried on the books and the carry-over about to expire. HR-only, like every
report here.

### Who's off, company-wide

![Company-wide who's off timeline](screenshots/hr-whos-off.png)

The same timeline as the team view, across the entire organisation — and each pill
opens the record behind it.

### Export

![CSV exports](screenshots/hr-exports.png)

Leave requests and balances as CSV, with date-range and group filters, for payroll or
an external HR system.

**And HR requests their own leave like everybody else:**

![Request dialog in the HR area](screenshots/hr-new-request.png)

---

## For administrators

![Settings page inside the app](screenshots/hr-settings.png)

Everything is configured on the **Settings** page inside the app, at the bottom of
its navigation. HR and Nextcloud admins can open it. Only admins can change the HR
group, so on a fresh install an admin picks it first.

![Changing the default vacation days](screenshots/hr-default-change.png)

Changing the **default vacation days** asks first who gets them: only people who join
from now on, or everyone, scaled to their working days and contract dates, from this
year or the next. HR sees every change before saving and can untick anyone.

| Setting | Default | What it does |
|---|---|---|
| HR group | none | Which Nextcloud group holds HR powers. The app stays closed until an admin chooses it |
| Employees group | empty (= everyone) | Optional: only members of this group count as employees — keeps service accounts out of leave, reports and pickers. Recommended on large instances: reports then read one group instead of enumerating the whole user directory |
| Default annual entitlement | 28 days | Seed for new entitlement rows |
| Escalation window | 3 working days | How long a manager may sit on a request before HR is pulled in |
| Reminder lead time | 1 day | How long before escalation the manager is nudged |
| Carry-over policy | `capped` | `none`, `unlimited` or `capped` |
| Carry-over cap | 5 days | Used when the policy is `capped` |
| Carry-over expiry | none | Optional date (e.g. 31 March) after which carried days are zeroed |
| Max concurrent team absences | 2 | The coverage-warning threshold |
| Expected notice period | 14 calendar days | Short-notice threshold; `0` switches it off |
| CalDAV: personal events | on | Show approved leave in a read-only "My absences" calendar of the employee's own |
| CalDAV: team calendar | on | A read-only calendar of everybody's approved leave for each employee and HR member |
| Colleagues may see sick leave | on | Colleagues and other apps see leave as *"Vacation"*, *"Sick"* or *"Absent"*. Off: sick leave is *"Absent"* too, for everyone. On: each person decides on their profile |
| Quote text in emails | on | Off: emails say what happened and link to the request; notifications keep a short preview |
| Leave types | seeded | Add, edit, enable or disable types, with colours and flags |
| Delete leave after | 0 (never) | Full years after a leave's last day; its comments, history and attachments go with it |
| Delete former employees after | 0 (never) | Full years after the contract end date; all their Absence data goes but the contract start and end dates. Nobody without an end date |

**Who can change a manager.** The manager is the account's `manager` property, and
Nextcloud lets admins, delegated admins and the subadmins of any group the person is
in change it on the Accounts page or through the provisioning API. The new manager then
sees that person's requests, balances and profile. The app records every change in the
person's history and the admin audit log. When a signed-in user made it, the employee
and HR get a notification. Changes made without one (occ, background jobs, an account
sync) are recorded but notify nobody. A value written straight into the preference
with `occ user:setting` is not seen.

**Background jobs** keep it running unattended, all idempotent and safe to re-run:
escalation (hourly), reminders (daily), the year rollover (daily, acting once per
year), retention (daily, doing nothing while both periods are 0), attachment
encryption (every five minutes, until every older file is encrypted) and the purge
retry (daily, for a deleted account whose purge failed).

`occ absence:retention --dry-run` counts what the retention periods would delete
right now; without `--dry-run` it deletes all of it at once instead of a few
thousand records a day. Deleting is permanent. A former employee keeps only their
contract start and end dates, so they don't count as a current employee again.

**Attachments are encrypted at rest.** Server-side encryption never covers app data,
where the app keeps attachments, so the app encrypts each file itself with Nextcloud's
`ICrypto` (AES in CBC mode with an HMAC), keyed on the `secret` in `config.php`. Files
uploaded before this version are encrypted by a background job, up to 1000 every five
minutes, and download as before in the meantime. Stored files take about twice their
size. Keep in mind:

- This protects the storage and backups that don't include `config.php`. It doesn't
  protect against anyone who can read `config.php` along with the data, such as a
  server admin.
- Changing the `secret` in `config.php` makes every stored attachment unreadable.
  Don't rotate it, or download the attachments you need first.

**Personal settings** are deliberately tiny: a small section appended to the built-in
**Availability** page that feeds the working-day prefill (working weekdays, and a
country/region for public holidays). Notification preferences defer to Nextcloud's own.

---

## Roles

| Role | How it is assigned | What it unlocks |
|---|---|---|
| **Employee** | every user account | Apply for leave, see own balances and history |
| **Line manager** | the `manager` account property, from LDAP/AD or set on the account | Approve/decline reports' requests, team coverage, timeline and balances |
| **HR** | membership of a configurable group, chosen by an admin | Company-wide view, record and correct absences, entitlements, statistics, export |
| **Administrator** | Nextcloud server admin | App configuration and leave types |

Guest accounts are **not** employees: they have no entitlement, take no leave, appear
in no report or picker, and cannot be nominated as a replacement — enforced by the
API, not merely hidden in the UI.

---

## Privacy, security & compliance

Built for a European works council to be comfortable with:

- **Authorisation on every endpoint**, centralised in one `PermissionService` — an
  employee reads only their own data, a manager only their reports', HR everything.
  Enforced server-side; the UI merely reflects it.
- **Confidential categories.** Maternity leave, parental leave, child sick
  leave, medical work prohibition and doctor's note are visible to HR alone; annual leave can
  additionally carry an HR-only **disability flag** for the extra statutory
  entitlement — everyone else, the employee's own views
  included, sees a neutral absence (see *For HR*).
- **Sensitive text stays sensitive.** Reasons and notes are never shown to peers. The
  nominated replacement is told the dates only — covering for someone does not come
  with a right to read why they are away. Colleagues see three words, never the
  leave type: *"Vacation"*, *"Sick"* or *"Absent"*, on the team calendar, the
  who's-off timeline, in the status and the out-of-office. Each person can hide their
  sick leave as *"Absent"*, and the admin can do so for everyone.
- **Managers read what they decide on.** For every type that isn't HR-only, sick
  leave included, the line manager sees the type and the reason of their reports'
  requests. Medical detail belongs in the HR-only categories.
- **Emails go to the account's address**, which may be a private one. Turn off
  *Quote text in emails* to keep reasons and comments out of them.
- **Account names in links.** API routes and profile links carry the account's uid
  (`#/profile/<uid>`), so it shows up in web server logs and browser history.
- **No stored copy of the team calendar.** Each employee and HR member gets their
  own, built from the leave whenever it is read, and nobody else can read it, not
  even their calendar delegates. A visibility change, a cancellation or a deleted
  account shows at once, switching it off takes it away, and it only covers last
  year, this year and next year. It never makes anybody look busy.
- **A three-level audit trail**: per-request history, the Nextcloud Activity feed,
  and an entry per action in the admin audit log.
- **GDPR deletion.** When a user account is deleted, their leave is gone from both
  calendars at once, they are detached as anybody's replacement, and their personal
  data is purged, with the purge itself recorded. A purge that fails is retried
  daily, and `occ absence:purge-deleted-users` finds the data of accounts deleted
  while the app was disabled.
- **Personal data export.** With the *User migration* app, a person's export holds
  their Absence data in an `absence/` folder: their requests with the comments,
  history and attachments they see, their days per year, their contract and their
  region code. What the app withholds from them stays out of it too (the content of
  confidential absences, the disability flag, the entitlement history), so HR answers
  for that part. Importing the archive brings no leave records along.
- **Retention is yours to set.** Out of the box nothing is deleted while an account
  exists, also not for people who left but whose account is only disabled. Two
  settings delete leave N full years after it ended, with its comments, history and
  doctor's notes, and everything about a former employee but their contract dates N
  years after their contract end date. Agree on the periods with HR and your works
  council; until then the records stay.
- **Rate limiting and input validation** on every create/edit endpoint.
- **No surprise presence signals.** Approved leave sets the person's user status and
  out-of-office and keeps their days off out of their working hours; a status or
  out-of-office they set themselves is never replaced, both say only *"Vacation"*,
  *"Sick"* or *"Absent"*, and you can switch all of it off on the Settings page.
- **Correctness under concurrency.** Requests are written under a per-employee lock,
  so two edits racing each other cannot both be approved into an overlapping,
  double-counted absence.
- **Tested.** 17 unit-test suites covering the state machine, balances, entitlements,
  permissions, notifications and reporting, plus frontend unit tests — run in CI
  alongside Psalm static analysis, PHP-CS, ESLint, Stylelint and a REUSE licence check.

**Before going live.** Absence processes health data, so a data protection impact
assessment and your works council will want to look at:

- the health data it holds (Art. 9 GDPR): sick leave, doctor's notes, maternity and
  parental leave, child sick leave and the disability flag;
- the **Most sick days** list on the *Insights* page, which shows HR the people with
  the most sick days by name. There is no setting to hide it;
- who sees whose leave: the team calendar shows every employee's approved leave to
  all employees and HR and is on by default, and the leave-type setting decides
  whether they see the type;
- the retention periods, both "never" until someone sets them;
- the roles: the HR group, Nextcloud admins, and group admins, who can change a
  person's manager;
- emails, possibly to private addresses;
- other apps that read absences through the integration API.

---

## Requirements & installation

- **Nextcloud 34, 35 or 36**
- The **Guests** app is optional; instances without it are unaffected

Install from the Nextcloud App Store, or enable a checkout with:

```bash
occ app:enable absence
```

On install the app seeds four leave types: **Vacation 🌴**, **Sick leave 🤒**,
**Unpaid leave 💸** and **Special leave 🕊️**.
Then:

1. Create (or pick) the **HR group** and put your HR people in it.
2. Set the **default annual entitlement** on the app's Settings page.
3. Make sure the **`manager` property** is populated on your accounts — from LDAP/AD
   if you have it, or set by hand. Employees with no manager escalate straight to HR,
   so the app still works while you fill this in.

That is the whole setup. Employees can book leave immediately.

---

## Configuration

App settings live on the **Settings** page inside the app (see the
[table above](#for-administrators)).

Personal settings are appended to the built-in **Personal settings → Availability**
page. They prefill the *Working days* field on new requests: working weekdays come
from your Availability (overridable), and a chosen country/region marks the public
holidays that should not be counted. The last replacement you nominated is remembered
too. **Every prefilled value stays editable on the request itself** — the app suggests,
the employee decides, and the manager verifies.

---

## Audit logging

Every important action (request created / edited / approved / rejected / cancelled,
withdrawal requested/approved/rejected, escalation, comments, attachments, entitlement
changes, carry-over rollover and expiry, leave-type and public holiday changes, admin-config
changes, manager changes, GDPR user-data purge, and what retention deleted, as counts)
goes to the **admin audit log** when the *Auditing / Logging* app (`admin_audit`) is
enabled. The entry names the action, who did it and the id of the request or
entitlement. Reasons, comments, leave types and file names are not logged: they stay
in the app, where access is controlled. The parameters that carry free text are marked
`#[\SensitiveParameter]`, so an exception trace in `nextcloud.log` shows a placeholder
instead of the text.

The same actions are written to **`nextcloud.log`** at info level, tagged
`"app":"absence"` with a machine-readable `action`, so they show up when your log level
is 1 or lower. The app does not change your `config.php`.

```bash
grep '"app":"absence"' nextcloud.log            # everything
grep '"action":"request_approved"' nextcloud.log  # one kind of decision
```

### Operations

On Nextcloud 36 and later, every admin audit log entry carries an operation id
(`absence.<entity>.<action>`) and its parameters by name. Older servers log the same
message without the operation id.

| Operation | Logged when | Parameters |
|---|---|---|
| `absence.request.created` | A request is created, also the rest of a leave split by sick leave | `requestId`, `action`, `actor` |
| `absence.request.updated` | A request is edited in place | `requestId`, `action`, `actor` |
| `absence.request.resubmitted` | An edit of approved leave is submitted for re-approval | `requestId`, `action`, `actor` |
| `absence.request.hr_edited` | HR edits a request | `requestId`, `action`, `actor` |
| `absence.request.approved` | A request is approved | `requestId`, `action`, `actor` |
| `absence.request.rejected` | A request is rejected | `requestId`, `action`, `actor` |
| `absence.request.escalated` | A pending request is escalated to HR | `requestId`, `action`, `actor` |
| `absence.request.cancelled` | A request is cancelled, also when sick leave replaces it | `requestId`, `action`, `actor` |
| `absence.request.restored` | Vacation is restored after the sick leave on its days was cancelled | `requestId`, `action`, `actor` |
| `absence.request.rescheduled` | Sick leave shortens a request | `requestId`, `action`, `actor` |
| `absence.withdrawal.requested` | The employee asks to withdraw approved leave | `requestId`, `action`, `actor` |
| `absence.withdrawal.approved` | A withdrawal is approved | `requestId`, `action`, `actor` |
| `absence.withdrawal.rejected` | A withdrawal is rejected | `requestId`, `action`, `actor` |
| `absence.comment.added` | A comment is added to a request | `requestId`, `action`, `actor` |
| `absence.attachment.added` | An attachment is added to a request | `requestId`, `attachmentId`, `actor` |
| `absence.attachment.removed` | An attachment is removed from a request | `requestId`, `attachmentId`, `actor` |
| `absence.attachment.downloaded` | Someone other than the employee downloads an attachment of a request | `requestId`, `attachmentId`, `employee`, `actor` |
| `absence.requests.exported` | HR exports the leave requests of a range as CSV | `from`, `to`, `actor`, `filters` |
| `absence.balances.exported` | HR exports the balances of a year as CSV | `year`, `group`, `actor` |
| `absence.requests.imported` | Leave is imported | `count`, `actor` |
| `absence.leave_type.created` | A leave type is created | `leaveTypeId`, `actor` |
| `absence.leave_type.updated` | A leave type is changed | `leaveTypeId`, `actor` |
| `absence.leave_type.disabled` | A leave type is disabled | `leaveTypeId`, `actor` |
| `absence.entitlement.updated` | HR changes an entitlement | `entitlementId`, `actor` |
| `absence.entitlements.updated` | HR sets the entitlements of a leave type for many people | `leaveTypeId`, `year`, `count` |
| `absence.default_entitlement.applied` | A new default entitlement is applied to the people on the default | `from`, `to`, `count` |
| `absence.carryover.applied` | The year rollover carries days over | `fromYear`, `toYear`, `count` |
| `absence.carryover.expired` | Carried-over days expire | `year`, `count` |
| `absence.contract.updated` | Someone's contract changes | `uid`, `actor` |
| `absence.carryover_rule.updated` | Someone's carry-over rule changes | `uid`, `actor` |
| `absence.manager.updated` | Someone's managers change | `uid`, `oldManagers`, `newManagers`, `actor` |
| `absence.region.updated` | Someone's region code changes | `uid`, `actor` |
| `absence.region_change.approved` | HR approves a requested region code | `regionCode`, `uid`, `decision`, `actor` |
| `absence.region_change.rejected` | HR rejects a requested region code | `regionCode`, `uid`, `decision`, `actor` |
| `absence.region_reminder.sent` | Employees without a region code are reminded | `count`, `actor` |
| `absence.holiday.added` | A public holiday is added | `label`, `region`, `date`, `actor` |
| `absence.holiday.updated` | A public holiday is changed | `oldLabel`, `oldRegion`, `oldDate`, `label`, `region`, `date`, `actor` |
| `absence.holiday.deleted` | A public holiday is deleted | `label`, `region`, `date`, `actor` |
| `absence.holidays.imported` | Public holidays are imported | `count`, `actor` |
| `absence.holiday_editors.updated` | Who may edit public holidays is switched | `actor` |
| `absence.config.updated` | An app setting changes | `key`, `value`, `actor` |
| `absence.group.created` | The HR or employees group is created from the settings | `groupId`, `actor` |
| `absence.working_time.read` | Another app reads working time percentages | `userIds`, `appId` |
| `absence.retention.applied` | Retention deletes old data | `requests`, `attachments`, `entitlements`, `people` |
| `absence.user_data.purged` | The data of a deleted user is purged | `uid` |

---

## What is not in the box (yet)

Stated plainly, because a feature list you cannot trust is worth nothing:

- **Half-days and hourly leave.** Full days only. The schema already reserves room
  for half-days, so adding them will not need a migration.
- **ICS public holiday import.** Public holidays come from a bundled country/region database.
- **XLSX export.** CSV only — it opens in Excel, LibreOffice and every payroll system
  we know of.
- **Payroll integration, time tracking and shift planning.** Deliberately out of
  scope: this app manages *leave*, and does that one thing properly.

Absence is built to [SPECIFICATION.md](./SPECIFICATION.md), which documents every
rule, workflow and design decision — including the ones deliberately not taken.

---

## Architecture

- **Backend** — PHP on the Nextcloud App Framework:
  - `lib/Db` — entities + QBMappers (`absence_requests`, `absence_leave_types`,
    `absence_entitlements`, `absence_comments`, `absence_request_events`).
  - `lib/Service` — the domain logic. `RequestService` owns the state machine;
    `BalanceService`, `CoverageService`, `EntitlementService`, `CalendarService`,
    `NotificationService`, `NoticeService`, `ReportService`, `ExportService`,
    `PermissionService`, `ManagerResolver`, `EmployeeDirectory`, `ClockService`,
    `ConfigService`, `SessionService`, `PersonalDefaultsService`, `ActivityPublisher`.
  - `lib/Controller` — thin JSON controllers, routes as `#[ApiRoute]` attributes on their methods.
  - `lib/BackgroundJob` — `EscalationJob` (hourly), `ReminderJob` (daily),
    `YearRolloverJob` (daily, idempotent per year).
  - `lib/Notification`, `lib/Activity`, `lib/Dashboard`, `lib/Settings`,
    `lib/Listener`, `lib/Migration`, `lib/UserMigration` (the personal data export).
- **Frontend** — Vue 3 SPA in `src/`, built with `@nextcloud/vite-config` into `js/`.
  Charts and illustrations are hand-written SVG components with no charting
  dependency.

---

## Development

```bash
# PHP: lint / static analysis / tests (run from the server root or here)
composer install
composer cs:check
composer psalm
composer test:unit

# Frontend
npm install --legacy-peer-deps   # ecosystem peer ranges require this flag
npm run build                    # → js/absence-*.mjs
npm run watch                    # rebuild on change during development
npm run test                     # vitest
npm run lint && npm run stylelint
```

Enable the app:

```bash
occ app:enable absence
```

Contributions are welcome — please read [SPECIFICATION.md](./SPECIFICATION.md) first;
it is the source of truth for behaviour, and it is kept current with the code.

---

<div align="center">

**Absence** is part of the Nextcloud ecosystem · [Report an issue](https://github.com/nextcloud/absence/issues) · AGPL-3.0-or-later

🌴

</div>
