<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Absence — Vacation Approval Workflow for Nextcloud

**App ID:** `absence`
**Namespace:** `OCA\Absence`
**Target platform:** Nextcloud Server 34 (`min-version="34" max-version="36"`)
**License:** AGPL-3.0-or-later
**Category:** `organization` / `tools`

> This document is the implementation specification. It is intended to be handed to
> Claude Code (or a developer) as the single source of truth for building the app.
> It is deliberately prescriptive about data model, API, behavior, and the frontend
> design system (§15) — the UI must be built from `@nextcloud/vue` and feel native,
> elegant, and playful.

---

## 1. Purpose & Scope

Absence is a self-service leave-management app for a mid-size company (roughly
50–500 employees). It covers the full lifecycle of a leave request:

1. **Employees** apply for leave (vacation, sick, unpaid, or special leave).
2. **Line managers** approve or reject requests from their direct reports.
3. **HR** gets a company-wide overview, statistics, exports, and the ability to
   override/escalate, plus management of yearly entitlements and the public-holiday
   calendar.

The app is a standard Nextcloud app: PHP backend on the App Framework, Vue 3 +
`@nextcloud/vue` frontend, database migrations, background jobs, notifications,
activity entries, email, and CalDAV integration.

### 1.1 Out of scope (explicitly not built)

- Payroll integration (beyond CSV/Excel export).
- Time tracking / attendance / clock-in.
- Hours, half days, or a morning/afternoon marker on a leave (it always covers whole
  dates and full days, see §3.3).
- Shift planning.

---

## 2. Roles & Permissions

There are four effective roles. A single user may hold several simultaneously
(e.g. a manager is also an employee; an HR member may also manage a team).

| Role | How assigned | Capabilities |
|------|-------------|--------------|
| **Employee** | Every logged-in user **except guest accounts** (§2.2) | Create/edit/cancel own requests, view own balance, view own history, see team who's-off calendar. |
| **Line manager** | Derived from the LDAP `manager` attribute (see §2.1) — a user is a manager of everyone whose `manager` attribute points to them | Approve/reject/comment on direct reports' requests, view direct reports' calendars and balances, receive coverage-conflict warnings. |
| **HR** | Membership of a configurable Nextcloud group (none until an admin chooses it on the in-app Settings page, §12; a group that happens to be called `hr` holds no role by itself) | Company-wide overview, statistics, exports, manage entitlements, manage public-holiday calendar, override any decision, act on escalated requests, edit/adjust any request and balance. |
| **App admin** | Nextcloud server admins | Open the in-app Settings page (§12) without being in HR, and the only role that may change the HR group. |

### 2.1 Determining the line manager (LDAP)

- The manager relationship is read from the user backend's `manager` attribute
  (LDAP `manager` DN, resolved to a Nextcloud user id).
- Implementation: read the manager via **`OCP\IUser::getManagerUids()`** (the
  canonical NC 34 API — a user may have several configured managers; the first valid
  one is used). Nextcloud populates this field from LDAP mappings where configured,
  and it can also be set directly on the account for non-LDAP setups.
  (Note: there is no `IAccountManager::PROPERTY_MANAGER` constant in NC 34 — the
  manager relationship lives on `IUser`, not in the account-properties list.)
- **Who can change it, and what the app keeps of it.** Core lets admins, delegated
  admins and the subadmins of any group the person is in set the manager (Accounts
  page, provisioning API `editUser`), and the new manager then reads the person's
  requests, balances and profile. The app does not restrict that, it records it:
  `IUser::setManagerUids()` dispatches a `UserChangedEvent` with the feature
  `managers` and the uids before and after, and `ManagerChangedListener` keeps every
  change of an employee's configured managers in their history (`absence_emp_history`,
  field `manager`, the uid lists before and after, and the signed-in user as author,
  §6.4) and in the admin audit log (ids only, §11). Setting the same list again
  records nothing; another order is a change, as the first valid manager counts.
  When a signed-in user made the change, the employee and HR are notified (§11),
  except whoever made it. A change without a signed-in user (occ, a background job,
  an account sync) is recorded with no author and notifies nobody, so a first sync
  does not notify HR once per employee. A value written straight into the
  `settings/manager` preference (`occ user:setting`, or an app writing the
  preference itself) dispatches no event and is not recorded.
- Resolution is cached per-request. The resolved manager user id is denormalized
  onto each leave request at submission time (`manager_uid`) as a record of who
  the manager was then. Who lists, decides and is notified about a request, and
  whose team its coverage counts (§8), is always the employee's manager today:
  after a change of manager the open requests move to the new one.
- A disabled account is not a valid manager, like a guest: the next configured
  manager is used, or none. Disabled accounts get no notification or email.
- **The inverse direction never enumerates the user backend.** `isManagerOf()`
  is answered from the *employee's* own manager property (one user lookup — it
  runs inside `canView`/`canDecide` on nearly every request), and
  `getDirectReports()` reads the stored `settings/manager` preference for all
  users in a single indexed query (`IUserConfig::getValuesByUsers()` — the
  server persists `IUser::getManagerUids()` there as a JSON list), resolving
  the first-valid-manager rule in memory. Walking every account per request
  made each click O(headcount) on large LDAP instances.
- **No manager found:** the request is created with `manager_uid = NULL` and is
  routed directly to HR (treated as immediately escalated — see §5.4).
- **Manager lost later:** a pending request whose employee no longer has a valid
  manager (account deleted, disabled or unassigned) is escalated to HR: at once
  when the manager's account is deleted, otherwise on the next run of the
  escalation job (§5.4). For a withdrawal the deleted manager was to decide, HR
  is notified again.

### 2.2 Who counts as an employee (guest accounts)

Not every account on an instance is a member of staff. **Guest accounts — users
created by the [Guests app](https://github.com/nextcloud/guests) — are external
people invited to collaborate on files. They have no entitlement and take no
leave, so the app does not treat them as employees.**

Without this rule every guest would sit in the balances report and the who's-off
calendar forever, with an empty allowance and nothing to show.

- **Outside the group, the app says so.** Someone who is not an employee and not
  in HR (an admin, a guest) opening the app sees only "You are not in the employees
  group", with *Open the settings* for admins, and the Settings entry (§12). HR
  outside the group keeps its pages. The session carries `isEmployee` for this.
  The server holds the same line: for such an account `GET /api/v1/coverage` and
  `GET /api/v1/calendar` list no absences and `GET /api/v1/employees/search` nobody,
  whatever its manager field says, and it cannot edit public holidays (§7.2).
- **One definition, one place.** `EmployeeDirectory` is the only component that
  enumerates users; `ReportService`, `EntitlementService`, `CoverageService` and
  `ManagerResolver` all ask it rather than walking `IUserManager` themselves. A
  rule stated in four copies is a rule that holds in three.
- **Detection.** A guest is a user in the Guests app's own user backend, i.e.
  `IUser::getBackendClassName() === 'Guests'` — the same thing
  `OCA\Guests\GuestManager::isGuest()` checks. Read this way the app needs **no
  dependency on the Guests app**: where it is absent or disabled, no account has
  that backend and the rule is simply never true.
- **Consequences.** Guests do not appear in balances, statistics, the sick-leave
  overview, exports, the who's-off calendar, the HR absence list or any people
  picker; they are nobody's direct report or peer, and cannot be resolved as a
  line manager (a request routed to one could never be approved).
- **Enforced, not just hidden.** The API rejects creating leave for a guest —
  including by HR, who may otherwise record for anyone — nominating a guest as a
  replacement, and setting a guest's entitlement. Filtering only the UI would
  leave the rule one crafted request away from being bypassed.
- **One spelling per person.** A user id that arrives in a request (the employee
  HR records leave for, a replacement, the employee of an entitlement or a
  contract) is replaced by the account's own spelling before it is compared or
  stored: `EmployeeDirectory::canonicalUid()`. The user backend finds `alice`
  for `ALICE`, so the value as typed would count as somebody other than the
  caller and end up under a uid no list reads. An e-mail address is not taken
  for a uid here, only the import files accept one (§6.3, §6.5).
- **Pickers.** The people pickers call the app's own
  `GET /api/v1/employees/search` rather than core's autocomplete, because only the
  server can tell a guest from a colleague. That endpoint wraps the same
  collaborator search, so the admin's user-enumeration settings still apply
  exactly as elsewhere; guests are removed from what it returns. It does add one
  person that search always withholds — **the searching user themselves**, whom the
  collaborator search drops because it was built to answer "who can I share with".
  Here the question is "whose absence is this?", and there you are a valid answer:
  without it an HR member cannot record their own sick leave, since the dialog will
  not submit without an employee and the self-service route offers only the
  self-requestable types (§5.6). Returning you to yourself discloses nothing, so
  this one result is not gated on enumeration settings.
- Existing records for someone who later becomes a guest are left untouched in
  the database — they simply stop being listed.
- **Optional employees group (§12).** HR or an admin can narrow "everyone who is not a
  guest" down to the members of one Nextcloud group. Left empty — the default —
  the rule stays as above. Configured, only members of that group count as
  employees: everyone else is excluded exactly like a guest (no leave — enforced
  by the API, not just hidden —, no entitlement, absent from reports, pickers and
  the who's-off views), which keeps service and functional accounts out. It also
  bounds enumeration: `EmployeeDirectory::listAll()` reads that one group instead
  of walking the entire user backend, which matters on large LDAP instances. The
  setter refuses a group that does not exist; should the configured group be
  deleted later, the app **fails open** (every non-guest account counts again) and
  logs an error — failing closed would silently freeze leave booking for the whole
  company.
- **Disabled accounts are people who left.** They stay employees for their records:
  HR still sees them on the Employees page under their own *Account disabled*
  filter (the other filters and their counts leave them out, and their rows are
  dimmed), can open their profile and correct or cancel their leave from there,
  and finds their past leave in the absences list and the requests export.
  Everywhere else they are gone: Insights and every report (balances included),
  coverage, the team timeline and calendar, the people pickers (HR's included),
  nobody's direct report or peer, no new leave recorded for them, no replacement,
  nobody decides their pending requests (no reminder, no escalation, no digest, no
  dashboard entry), the region and carry-over reminders, a change of the default
  vacation days, the bulk entitlement edit, the employees group preview and the
  year rollover. Their row never shows missing data.
  `EmployeeDirectory::listActive()` and friends read the disabled accounts once per
  request (`IUserManager::getDisabledUsers()`), not account by account. Retention
  still counts from the contract end date only, so disabling an account by mistake
  starts no deletion. Enabling the account again brings the person back everywhere.

---

## 3. Core Concepts & Data Model

All tables are prefixed with the Nextcloud table prefix and namespaced `absence_`.
Use `OCP\Migration\IMigrationStep` / `ISchemaWrapper` migrations under
`lib/Migration/`. Entities use `OCP\AppFramework\Db\Entity` + `QBMapper`.

### 3.1 `absence_requests`

The central table: one row per leave request.

| Column | Type | Notes |
|--------|------|-------|
| `id` | bigint, PK, autoincrement | |
| `employee_uid` | string(64), indexed | Requesting user. |
| `manager_uid` | string(64), nullable, indexed | Denormalized at submission (§2.1). |
| `type_id` | int, FK → `absence_leave_types.id`, indexed | Leave type. |
| `start_date` | date | Inclusive. |
| `end_date` | date | Inclusive. |
| `working_days` | decimal(5,1) | **Entered manually** by the employee and verified by the manager (§7). A positive whole number (§3.3); stored as entered. |
| `status` | string(20), indexed | Enum, see §4. |
| `reason` | text, nullable | Employee note. Optional unless the type has `requires_note` (§5.1). |
| `decided_by` | string(64), nullable | Manager or HR user id who made the last decision. |
| `decided_at` | datetime, nullable | |
| `decision_comment` | text, nullable | Rejection reason / approval note. |
| `escalated` | boolean, default false | True once auto-escalated to HR (§5.4). |
| `supersedes_id` | bigint, nullable | For the edit workflow: points to the request this one replaces (§5.3). |
| `created_at` | datetime | |
| `updated_at` | datetime | |

Indexes: `(employee_uid, status)`, `(manager_uid, status)`, `(start_date, end_date)`,
`(type_id)`, `(status, created_at)` (escalation/reminder scans and the HR queue) and
`(supersedes_id)` (the supersedes chain is read inside every edit and approval).

### 3.2 `absence_leave_types`

Configurable leave types. Seeded with defaults on install; HR/admin can add/edit.

| Column | Type | Notes |
|--------|------|-------|
| `id` | int, PK, autoincrement | |
| `key` | string(32), unique | Machine key, e.g. `annual`, `sick`, `unpaid`, `special`. |
| `label` | string(128) | Display name (translatable via l10n key where seeded). |
| `color` | string(7) | Hex color for chips, calendar events and ring segments. |
| `icon` | string(16) | Emoji shown alongside the label (🌴 annual, 🤒 sick, …), used across chips/calendar/widget (§15.4). |
| `counts_against_balance` | boolean | Annual/paid = true; sick/unpaid/special configurable. |
| `requires_approval` | boolean | When `false` → auto-approved & recorded on submit (§4.1). |
| `requires_note` | boolean | e.g. sick leave beyond N days requires a note. |
| `requires_replacement` | boolean, default false | When `true`, the employee **must** nominate a replacement colleague (§5.1). Annual/unpaid/special = true. |
| `employee_requestable` | boolean, default true | When `false`, employees **cannot self-request** this type; only HR records it, on an employee's behalf (§5.6). Sick leave = false. |
| `enabled` | boolean, default true | Soft-disable instead of delete. |
| `sort_order` | int | |

**Seeded defaults:**

| key | label | counts_against_balance | requires_approval | requires_note | requires_replacement | employee_requestable |
|-----|-------|------------------------|-------------------|---------------|----------------------|----------------------|
| `annual` | Vacation | true | true | false | true | true |
| `sick` | Sick leave | false | false | false | false | **false** (HR-recorded) |
| `unpaid` | Unpaid leave | false | true | false | true | true |
| `special` | Special leave | false | true | false | true | true |
| `compensatory` | Compensatory day off | false | true | **true** | false | true |

`compensatory` is time given back for extra days worked (an event, a company week, a
part-timer's extra days): the required note says what it makes up for. Unlike the
others it is also seeded on updates, once, if no type has that key, so existing
installations get it; HR can rename or disable it.

The `hr_only` flag (§5.7) marks a type as confidential: recorded by HR and
visible only to HR. Seeded confidential types, each under the parent HR picks it
from in the Record absence dialog (§5.7):

| key | label | parent |
|-----|-------|--------|
| `doctors_note` | Doctor's note | `sick` |
| `child_sick` | Child sick leave | `sick` |
| `work_prohibition` | Work prohibition (pregnancy) | `sick` |
| `maternity` | Maternity leave | `family` |
| `parental` | Parental leave | `family` |
| `caregiver` | Caregiver leave | `family` |

The work prohibition is the ban on working during pregnancy only: it is seeded
with 🤰 and a description that says so, which HR can reword like any other.
Installations from before get both where the type still has its seeded name,
icon or no description, once.

`family` (*Family leave*, 👪) is the second parent and takes sick leave's flags:
HR-recorded, no approval, no note, no replacement, not against the balance, and
not `hr_only`, so the person and their manager see "Family leave" where they
would see "Sick leave"; colleagues see "Absent" (§8). These seven are added idempotently on update too (`SeedConfidentialLeaveTypes`),
so existing installations receive them without touching HR customisations.

The `annual` type was seeded as "Annual leave" until 1.0.0-beta.11; the
`Version1030…` migration renames it "Vacation", the word colleagues see for it
(§8), where it still has that name. A name HR chose stays.

The parent is no column: `LeaveType::getParentKey()` maps the seeded keys above,
any other `hr_only` type HR adds sits under `sick`, and a type that is not
`hr_only` (or is `sick` or `family` itself) has none. The API sends it as
`parentKey` on every type, so the client holds no list of its own.

### 3.3 Granularity

**Whole dates, full days only.** A leave runs from one date to another: there are
no hours, no half days and no morning or afternoon marker. Its `working_days` count
is entered by hand as a whole number, and entitlements (base days, carry-over,
adjustments), the default vacation days and the carry-over limit are whole numbers
too. The server refuses any other value, it never rounds. The columns stay
`decimal(5,1)`: a half day stored before this rule stays as it is, still displays,
and an edit that leaves it unchanged is accepted.

### 3.4 `absence_entitlements`

Yearly leave entitlement (quota) per employee. Balance tracking is **full**:
entitlement + used + remaining + carry-over.

| Column | Type | Notes |
|--------|------|-------|
| `id` | bigint, PK | |
| `employee_uid` | string(64), indexed | |
| `year` | int, indexed | Calendar year. |
| `type_id` | int, FK | Entitlement is per leave-type-that-counts (primarily `annual`). |
| `base_days` | decimal(5,1) | Annual allotment for that year. |
| `carry_over_days` | decimal(5,1), default 0 | Carried from previous year (§6.2). |
| `manual_adjustment` | decimal(5,1), default 0 | HR correction (+/−). Its required note goes to the entitlement history (§3.7b). |
| `created_at` / `updated_at` | datetime | |

Unique constraint: `(employee_uid, year, type_id)`.

**Balance formula** (computed, not stored):

```
entitlement = base_days + carry_over_days + manual_adjustment
used        = Σ working_days of requests in that year+type with status ∈ {APPROVED}
pending     = Σ working_days of requests in that year+type with status ∈ {PENDING, ESCALATED}
remaining   = entitlement − used
available   = entitlement − used − pending   (what the employee can still safely book)
```

A request that runs over New Year takes what is left of the year it starts in, and
the rest from the next year: `available` of that year before the request, never less
than 0, stays there, the remaining days count in the next year, in the same bucket
(used or pending). The days are one number (§7), so this is the share the balance can
make without knowing which day falls where; it is computed each time, so it follows
later changes to either year. Requests are taken in date order, so days moved into a
year count there before that year's own leave over the next New Year. The rollover
carries over what the first year keeps (§6.2), and the moved days are the first days
of the next year, so they use its carried-over days before they expire. Only counting
types are shared; any other leave stays in the year it starts in.

### 3.5 `absence_holidays`

The public holidays HR maintains by hand (§7.2): `region` (a country `DE`, a
subdivision `DE-BY`, or `*` for everywhere), `date`, `label`, and `recurring` for a day
that repeats every year from its own year on. `year` is unused. One row per region and
date. Rows left from the earlier public holidays feature keep their old region (`default`)
and show up for HR to clean up.

### 3.6 `absence_comments` (optional but recommended)

Threaded comments on a request (employee ↔ manager ↔ HR discussion).

| Column | Type |
|--------|------|
| `id` | bigint PK |
| `request_id` | bigint FK, indexed |
| `author_uid` | string(64) |
| `body` | text |
| `created_at` | datetime |
| `confidential` | boolean, nullable, default false |

`confidential` is set when the comment is written on a request of a confidential
type: it is then shown to HR alone, for good (§5.7).

`absence_comment_mails` queues the comment e-mails (§11): one row per comment and
recipient (`comment_id`, `request_id`, `recipient_uid`), deleted once mailed. It holds
ids only; a purged user's rows go with their data (§17).

### 3.7 `absence_request_events` (history timeline)

An immutable, append-only audit trail *per request*, surfaced in the request's
History tab (§15.1) so the employee, line manager and HR can all see exactly what
happened and when. One row is written for every meaningful transition. The free
text in it (reasons, import notes, decision comments and comments) is for HR
alone: everyone else reads the entry without it.

| Column | Type | Notes |
|--------|------|-------|
| `id` | bigint, PK | |
| `request_id` | bigint FK, indexed | The request this event belongs to. |
| `actor_uid` | string(64), nullable | Who performed the action; the literal `system` for automated events (e.g. escalation), null for an import from occ and once the actor's account is deleted (§17). |
| `event_type` | string(32) | Machine key: `request_created`, `request_updated`, `request_edited_superseding`, `request_hr_edited`, `withdrawal_requested`, `request_cancelled`, `withdrawal_approved`, `request_approved`, `request_rejected`, `withdrawal_rejected`, `request_escalated`, `comment_added`, `request_imported` (§6.5). |
| `detail` | text, nullable | Human-readable extra, without free text. For an edit this is the **difference**, not the result: `Working days 3 → 5 (+2); Reason changed`. Recording only the resulting state cannot answer what anybody opens the history to ask (what changed and by how much), and a day count means nothing without the number it replaced. On creation it carries the type, dates and day count, since the request itself only ever shows its *current* state. A reason change reads `Reason added`, `Reason changed` or `Reason cleared`; a comment or a decision comment leaves it null. |
| `hr_detail` | text, nullable | The same entry with its free text, served to HR instead of `detail`: `Working days 3 → 5 (+2); Reason “Wedding” → “Wedding (extended)”`, the reason on creation (`… · Reason: “…” · …`), the note of imported leave (`… · Note: “…” · …`), the comment or decision comment itself. Null when the entry has none. Deleting an account clears it on the `comment_added` entries the person wrote on other people's requests, whose comments go with the account (§17). |
| `created_at` | datetime | |
| `confidential` | boolean, nullable, default false | Set when the entry is written on a request of a confidential type, and on the edit that moves a request away from one. Such an entry is shown to HR alone, for good (§5.7). |

Events are written by the same `audit()` path that emits the server-log entry (§11),
so history, server log and activity stay in sync from a single call site. History
writes are best-effort — a failure never blocks the workflow.

### 3.7b `absence_ent_events` (entitlement history)

The same idea for entitlements, which had no timeline at all: §3.7 is keyed on
`request_id`, and an entitlement belongs to no request, so an adjustment left only a
server-log line and an activity entry reading "Leave balance of X was adjusted" —
with neither the amount nor the reason. Worse, the note HR is *required* to give
when adjusting was stored on the entitlement row, displayed nowhere, and overwritten
by the next adjustment.

| Column | Type | Notes |
|--------|------|-------|
| `id` | bigint, PK | |
| `entitlement_id` | bigint, indexed | The entitlement this change belongs to. |
| `employee_uid` | string(64), indexed | Denormalised from the entitlement so the GDPR purge (§17) and per-person views need no join to a row that is about to be deleted. |
| `actor_uid` | string(64), nullable | Who made the change; `system` for the year rollover and the carry-over expiry, null from occ and once the actor's account is deleted (§17). |
| `field` | string(32) | `base_days`, `carry_over_days` or `manual_adjustment`. |
| `old_value` / `new_value` | float | The figure before and after; the delta is derived. |
| `note` | text, nullable | The reason given, attached to every figure that save touched. |
| `created_at` | datetime | |

**One row per changed figure, not per save,** so "+2 days for the wedding" reads on
its own. A save that moves nothing writes nothing. Surfaced in the entitlement
editor in HR → Balances, and carried into the activity entry so it says what
changed rather than only that something did. Best-effort, like §3.7: an unwritable
history must not cost HR the adjustment they just made.

### 3.8 Attachments

Files on a leave request — the doctor's note above all. Metadata lives in
`absence_attachments` (id, request_id, uploader_uid, name, mime, size,
created_at); the bytes live in the app's **appdata** storage, keyed by the
row id, never in anybody's Files — a document in a user's home could be
renamed, shared or deleted underneath the record, and its visibility could
not be governed by this app.

Visibility is deliberately narrower than `canView()`: **HR and the employee
only** — the manager reads the request, not the medical documents on it. On
sick leave the manager is told whether a file was provided to HR (§5.6). On
confidential requests (§5.7) even the employee sees none. Upload: HR always;
the employee on their own non-terminal, non-confidential request (which
includes HR-recorded sick leave — exactly where a doctor's note belongs).
Delete: HR, or the uploader while they still see the request and it is not
in a terminal state. Limits: 10 MB per file, 10 files per request, and 200 MB
of stored files per employee: the sizes recorded for the attachments on all
their requests are summed, whoever uploaded them, and an upload that would go
past 200 MB is refused with a validation error naming the limit. The cap is a
constant, not a setting: the bytes sit in app data, outside any user quota.

**Types.** A note or certificate is a PDF or a picture: the server tells the
type from the content (`IMimeTypeDetector::detectString`), never from the
browser's word or the file name, and takes only PDF, JPEG, PNG, HEIC/HEIF and
WebP. Anything else (a web page, an SVG picture, an office document with
macros) is refused with a validation error that names the types it takes, so
that nothing that runs code reaches HR as a "doctor's note". The detected type
is what `mime` stores, and a name whose extension does not fit it gets the
type's extension added (`note.html` with PDF content becomes `note.html.pdf`),
so the downloaded file opens as what it is. A download is served with the type
of its content too, and the name fitted the same way; a file of any other type,
which only an upload from before the check can be, downloads as
`application/octet-stream` under its name. The download is always
`Content-Disposition: attachment` with `nosniff`. The upload buttons offer the
same types (`accept`), and the request's one names them next to the size limit.

Attachments never appear in the request-history timeline (it is
manager-visible); adds and removals go to the admin audit log (§11). The GDPR
purge removes rows and bytes, each file before its row: a file that cannot be
deleted keeps its row and stops the purge, which is retried (§17). Removing one
attachment keeps it the same way. `uploader_uid` is null once the uploader's
account is deleted. API: §14.

**Encrypted at rest.** Server-side encryption never covers appdata
(`server/lib/private/Encryption/Util.php`), so the app encrypts the bytes with
`OCP\Security\ICrypto` without a password: keyed on the `secret` of
`config.php`, AES-CBC with an HMAC-SHA512, stored hex-encoded under
`<id>.enc`, about twice the size. The limits above count the size of the
upload, not of what is stored. Only the ciphertext is passed to the storage
calls, so a trace of their exceptions never holds the document. A download
decrypts it; a file that fails the HMAC (changed on disk, or a changed
`secret`) is refused with a 404 "This attachment can no longer be read" and
an error in the log, with the attachment id. Changing the `secret` makes every
attachment unreadable. It protects storage and backups without `config.php`,
not against whoever can read `config.php` too.

A column `encrypted` (`Version1022…`) tells the two kinds of rows apart:
files stored before are plaintext under `<id>` until `EncryptAttachmentsJob`
(every 5 minutes, up to 1000 files a run, in id order) encrypts them. Per
file it writes `<id>.enc`, reads it back and compares, deletes `<id>`, then
sets the flag. An interrupted run loses nothing: the next one starts again
from the plaintext, or only sets the flag when the plaintext is already gone
(until then a download of that file answers 404).
A file that fails is logged and tried again on the next run. The flag, rather
than a header in the file, decides how a file is read, so no plaintext file
can pass for an encrypted one, and the job finds its work with one query.
Deleting an attachment removes both names.

### 3.9 Which "today" applies (`ClockService`)

Leave is stored as **dates**, not instants: `start_date` and `end_date` are the days
the employee typed on a calendar. Comparing them against "now" therefore needs a *day
boundary*, and a day boundary only exists relative to a timezone.

Nextcloud pins PHP's default timezone to UTC for the whole request, so a bare
`date('Y-m-d')` answers in UTC wherever anybody is. For a timestamp that is correct.
For a day boundary it is a bug: at 09:00 on 2 January in Auckland it is still
1 January in UTC, so an employee booking leave for today would be told it "is
entirely in the past" for a day that has not finished where they live. Berlin has the
same fault in the other direction for the last hour of every day.

Which boundary is right depends on **who is asking**, so `ClockService` exposes the
two separately rather than one ambiguous `today()`, and every caller has to choose:

| | Used for | Examples |
|---|---|---|
| `userToday()` / `userYear()` | anything an employee sees or is judged against, in *their* timezone | the "not entirely in the past" validation (§5.1), the dashboard widget's upcoming leave, the default year for balances, reports and exports |
| `serverToday()` / `serverYear()` | company-wide policy and background jobs, where there is no user to ask | short-notice measurement (§8), carry-over expiry and the year rollover (§6.2, §9) |
| `now()` | stored timestamp columns (`created_at`, `decided_at`, …) | deliberately UTC — a timestamp records *when* something happened, which is the same moment for everyone |

Company-wide policy uses the server's clock on purpose: one request must get one
answer whether the manager, HR or the job that mails them is asking, and a warning
that changed depending on the reader's timezone would be worse than no warning.

The instant itself comes from `ITimeFactory` so tests can pin it — `new \DateTime()`
cannot be frozen.

---

## 4. Request Status State Machine

```
                 ┌─────────────────────────────────────────────┐
                 │                                             │
  (create) ──▶ PENDING ──approve──▶ APPROVED ──withdraw req──▶ WITHDRAWAL_PENDING
                 │  │                   │                        │
       employee  │  │ auto-escalate     │ manager/HR approves    │
       cancels   │  │ (timeout §5.4)    │ withdrawal             ▼
                 ▼  ▼                   │                     CANCELLED
             CANCELLED  ESCALATED ──────┘ (balance restored)
                 ▲          │
                 │          ├─approve──▶ APPROVED
     manager/HR  │          └─reject───▶ REJECTED
     rejects ────┴──────────────────────▶ REJECTED
```

**Status enum values:** `PENDING`, `ESCALATED`, `APPROVED`, `REJECTED`,
`CANCELLED`, `WITHDRAWAL_PENDING`.

### 4.1 Auto-approval

If the leave type has `requires_approval = false`, a created request goes straight to
`APPROVED` (recorded, not routed). It still fires activity and appears in calendars and
stats, and can be cancelled/edited/adjusted afterwards. Note that sick leave combines
this with `employee_requestable = false`, so in practice it is **only ever created by
HR** on an employee's behalf (§5.6) — employees don't self-record it.

### 4.2 Balance effects

- `PENDING` / `ESCALATED` / `WITHDRAWAL_PENDING`: counts toward **pending** (reduces `available`, not `remaining`).
- `APPROVED`: counts toward **used** (reduces `remaining`).
- `REJECTED` / `CANCELLED`: no balance effect; if it was previously approved, the
  used days are released back.

---

## 5. Workflows

### 5.1 Employee applies for leave

1. Employee opens **New request**, picks a leave type, start & end date, optional reason.
2. Employee **enters the number of working days** manually (§7) — a required field. The
   dialog shows the impact on their balance (`available` before/after) from the entered
   number. Warn — do not block — if `available` would go negative (HR may still allow it;
   unpaid/special don't count).
3. **Replacement (mandatory for `requires_replacement` types).** For annual, unpaid and
   special leave the employee **must** nominate a **replacement** — a colleague who
   covers for them. The UI is a **user picker over the whole organisation**
   (`NcSelect` + `GET /api/v1/employees/search`), excluding the employee themselves. Submit
   is blocked until one is chosen. Sick leave (HR-recorded) needs none.

   Before anything is typed the picker offers the **teammates** of the person whose
   absence it is (`GET /api/v1/employees/teammates`): the colleagues chosen as replacement
   before come first, then who shares their manager, the manager, and their direct
   reports, by name. Employees only, never the person themselves, nobody twice.
   Anybody may ask for their own teammates, HR for any employee's (HR mode).
   Once a replacement and both dates are set, the dialog asks whether that colleague
   is off on any of those days (`GET /api/v1/employees/{uid}/away`, debounced like the
   coverage note) and if so warns "*{name} is off on some of these days.*" without
   saying which days or what leave. It counts only what the caller sees elsewhere:
   HR and the colleague's teammates as above are told of leave pending, escalated,
   approved or awaiting withdrawal, as on their timeline (§8); every other employee
   only of leave in force (approved or awaiting withdrawal), and only while the team
   calendar is shared, that is switched on and the app set up (§10, §12). Anybody
   else, and anybody asking about somebody who is no employee, gets `{away: null}`
   and no warning. It is a warning only: saving is never blocked by it.

   **The requirement is on the employee, not on the record.** It exists because somebody
   arranging their own leave knows who can cover and is asked to sort it out before
   going. When HR records or corrects an absence *for somebody else* (§5.5, §5.6) they
   are stating a fact, often after the event, and cannot nominate cover on that person's
   behalf — so there the field is offered but never demanded, and reads "Who is the
   replacement?" rather than "Who covers for you?". HR recording their *own* absence
   gets the self-service wording and requirement, since it is their leave.

   **Several replacements.** Once a replacement is picked, "*Add a replacement*" adds
   a row: a colleague and the day they take over ("From"). Each covers from their day
   to the day before the next one takes over, the first from the first day of the leave,
   the last to its last day. Each day falls after the one before and no later than the
   last day of the leave, and two rows in a row hold different people. The away warning
   checks each on their own days. They are stored in `absence_replacements` (request,
   person, first and last day), so that a change of dates moves their days with it; the
   API takes and lists them as `replacements` (`uid`, `firstDay`) and keeps
   `replacementUid` for one covering it all, or the first. Each is told of the days they
   cover, and the out-of-office names the one covering that day (§10.1).

   Who may be named is *not* conditional: a replacement must be an employee (not a
   guest, §2.2) and not the person being covered for, whether or not the type demands
   one.
4. On submit, backend:
   - Validates dates (`start ≤ end`, not entirely in the past — in the *employee's*
     timezone, §3.9 — unless HR, not
     overlapping an existing non-terminal request for the same user — reject overlap
     with a clear error). Dates are real `YYYY-MM-DD` dates between 2000 and 2100,
     at most 366 days from start to end, 3660 when HR records the leave.
   - Enforces `requires_note` (a non-blank `reason`, nothing else counts, and HR
     recording or editing needs it too), **`requires_replacement`** (the `replacement_uid` must be
     present, a valid user, and not the employee), and that **`working_days` is a positive
     number** — all 422 otherwise. `working_days` is stored as entered, not recomputed.
   - Resolves `manager_uid` (§2.1).
   - Creates the request as `PENDING` (or `APPROVED` if auto-approve, §4.1; or
     `ESCALATED` if no manager, §2.1).
   - Fires notification + email + activity to the manager (or HR if escalated).

**Replacement notifications (§8).** When the request becomes **APPROVED**, the
replacement is informed with a **push notification** ("You are covering for {employee}
…"). When an approved request is later **cancelled/withdrawn**, the replacement is
notified they no longer need to cover. Editing a request re-validates the replacement;
HR can change it via the HR edit path.

### 5.2 Manager reviews

- Manager sees a queue of pending requests from direct reports.
- When opening a request, the manager sees a **coverage panel** (§8): who else on
  the team is off during the requested dates, and a conflict warning if the overlap
  exceeds the configured threshold.
- Manager **approves** (optional note) or **rejects** (comment required).
- Decision fires notification + email + activity to the employee. Balance updates per §4.2.

### 5.3 Employee edits / cancels (full edit workflow)

- **Pending request:** employee may edit fields or cancel outright. Editing a
  pending request updates it in place and re-notifies the manager, after
  dismissing the notification of the version it replaces.
- **Approved request — edit:** employee submits an edit; this creates a **new**
  request (`supersedes_id` → original) in `PENDING`, and the original stays
  `APPROVED` until the new one is approved. Like a new request, the edit starts
  `ESCALATED` when there is no manager (§2.1) or the manager is away today
  (§5.4a). On approval of the superseding request,
  the original transitions to `CANCELLED` and balance is recomputed. On rejection,
  the superseding request becomes `REJECTED` and the original remains `APPROVED`.
  **Only one edit may be in flight per approved request:** while a superseding
  request is non-terminal, further edit attempts on the original are rejected
  (409) — otherwise two edits could both be approved and overlap.
- **Approved request — only who covers changes:** when the edit keeps the type,
  the dates, the working days and the reason, it changes the replacements in
  place and the leave stays `APPROVED`: nothing the manager decided changes.
  Whoever stops covering and whoever starts are told. Refused (409) while an edit
  is in flight, like any other edit.
- **Approved request — withdraw:** employee requests withdrawal → status
  `WITHDRAWAL_PENDING`; manager/HR must approve the withdrawal. On approval →
  `CANCELLED` (balance restored); on rejection → back to `APPROVED`.
  **Not while an edit is in flight** (409, same rule as above and for the same
  reason): the edit excludes the original from its overlap check as part of the
  supersedes chain, so an original sitting in `WITHDRAWAL_PENDING` when the edit is
  approved would leave both in force — the same leave counted twice, and a declined
  withdrawal would put two overlapping `APPROVED` requests on the same dates. Cancel
  the edit first, then withdraw. Correspondingly, retiring a superseded request
  treats `WITHDRAWAL_PENDING` as still in force, so rows written before this rule
  still retire cleanly.
- **A leave type disabled since:** an edit keeps the request's own type, whether
  it sends `typeId` unchanged or leaves it out. Moving the request to a disabled
  type is refused (422).
- **Cancellation of any non-terminal request** restores pending/used balance.
- **Asked once, in place.** Neither a cancel nor a withdrawal can be taken back: a
  cancelled request has to be sent again and wait for approval, and a withdrawal waits
  for a decision. So the sidebar's cancel button first asks in a confirmation
  dialog (`showConfirmation` from `@nextcloud/dialogs`): "Cancel this request? Your manager is told." for a
  pending one, "Withdraw this leave? Your manager is asked to agree, and it stays booked
  until then." for approved leave. HR's outright cancel (§5.6) is confirmed the same way,
  naming the employee. Once it went through, the sidebar stays on the request: the
  status chip and stepper show the new status, a muted line says what happened
  ("Cancelled. Your manager is told.", "Withdrawal requested. …"), and the lists behind
  it reload. No toast, like decisions (§15.5).

### 5.4 Escalation (manager non-response)

- Background job (§9) scans `PENDING` requests older than the configured
  **escalation window** (admin setting, default 3 working days since creation with
  no decision).
- Such requests are marked `ESCALATED` (`escalated = true`), and HR is notified
  (notification + email + activity), except the HR member the request is about.
  HR can then approve/reject on the manager's behalf.
- **Race-safe:** the job picks its candidates from a list read moments earlier, and a
  manager may decide one of them in between. The flip is therefore a single conditional
  `UPDATE … WHERE status = 'PENDING'` (`LeaveRequestMapper::markEscalated()`), never an
  entity write-back — so a fresh decision cannot be clobbered back to `ESCALATED`, and
  nobody is notified about an escalation that did not happen.
- Requests with no manager (§2.1) start life effectively escalated and are surfaced
  in the HR queue immediately.

#### 5.4a Manager-absence awareness

The app knows when the decider is away — it manages their leave too:

- **At submission:** if the assigned manager has an *approved* absence covering
  today (server calendar), the request, or the edit of approved leave (§5.3), is
  created `ESCALATED` straight away,
  with the history saying so ("Manager is away — routed to HR"). Waiting the
  full window to tell HR what the app already knows would only delay the answer.
- **Hourly:** the escalation job additionally escalates pending requests whose
  manager is away today *and* stays away beyond that request's own escalation
  deadline (created + window, working days) — they cannot possibly decide in
  time. Both paths use the race-safe conditional flip (§5.4), so a manager
  deciding at that very second is never clobbered.
- Deliberately **not** given to the manager's replacement: deciding leave means
  reading reasons and balances, and covering someone's duties does not come
  with that. HR decides, as for every escalation.

### 5.5 HR override

- HR can approve/reject/cancel **any** request regardless of state, edit dates,
  adjust `working_days`, and edit any balance/entitlement (with an audit note).
- Cancelling approved leave also cancels an edit of it still awaiting a decision
  (§5.3), in the same transaction, with its own history entry, and takes back the
  decider's notification. Approving that edit later would otherwise bring the
  cancelled leave back. The same holds when a withdrawal is approved.
- HR edits a request in place while it is open (`PENDING`, `ESCALATED`, `APPROVED`,
  `WITHDRAWAL_PENDING`). A `REJECTED` or `CANCELLED` request is closed: editing it
  is a 409. The edit is applied to the row as it is under the employee lock, so one
  that crosses a cancellation or a decision is a 409 too. `requires_note` (§5.1)
  holds for the result of an HR edit.
- All HR overrides are recorded in activity and `decision_comment` / the entitlement history (§3.7b).
- **Not their own leave.** An HR member's own leave needs a second person, like
  everybody's. They cannot approve or reject their own request
  (`PermissionService::canDecide`), change an absence they recorded for
  themselves into a type that employees request (§5.6), or import their own
  leave (§6.5).
- **Not their own entitlement.** Nobody changes their own base days, carry-over
  or adjustments through the API (403, "Somebody else from HR has to change your
  own entitlement."), nor their own vacation days in the employees JSON (§6.5).
  A bulk change and handing on a changed default (§6.1) leave the actor's own
  entitlement out and answer `ownSkipped: true`. occ has no actor and changes
  every entitlement. On their own row and profile, the employee editor (§13) has
  no leave days form and says "Somebody else from HR changes your own days."

### 5.6 HR-recorded leave (e.g. sick leave)

Some leave types have **no approval workflow** and are **not self-requested** by
employees — sick leave is the canonical example (`employee_requestable = false`).

- **Employees never request it.** They notify HR through their normal channel
  (out of band); the type does not appear in the employee's "New request" type picker.
- **Unless they may report their own sick leave.** With the HR setting
  `sick_self_report` on (off by default), an employee may create sick leave
  (`key = 'sick'`) or one of its categories that is not `hr_only` (§5.7) for themselves. It is booked straight to `APPROVED` with
  `decided_by` = the employee, like any non-requestable type. It may start up to
  `sick_report_days_back` days before today (2 by default; 0 = today and later),
  older days stay with HR. The employee's line manager and every HR member except
  the employee are notified and e-mailed at once that the person reported sick
  leave, with the dates and the message the employee left; HR alone is told when
  there is no line manager. Other HR-recorded types stay HR's, setting or not.
- **A line manager records the sick leave of their reports** (same setting): the
  person's current line manager may create sick leave, or a category the person
  may see (§5.7), with `employeeUid` set to one of their direct reports, as far
  back as HR may. HR is notified and e-mailed. A count of working days left out
  of sick leave is made on the server, from the person's working weekdays and
  public holidays. Attachments stay with the person and HR (§3.8): the manager
  records the sick leave, not the doctor's note.
- **The doctor's note is required, and can come later.** Reporting their own
  sick leave, the person picks "I already have my doctor's note", which then
  needs the file, or "I will provide it later", which tells them it is still
  required. Nothing is enforced beyond that. A day after sick leave was reported
  or recorded by the person or their manager, if no file is attached, the person
  is reminded once to add it (an hourly job, from where its last run stopped, at
  most 7 days back; the first run only starts counting). Not for sick leave HR
  recorded, nor confidential categories. Adding the file dismisses the reminder.
  The manager never opens the note, but sees whether it was provided to HR: on
  the request ("Doctor's note: Provided to HR" or "Not yet provided to HR") and
  in the list of who is off sick today.
- **The manager and HR hear of every change to sick leave** once it is
  reported: when it is extended or HR moves its days or changes its type
  ("Sick leave of … changed"), when it is cancelled, and when the doctor's
  note comes ("… provided their doctor's note", never the file). The person
  being back has its own notice. Each goes to the person's line manager today
  and to HR, never to the person or to whoever made the change; on a
  confidential category to HR alone. The open-ended end moving to today each
  day tells nobody.
- **"I'm back" is only for sick leave with no end date.** The person, their
  manager or HR say the first day back, and the sick leave ends the day before.
  Sick leave with an end date ends on its own; if it was shorter, HR corrects it.
- **Sick leave takes its days from vacation it falls on.** Whoever records sick
  leave (or one of its categories) over leave that counts against a balance,
  that leave is shortened, split around the sick days (the rest booked as a new
  request in the same status), or cancelled when the sick days cover all of it,
  and its working days are counted again, which gives the days back to the
  balance. Each change is in the history ("Shortened by sick leave", "Replaced
  by sick leave", "Rest of a leave split by sick leave"). The same goes for the
  days sick leave grows by: when it is extended, or its open end moves on to
  today and runs into a vacation, the vacation gives up those days. Other
  leave on those days still refuses the sick leave, and so does leave with an
  edit or a withdrawal waiting for approval; open-ended sick leave then stays
  where it is until that is settled. Leave that is itself still waiting for
  approval gives its days the same way. The days it took are kept as cancelled
  leave tied to the sick leave (`taken_by_id`), with the status they had
  (`taken_status`) and, when they were cut out of a longer leave, that request
  (`taken_from_id`): if the sick leave is cancelled, for instance because it
  turns out not to be valid, they are vacation again ("Vacation again" in their
  history) and the person does not keep the days. They come back in the status
  they had: approved days approved, days that were waiting for approval
  waiting again. Those are asked for as a new request: the escalation window
  (§5.4) starts again that day, and the current line manager is asked, or HR
  for escalated leave, without a manager, or when the manager is away until
  after the leave starts (§5.4a). Days other leave covers by then stay
  cancelled, and so do days whose request was rejected or cancelled since (an
  approved edit that replaced it keeps it booked).
- **Long sick leave.** Once a day, HR and the person's line manager are told
  when the calendar days of plain sick leave (`key = 'sick'`) within the last 12
  months reach `sick_alert_weeks` weeks (6 by default, 0 = never), once a year
  per person (`sick_alerted_on`, user config). In some countries a
  return-to-work talk is due then.
- **Expected back.** The line manager (HR when there is none) hears "… is
  expected back today" on the person's first working day after the sick leave
  that no other leave covers: not on a weekend, a public holiday or a day off of
  their contract, and not while more sick leave, vacation or a request waiting
  for a decision follows. Sick leave followed by more sick leave tells once, at
  the end of the last. Sick leave that ended over 60 days ago tells nobody.
- **HR records it on the employee's behalf.** A `create` call may include an
  `employeeUid`; only HR may set it. The `PermissionService` rejects (403) any attempt
  by a non-HR user to record on behalf of someone else, or to create a
  non-`employee_requestable` type.
- **Booked directly to `APPROVED`** with no manager routing — non-requestable types,
  auto-approve types (`requires_approval = false`), and *any* HR-on-behalf creation are
  recorded straight to approved (`decided_by = the HR user`, `decided_at = now`).
- **Fully visible & on the calendar.** Because it is approved, it appears for the
  employee (My leave), their line manager (Team) and HR (overview), counts in stats, and
  shows in the personal and team **CalDAV** calendars exactly like any approved leave
  (§10). Sick leave does not count against the balance (`counts_against_balance = false`).
- **The line manager is told.** When HR records leave for somebody else, that person's
  current line manager (§2.1) gets a notification and an e-mail saying who is absent
  and from when to when. It never names the leave type or the reason, for any type,
  so a confidential one (§5.7) does not stand out. Nobody is told when there is no
  line manager, when the manager's account is disabled, or when the manager is the
  HR member who recorded it. The leave import (§6.5) does not send it. A later HR
  edit of the dates sends no new message; a cancellation removes the notification.
- Recorded via a dedicated **"Record absence"** HR action in the UI (§14.2) with an
  employee search + date range + type; history/audit note the entry as "Recorded by HR".
- **Only HR can edit or cancel it.** For an HR-recorded type, `PermissionService::canModify`
  returns false for the employee (owner) — so the employee sees no Edit/Cancel controls
  and the API rejects such attempts; only HR may change it (§17).
- **An HR member's own record.** An HR member records an absence of such a type
  for themselves like for anybody else, and corrects it. What they cannot do is
  change its type to one that employees request: the edit keeps the record
  `APPROVED`, and nobody decides their own leave (§5.5). The API answers 403,
  and somebody else from HR can make that change.
- **Leave that is already over.** Only HR may enter leave that ended before today
  (an employee is told they cannot request leave entirely in the past). It is a
  correction of the record, not a request: it is booked `APPROVED` at once, of any
  type and for anybody, HR's own included, needs no replacement, and sends no
  notification or email to anyone (no HR team, no manager, no replacement). It
  shows in the activity stream and the request history like any record.
- **Correcting a record.** HR reaches individual records through the **Absences**
  view (§15.2) — or by selecting one in *Who's off* / the *Sick leave* drilldown — and
  edits or cancels it from the standard detail sidebar. There is **no delete**: a wrong
  entry is cancelled (`CANCELLED`), so the row and its history stay intact for the audit
  trail (§17). HR's cancel skips the withdrawal step and applies immediately (§5.5).
- **"Recorded", not "Approved".** Since approval isn't a concept for HR-recorded leave,
  the status chip reads **Recorded** and the approval **progress stepper** is hidden when
  such a request is `APPROVED` (a cancelled one still shows its status). Every row of a
  list carries a chip, so these rows look like the others. The leave-type chip (e.g.
  "🤒 Sick leave") still identifies it.

---

### 5.7 Confidential leave types (HR-only visibility)

Some absence categories are nobody's business but HR's: **maternity leave**,
**parental leave** and **caregiver leave** are seeded (§3.2), flagged `hr_only`. HR can add, rename or disable such
types like any other; the API refuses an `hr_only` type that is self-requestable
(the invariant is what makes the visibility rules below coherent).

The categories of sick leave, **child sick leave**, a **medical work prohibition**
(Beschäftigungsverbot) and a **doctor's note**, are seeded too, nested under sick
leave, and confidential at a second level: not `hr_only`, so the person and their
line manager see the category besides HR, and nobody else does (colleagues and
other managers see "Absent", §8). The person may report them like sick leave
(§5.6). They used to be `hr_only`; what was written while they were stays with
HR. HR can flag one `hr_only` again, and it follows the rules below.

Rules, enforced server-side at every surface:

- **Recorded by HR only** — `hr_only` implies `employee_requestable = false`,
  so the existing §5.6 machinery applies: booked straight to `APPROVED`, no
  approval workflow, HR-only edit and cancel paths.
- **The category is visible to HR alone.** Everyone else — the line manager
  *and the employee's own views* — sees the absence as a neutral "Absent":
  dates and status, no type, no reason, no notes, no comments, no history, and
  not who recorded it (`decidedBy` is null, so no `decidedByName` either).
  Withholding happens at serialization (`typeId` is nulled; the client already
  renders a null type as "Absent"), in the coverage/timeline feeds (where
  colleagues see "Absent" too, §8), in balance rows, in the dashboard widget, and in both CalDAV event
  titles (a personal calendar can be shared, so even the employee's own event
  says only "Absence"). On the profile page (§15.2) a confidential absence is
  neither the next leave nor part of the sick days, and when sick leave itself
  is confidential the sick days are not sent (`sick` is null).
- **Nothing else tells the category either**: for non-HR the `typeId` list
  filter ignores confidential types (filtering on one returns nothing), only
  HR comments on a confidential absence, the manager's dashboard section lists
  only requests they can decide, and the history text (§3.7) records a
  confidential type as "Absent", so it stays neutral if the request or the
  type is reclassified later.
- **What was written while a request was confidential stays with HR.** Every
  history entry (§3.7) and comment (§3.6) carries a `confidential` flag, set
  when it is written from the request's type at that moment. An edit that
  changes the type is flagged when either the old or the new type is
  confidential, as its text names the change. Non-HR
  viewers never get flagged rows, whatever the request's type is later, be it
  after an HR edit of the request or after the type itself stopped being
  `hr_only`. Entries and comments written after the change show as usual.
  The upgrade flags the rows of every request that is confidential at that
  time. The request's own fields are not covered: its current `reason` and
  `decision_comment`, and for the employee its attachments (§3.8), follow
  the current type. HR can clear the reason in
  the edit that changes the type.
- **Presentation:** in the Record absence dialog the confidential categories do
  not appear as top-level leave types. HR picks their parent (`parentKey`, §3.2)
  and a *Category* sub-select appears: under **Sick leave** *General sick leave*
  (default), *Work prohibition (pregnancy)*, *Doctor's note*, *Child sick leave*;
  under **Family leave** *General family leave* (default), *Maternity leave*,
  *Parental leave*, *Caregiver leave*. The chosen category's type id is
  what gets stored, so everything downstream (statistics, sick-leave report,
  exports, confidentiality) still works per type, and moving a type to another
  parent changes no record. Editing a confidential record re-opens as its parent
  + its category. Should the parent not exist or be disabled, its confidential
  types fall back to being listed directly.
- **Sick figures count the type keyed `sick` only**: the sick-leave report, the
  sick days of the profile and the employees list, and the Insights ranking
  leave out every category, under sick leave and under family leave alike.
- **The type list itself is filtered**: non-HR clients never receive the
  confidential types in `GET /api/v1/leave-types` or the SPA bootstrap payload —
  the names are the sensitive part.
- **Decisions**: `canDecide()` is false for non-HR on confidential requests,
  categorically. `canView()` is deliberately *not* narrowed — the bare fact of
  the absence is already on the team timeline, so the employee and manager may
  open the (withheld) record; refusing would only turn timeline clicks into
  errors without hiding anything.
- **The bare fact stays visible everywhere it must**: overlap checks, coverage
  counts, the who's-off timelines and the team calendar all treat a
  confidential absence like any other — colleagues plan around the absence,
  not the reason.
- **Messages say no more than the app**: a notification or e-mail to anyone
  outside HR carries no reason, decision comment or comment of a declined
  withdrawal of a confidential request, and not who wrote it (§11). A manager
  is not reminded of a pending request that became confidential, as only HR
  decides it (§9). An HR edit that changes only what the employee does not
  see, the reason or one confidential type for another, publishes no activity.
- HR-only surfaces (absences list, statistics, sick-leave report with its type
  picker, exports) show confidential types in full.

---

### 5.8 The disability flag (HR-only)

HR can mark an annual-leave request as **disability-related** — the additional
statutory entitlement for employees with a recognised disability. Rules:

- **Set by HR alone**: offered in the record/edit dialog when the type is
  annual leave; the API silently ignores the field from anyone else (the
  request itself still succeeds).
- **Seen by HR alone**: serialization nulls the flag for every non-HR viewer —
  the employee's own views included. Setting or clearing it adds an entry to
  the request's history that only HR is shown; the entries the employee and
  manager read never mention it (`describeChanges()` excludes it). An HR edit
  that changes the flag and nothing else writes no other history entry and no
  activity, so neither tells them the request was edited. The logs (§11)
  record that HR edited the request, not the flag.
- The flag rides on the request row (`disability`, boolean); it does not alter
  balances or workflows.

---

## 6. Balances & Entitlements

### 6.1 Entitlement management (HR)

- HR sets `base_days` per employee per year per counting type via the HR area.
- The editor shows what the year gives and leaves once the typed base days and
  adjustment are saved. Each adjustment in the entitlement history (§3.7b) has a
  Revert that fills in the opposite adjustment, with a note naming the one it
  takes back, saved like any other.
- Bulk actions: set a default entitlement for a whole group/all employees for a
  given year (admin default in settings, §11, used to seed). All or nothing, and
  recorded in each employee's entitlement history (§3.7b) with the HR user as actor.
- **Changing the default** (§12) reaches the people without an entitlement of
  their own for the running year, such as new joiners. Two things keep it from
  surprising anyone:
  - Before the new value is stored, every past year an employee has no annual
    entitlement for gets one with the old default (from the first year with an
    entitlement or a leave on record), so the past is not recalculated.
  - The Settings page asks before the new value is stored: new employees only,
    or everyone, with the new default scaled to their contract (§6.6) from the
    running year or the next
    (`GET /api/v1/entitlements/default-preview`, `POST /api/v1/entitlements/apply-default`,
    HR or admin). The preview lists whose days would change: the stored days of
    that year, for the next year without a row the running year's base the
    rollover continues, else the default. Days that match neither the old
    default nor its share for the contract count as set by hand and start
    unticked. Cancelling saves nothing. The setting is saved first, then the
    ticked people get their new days: the server works the list out again and
    ignores anyone it does not list. A next year without a row gets one, and
    the rollover (§6.2) only fills in its carry-over. All or nothing, and
    recorded in each entitlement history.
- Without a stored entitlement, the annual type stands for the default only in a
  year the contract (§6.4) covers at least one day of. A year that ends before the
  start date or begins after the end date stands for 0 days. Stored entitlements
  count as they are.
- Manual adjustments (+/−) require a note, kept in the entitlement history (§3.7b) and
  the activity entry.
- **Vacation by year** on the profile (`GET /api/v1/employees/{uid}/vacation-history`),
  for whoever sees the balance (the person, their manager, HR), the newest year first,
  only the years HR has vacation days for: a year with leave but no stored days is left
  out rather than shown with a fallback figure nobody entered, and so is a year whose
  days are 0, which is how HR leaves out years without clean figures (in the employees
  JSON, §6.5). The balance and the rollover are unchanged:
  the base days, what was carried in and how much of it expired (§6.2), the
  adjustments, what was taken (and is waiting) and what was left. The notes of the
  adjustments are shown to HR only, as the entitlement history (§3.7b).
- The API and the CSV import (§6.3) accept the same figures: a year from 2000 to
  2100, day counts as whole numbers from -9999 to 9999 (a half day is refused, not
  rounded, §3.3), and a base that is not negative.

### 6.2a Next year's estimate

The profile and the employee editor show what the next year would give someone's
vacation if nothing else changes: the base the rollover (§6.2) continues, the stored
base of the next year when HR already set one, and what it would carry over from what
is left of the running year under the next year's rule
(`GET /api/v1/employees/{uid}/next-year`, the person, their manager and HR). Nothing
is shown when the contract ends in the running year or the account is disabled.

### 6.3 CSV import (onboarding)

`occ absence:import-entitlements <file.csv> [--year N] [--dry-run]` brings
current entitlements over from the spreadsheet every company migrates away
from. Columns (header required, order free): `user` (uid or e-mail),
`base_days`, `carry_over_days`, `adjustment` (absolute), `note`, `type`
(key, default `annual`), `year` (default: `--year`). Comma or semicolon
separated (German Excel), BOM tolerated. **All-or-nothing:** every broken
row is reported and nothing is written — half an imported company is the
worst outcome of a typo. Quoted fields may span lines. A row with more or
fewer fields than the header is broken, and so is a second row for the same
user, type and year. The rows are listed with the name and uid of the account
each resolved to, so HR sees who an e-mail address matched. Writes go through
`EntitlementService`, so the entitlement history records the import like any
HR edit.

### 6.5 Leave import (onboarding)

Past leave comes over from the shared calendar people used before, so that
balances count it as used from day one. HR imports it from **HR → Absences →
Import leave** (paste JSON or pick a `.json` file), or with
`occ absence:import-leave <file.json> [--dry-run]`. Both run the same
`LeaveImportService` behind `POST /api/v1/import/leave` (`json`, `dryRun`), HR only.

The file is a JSON list of entries:

```json
[{"user": "robin", "type": "annual", "from": "2025-03-03", "to": "2025-03-07", "workingDays": 5, "note": "Ski trip"}]
```

`user` is a uid or an e-mail address, resolved like the CSV import (§6.3);
`type` is a leave-type key and defaults to `annual`; `note` becomes the request's
reason, and is required for a type that requires one (§3.2), as when the leave is
asked for in the app: a list of compensatory days says what they make up for.

- **Review first, all-or-nothing.** The dry run returns, per person (name and
  uid of the account the entries resolved to), the
  entries and working days to add and the entries skipped, plus every invalid
  entry with its 1-based position and user. While one entry is invalid nothing
  is written. An entry is valid when the user is an employee (§2.2, guests
  excluded), the type exists and is enabled, `from` ≤ `to` within 2000 to 2100,
  and `workingDays` passes the same checks as a request (a whole number > 0, at most one per
  calendar day, §7). An entry that overlaps leave the person already has in
  force (as in §5.1), or an earlier entry of the list, is invalid.
- **Not one's own leave.** An entry for the HR member who runs the import is
  invalid: the leave is approved as it is booked, and nobody decides their own
  (§5.5). Somebody else from HR imports it. occ has no acting member and takes
  every entry.
- **Duplicates are skipped, not errors.** An entry whose person already has a
  request in force (not rejected or cancelled) with the same type and dates is
  counted as skipped, and so is a second copy within the file. Importing the
  same file twice adds nothing the second time.
- **Booked like HR-recorded leave (§5.6)**: `APPROVED`, `decided_by` the HR
  member (nobody from occ), the manager denormalized as at submission (§2.1),
  one transaction for the whole file.
- **No side effects.** The leave already sits in the old calendar and the
  people know about it: no notification, e-mail, activity, CalDAV event or
  `LeaveRequestChangedEvent` (§14b). The personal and team calendars (§10)
  show it at once, as they are built from the leave, and leave still to come
  gets its status and out-of-office from the next presence sync (§10.1), like
  any other. Each request gets one
  `request_imported` history event (§3.7) and the import as a whole one
  `leave_imported` server-log entry (§11) with the actor and the counts.

### 6.1a Adjustments by the manager

A manager adjusts the days of their own reports for a year, for example for a trade
fair weekend worked by sales people: *Adjust days* on the person's profile adds whole
days to the year's adjustments, or takes some away, with a required reason
(`POST /api/v1/employees/{uid}/adjustments`, HR and the person's manager). It goes to
the entitlement history (§3.7b) like an adjustment of the editor. Base days,
carry-over and the contract stay HR's, and nobody adjusts their own days. HR adjust
in the employee editor (§6.1), so the profile offers the button to managers only
(`canAdjust`).

### 6.2 Carry-over (year rollover)

- A background job (or HR-triggered action) at year start computes carry-over into
  the new year's entitlement row.
- Carry-over policy is configurable (admin setting): `none`, `unlimited`, or
  `capped` at N days, with an optional **expiry date** (e.g. carried days expire
  end of Q1). On that date the job removes the carry-over that was not used: what
  stays is the part covered by taken leave starting on or before the date. A day
  the month does not have that year is its last day: `02-29` expires on 28 February
  outside leap years. The settings page and the employee editor pick the day from a
  list of the months in the user's language, with *Kept all year* for no expiry, and
  the days of the month picked, the 29th of February included; the API keeps `MM-DD`.
- **A rule of their own.** HR can override the whole company setting for one
  employee in the employee editor (§13, `PUT /api/v1/profiles/{uid}/carryover`) or in the
  employees JSON (§6.5): `none`, `unlimited`, or `capped` with its own number of
  days, and for `capped` and `unlimited` its own expiry day (empty: never). The same
  checks as the company setting apply (§12). It lasts until HR changes it or sets
  the person back to *Use the company setting*. It applies **from the next
  rollover on**: the year the next rollover carries into, this year until the
  rollover job ran for it (`last_rollover_year`), next year after. Days already
  carried over keep the rule they were carried with, so nothing is redone: not by
  `occ absence:rollover` for an earlier year, and the expiry of this year's
  carry-over keeps the date it had. The rules are kept in `absence_carryover`
  (`employee_uid`, `from_year`, `policy` (null for the company setting), `cap`,
  `expiry`), one row per year a rule starts in: the rule of year Y is the row with
  the highest `from_year` up to Y, or the company setting without one. A change
  writes the row of the next rollover's year; once no row holds a rule of the
  person's own, the rows go. A separate table and not columns on the employment
  row, because a change must not rewrite the rule the current year was carried
  with. Every change goes to the person's history (field `carryover`, the rule
  before and after with its `from` year, null for the company setting) and to the
  admin audit log ("Carry-over rule of {uid} changed by {actor}"), like a contract
  change (§6.4).
- Everything that reads the rule for one person reads theirs: the rollover (the
  rule of the year it carries into), the expiry and the `carryOverExpiring` figure
  of the balances (the rule of the year the days are held in), the reminder below,
  the leave liability (§13) and the profile.
- The rollover creates the next year's `absence_entitlements` rows with the prior
  year's `base_days` (the configured default for employees without a row, annual
  type only) + computed `carry_over_days`. A carry-over somebody already set for
  the new year, by hand or with the occ import (§6.3), is left alone.
- Only employees whose contract (§6.4) covers part of the new year are rolled over.
  Nothing is carried over from a year that ends before the start date.
- Rollover and expiry are recorded in the entitlement history (§3.7b) with the actor
  `system`. A rollover with failed rows is tried again the next day, and
  `occ absence:rollover <year>` recomputes it by hand.
- Taken leave is set against the carried-over days first. Until the expiry date,
  the balance row of the running year says how many carried-over days would be
  lost as things stand (`carryOverExpiring`) and on which date
  (`carryOverExpiryDate`): the carry-over minus the taken leave (approved, or
  approved with a withdrawal pending) starting from 1 January up to and including
  the date, and the days leave over New Year moved into the year (§3.4). Leave that is still waiting for approval does not count yet. The
  figure comes from the same rule the expiry applies. It is 0 when no date is
  set, the date has passed, nothing was carried over or the leave taken covers it.
- The balance card (My leave and the profile) shows it as one line, for example
  "3 carried-over days expire on 31 Mar 2026", to whoever may see that balance.
- 30 days before the date, the daily ReminderJob tells each employee who still
  has such days how many expire and when, by notification and email (§11). Once a
  year: the job stores the year it reminded. A run that missed the day catches up
  until the expiry date, not after it, and it waits for the year rollover.
  Confidential types (§5.7) are left out of the count. Someone who gets
  carry-over after the reminder went out, or a date HR changes afterwards, gets
  no second reminder that year. People with a rule of their own are reminded
  30 days before their own date and left out of the company's reminder; the year
  they were reminded is kept per person (user config `carryover_reminded_year`).

---

### 6.4 Contract data (HR)

HR keeps, per employee, the start date, the end date once known, and the working
pattern: the ISO weekdays someone works and their contract percentage, **from a date
on** (`absence_employments`, `absence_periods`). A change of pattern is a new
period with its own date, so the past keeps the pattern it had; someone can work 5 days
at 70%. Only HR edits it (`PUT /api/v1/profiles/{uid}/contract`, the whole contract at
once); the person, their manager and HR read it. In the editor the patterns follow on from each
other: the first starts on the start date and moves along when HR changes it, no
two start on the same day and none after the end date; the endpoint refuses a
contract that breaks this (422). With no pattern yet, the editor shows the one
assumed until then, Monday to Friday at 100%, to change from the start date. The
import of employees as JSON keeps the patterns it brings as they are. The start date and the working
pattern are not confidential: every employee may know when someone started and their
part time. Other apps learn who works on which day from `getAvailability()`, and the
percentage from `getWorkingTimeShares()` where the settings allow it (§14b). The end date stays
with the person, their manager and HR: it can tell that someone leaves before it is
announced. Nothing colleagues or other apps see uses it before it has passed, neither the
team calendar (§10) nor the availability (§14b); once someone has left, the
availability counts no working days after it and disabling their account takes
them out of both. Every change goes to the person's
history (`absence_emp_history`, with the values before and after and the author)
and to the admin audit log, and so does a carry-over rule of their own (§6.2); the region code people set themselves (§7.2) and every
change of their manager (§2.1) go to the same history, and so does every change of their
vacation days someone made by hand (base days, carry-over, adjustment, §6.1), with
the year, the leave type and the days before and after; the rollover and the
carry-over expiry stay in the entitlement history alone. When an account is deleted,
its uid in other people's manager changes becomes `null`, shown as a deleted account. The weekdays drive the working-days prefill (§7.1); the percentage is
not used for leave yet.

Before HR kept contracts, people set their own working weekdays. The upgrade
(`Version1018…`) turns a valid setting into a period for everyone who has none yet:
`valid_from` is January 1 of the current year (server date), since the setting has
no date and the year's leave is still being counted; the percentage stays empty. The
history entry has no author and `"source": "own_setting"` in its detail. The setting
is then deleted for everybody; an invalid one is dropped. HR corrects the date where
it is wrong.

The annual allowance is **not** derived from the contract: HR sets each person's days
for the year (`absence_entitlements`, §5.5). The same percentage can mean shorter days
on all five weekdays, with the full allowance, or fewer weekdays with fewer days, and
interns, countries and individual agreements differ again.

### 6.4a Timeline

The profile shows its history as *Profile history*, with a *Timeline* button next to
it. The timeline lists everything that happened to the person in a year, newest
first and month by month (`GET /api/v1/profiles/{uid}/timeline?year=`): the changes
of their profile, every change of their vacation days (by HR, the rollover or the
expiry) and every step of their leave requests. Each part keeps the rules of the
place it comes from: the person, their manager and HR may open it; the profile
changes are for the person and HR (§6.4); the notes of the adjustments and the free
text of the requests are for HR (§3.7, §6.1); confidential leave, the disability flag
and what was written while a request was confidential are for HR alone (§5.7, §5.8).
The year is the one the events happened in, from the contract start's on. Each event
reads as one sentence. A filter shows one area at a time: absences, sickness (sick
leave and its categories, `sickness` on the request events), vacation days, contract
or the rest of the profile. A rail of the year's months, with their counts, jumps to a month
and shows the one being read; it is left out when the dialog is narrow.

### 6.5 Employees as JSON (HR)

HR keeps everybody's region code (§7.2), start and end date, contract periods
(§6.4), carry-over rule (§6.2), vacation days and adjustments up to date in one go: *Edit as JSON* on the Employees page (§13) opens the
current data of every employee, *Download* saves the same text, and
`occ absence:export-employees` prints it. The list reads

```json
[
	{
		"user": "sexample",
		"name": "Sam Example",
		"region": "DE-BY",
		"start": "2024-03-01",
		"end": null,
		"contract": [
			{ "from": "2024-03-01", "weekdays": [1, 2, 3, 4, 5], "percent": 100 },
			{ "from": "2026-07-01", "weekdays": [1, 2, 3, 4], "percent": 80 }
		],
		"carryOver": { "policy": "capped", "cap": 10.0, "expiry": "06-30" },
		"vacation": { "2026": 30, "2027": 24 },
		"adjustment": { "2026": { "days": 2, "note": "Community event" } }
	}
]
```

- `user` is a user id or an e-mail address (resolved as in §6.3); `name` is there to
  read the list and ignored.
- An entry replaces that employee's region code, start and end date and contract
  periods, the whole contract as on the profile page. `region`, `start`, `end` and
  `contract` must all be there: `null` (or `[]` for the contract) empties them, so a
  forgotten key never wipes data. Employees not in the list are left alone.
- `carryOver` is optional, so lists written before it import as they did: left out,
  the person's rule stays as it is; `null` puts them on the company setting; an
  object `{ "policy", "cap", "expiry" }` gives them a rule of their own, checked and
  applied as on the profile (§6.2, from the next rollover on). `cap` counts for
  `capped` only and `expiry` (`MM-DD`, `""` for never) not for `none`. The export
  lists everybody's: `null`, or the rule the next rollover follows.
- `vacation` is optional: the annual leave base days (§6.4) of each year it lists, from
  2000 (as the API, §6.2) to next year, in whole days. Years it leaves out keep their
  days. The export lists the current year (while HR set nothing, what the balance
  shows: the default, or 0 in a year the contract does not cover, §6.1) and next
  year once set. A listed year is compared with the same figure, so the default of a
  year outside the contract is a change. Each change goes through
  `EntitlementService`, so the entitlement history and the activity stream name the
  HR member.
- `adjustment` is optional: the days added to (or, negative, taken from) the vacation
  days of each year it lists, as the adjustment on the profile (§6.1), same years and
  whole days. It is the figure, not something to add: the same list imported twice
  changes nothing. A changed figure needs a `note` saying why, and is saved as the
  difference with that note, so the entitlement history reads "+1, Company week". The
  export lists the years of the current and next one that have an adjustment, without
  the note, which stays in the history; years left out keep theirs. This is how HR
  gives days back for extra days worked to a list of people at once (§3.2,
  `compensatory`).
- Region codes are read as everywhere else (`de_by` is `DE-BY`); `*` is for public holidays,
  not people. Dates are `YYYY-MM-DD`, weekdays 1 (Monday) to 7, percent 1 to 100 or
  `null`.
- Refused, with the line of the entry (or its number) and who it is about: unknown
  users, accounts that are not employees (guests, people outside the employees group,
  §2.2), the same person twice (also as uid and e-mail), invalid region codes or
  dates, an end before the start, and two periods starting on the same day.
- *Review changes* (`POST /api/v1/employees/json` with `dryRun`, or `--dry-run`) shows per
  employee each field that changes, now and after, plus how many stay the same. *Apply*
  writes the whole list in one transaction, or nothing while one entry is wrong
  ("Nothing was saved. Fix these N entries and review again.").
- The review answers with a `fingerprint` of the list and of the stored data of every
  employee it names, changed or not, and *Apply* sends it back. When either differs,
  because someone changed one of them since (another HR member, a person's own region
  code, §7.2), nothing is written and the server answers 409 ("Nothing was saved: the
  data of these employees changed since your review. Review the changes again."):
  otherwise the list would silently set them back. The dialog then reviews again, so
  the table shows what applying would change now. The `occ` import checks and writes
  in one run, holding the write to its own check the same way.
- Every change goes through `EmployeeService`: the person's history records it with
  the HR member who applied it, region codes included (the person's own changes,
  §7.2, keep going to the history), and the admin audit log who changed whose data,
  with ids only. `occ
  absence:import-employees <file> [--dry-run]` does the same with no author, like the
  public holiday import.

### 6.5a Batch changes (HR)

The same changes for many employees at once, without editing JSON: extra days for
everyone at an event, a new region for a team.

- **People.** HR ticks them in a list of every employee, or pastes a column of
  names (one user ID, e-mail address or name per line), and *Match employees*
  finds them (`POST /api/v1/employees/match`). A user ID, an e-mail address or
  the same words as an employee's name, in any order and ignoring accents, case
  and punctuation, is an *exact* match: "Okafor, Daniel" finds Daniel Okafor.
  Otherwise each word of the line is paired with a different word of the name: a
  word that starts it ("D." or "Dan" for Daniel) or a close spelling of it
  (Jaro-Winkler 0.88 or more, "Danel" for Daniel) counts. The person with the
  best score is a *close* match, ticked but shown so HR can set it aside. Several
  people within 0.03 of the best are listed to pick one, a line that fits nobody
  says so and is left out. Disabled accounts (§2.2) are never matched: people
  who left do not get the changes of an event they were not at.
- **Changes**, any of them together:
  - *Yearly allowance*: the vacation days of a year, which the following years
    start from at the rollover (§6.2). For a one-time change, the adjustment.
  - *Adjustment*: days added to (or taken from) one year, with a note. It adds to
    each person's adjustment, never replaces it. With *pro-rata*, each person gets
    their share of the year like the pro-rata allowance (§6.6): the months they
    are employed on the 15th, each by the days a week they work then out of 5.
    It is rounded up to a whole day, towards zero for a cut, and nothing in a year
    they are not employed in.
  - *Region* and *carry-over rule*, as on the profile.
- **Review and apply.** The changes become these people's entries of the employee
  list (§6.5) with the changes written in, and go through its review and import:
  `POST /api/v1/employees/batch` with `dryRun` answers the same table, and applying
  needs its fingerprint, so a change made to one of them since refuses all of it
  (409). The same checks apply, an HR member's own days included, and every change
  is in the person's history and the audit log.

### 6.6 Pro rata suggestion (HR)

The entitlement editor suggests, for the annual type, what the contract (§6.4)
would give for the year (`GET /api/v1/entitlements/pro-rata?employeeUid&year`, HR
only, `ProRataService`). While HR edit the contract in the same dialog, the figure
follows the dates and working days typed in before they are saved
(`POST /api/v1/entitlements/pro-rata` with the year and the contract, HR only):

- The default entitlement (§12) is what a full year at full time gives.
- A month counts when the person is employed on its 15th (start and end date;
  without a start date every month before the end counts).
- Each month counts by the days a week of the working pattern in force on that
  day, out of 5: 5 without a pattern, and never more than 5. The contract
  percentage is not used: five short days are five days of leave.
- The result is rounded up to the next whole day.

It is **a suggestion, never applied by itself**: the editor shows it with its
reasons ("employed 8 months of 12 · 4 days a week") and a button that puts it in
the base field. HR saves as for any other change, so it lands in the entitlement
history. It is shown only when it differs from the base in the field.

---

## 7. Working Days (manually entered)

There is **no automatic working-day calculation**. Keeping an accurate, always-current
public-holiday calendar for every region is impractical, so the app does not attempt it.

- The **employee enters the number of working days** the absence covers (excluding
  weekends and public holidays — their judgement), as a required numeric field on the
  request (`working_days`).
- The **line manager reviews and verifies** this number when approving. HR may correct it
  via the HR edit path (§5.5).
- The server validates only that it is a positive, sane whole number (`> 0`, `≤ 366`, full days only (§3.3), and **at
  most one working day per calendar day of the leave** — a 3-day range cannot carry 40
  working days; the typo guard never rejects a legitimate count); it never recomputes
  it. `working_days` is stored as entered and is authoritative.
- **Accounting simplification:** because there is no day-by-day breakdown, the trends
  (§13) share a request's working days between the months it runs over, in proportion
  to its calendar days in each, and count only the months of the range asked for. For
  balances, leave over New Year takes what is left of its first year and the rest from
  the next (§3.4).
  The request dialog says so when the picked range runs over New Year, with the share of
  each year for a new request of a counting type.

> There is **no `WorkingDayCalculator`**: the entered value is always authoritative and
> the server never recomputes it, public holidays (§7.2) included.

The dialog labels the prefilled count as **an estimate that must always be
checked and adjusted manually** — in the self-service flow *and* in HR's
record-absence flow. The warning is part of the field, not fine print: the
count drives the balance, and the server never recomputes it (§7).

### 7.1 Client-side prefill (convenience only)

To save typing, the request dialog **prefills** the working-days field with a
client-side estimate: days in the picked range that fall on the user's working
weekdays (from their contract, §6.4, or while HR has not entered one, from their
Availability settings) minus the public holidays listed for the user's region code
(§7.2). The estimate is served by `PersonalDefaultsService` + `/api/v1/personal/config`.
The prefill stops as soon as the user edits the field. An existing request opens
with its stored count and is counted again only once its dates change. For somebody
else's absence (HR recording or editing) the estimate uses that person's contract
weekdays and region code, and the field stays empty when they have no contract
weekdays. It is **never used server-side**: the manually confirmed number
is what counts (§7).

### 7.2 Public holidays (a hand-kept list)

No library decides what a public holiday is: the list is kept on the *Public holidays* page,
one region code per day: a country (`DE`), an ISO 3166-2 subdivision such as a German
Land (`DE-BY`, `DE_BY` is read the same), or `*`. Someone with code `DE-BY` gets the `DE-BY`, `DE` and `*`
days; a country does not get its regions' days.

- **One by one:** add, edit and delete on the page.
- **A whole year at once:** paste a JSON list on the page, or
  `occ absence:import-holidays holidays.json [--dry-run]`. Entries are
  `{"date": "2027-01-01", "region": "DE", "label": "New Year", "recurring": false}`.
  The import checks everything first and writes nothing while one entry is invalid;
  days already in the list (same region and date) are skipped. The page shows what it
  would add before importing.
- **Out again:** the page downloads the shown list in the same format, and
  `occ absence:export-holidays [--year] [--region]` prints it.

Everyone can read the list. The page opens on the viewer's own days (their code, its
country and `*`) when they have a region code, and says which those are; without one it
links to the profile to set it. HR, who keep the list for every region, open on their own
days as well when they have a code, and on all regions with the rule itself without one. Days already past in the shown year are muted.
HR always edits the list, and HR or an admin can let every
employee (§2.2) add, edit and delete single public holidays, so HR does not become a bottleneck. That switch
lives in the *Public holidays* section of the Settings page (§12); the *Public
holidays* page only tells HR who may edit and links there. Importing a whole list
stays with HR. Each switch is written to the history like a change to the list.
Each row shows who added and who last changed it, and a *History* view lists every
change with its author and the values before and after (`absence_holiday_history`).
Those names go to the employees and HR only: an account outside the employees group
(§2.2) gets the list and the history without them.
Every change also goes to the admin audit log (`CriticalActionPerformedEvent`, when
the *Auditing / Logging* app is enabled) and to `nextcloud.log` like the other audit
entries. Nothing is sent to the Activity stream, by notification or by email. Other apps read
the list through `getPublicHolidays()` (§14b).

**Each person sets their own region code** on their profile page (§15.2); it is never guessed from the locale, phone number or timezone. Changing it
first shows what changes over this year and next: the days no longer off, the new
days off, and how many stay the same. A code with no public holidays of its own or of its
country gets a warning (only the `*` days would apply), but can still be saved, since
its days may be added later. The code is stored as `holiday_country` and
`holiday_region` (`DE-BY` is `DE` + `BY`), uppercase and checked on save.
HR can also set it for someone from the edit dialog on HR → Employees, or on
their profile, with the same preview; the change goes to the person's history.
**A complete code changes once HR approves.** Where the person had none, or only
a country that has regional holidays, their pick applies at once and HR get a
notification. Otherwise it waits (`holiday_region_proposed`): HR get a
notification with Approve and Reject, the person's profile and edit dialog show
it with the same two buttons, and the Employees list marks it. The person reads
the decision; until then their holidays stay as they are, and they can withdraw
it by picking their code again. A code HR set replaces a change asked for. HR
change their own code at once.
Both pickers offer a country, the way the entitlement dialog offers a pro rata
figure: with no code, the country of the person's Nextcloud locale (`de_AT` is
`AT`), else the one of their time zone; with a code, only when the locale and the
time zone both point to another country. Only countries with days in the list are
offered. Taking it goes through the same preview; nothing is saved, counted or
reminded from it.

**Reminders.** On HR → Employees, HR can remind everyone whose region code is missing or
incomplete: a code is incomplete while it only names a country that has regional public holidays
in the list (`DE` once there are `DE-BY` days; nothing is hard-coded per country). A
confirm dialog shows the notification people get ("Please set your public holiday region code",
or "Please complete…" with one of their country's regions as an example, linking to the
profile), who gets it and who is left out because they were reminded in the last 7 days
(`region_reminded_at`). The notification goes away once the code is complete. The
Employees list flags incomplete codes too. HR only (`POST /api/v1/employees/remind`, `dryRun` says who without sending), and
each round goes to the admin audit log. Missing contracts and managers are HR's and the
admins' to fill, so they remind nobody.

---

## 8. Team Coverage & Conflict Warnings

- **Team calendar / who's-off:** managers see their direct reports; HR sees the
  whole company; every employee sees their own team (peers who share the same
  manager) and their own manager, so they see when the manager is away. A
  month/timeline view rendered from approved + pending requests.
  - The manager's leave follows the same type rules as a colleague's (below). A
    manager's own timeline stays their reports and themselves, without their own
    manager.
  - The manager is only on the timeline. Team coverage (the request dialog's
    overlap note and its threshold) counts the team the manager decides for, the
    same people the manager's review counts, so the manager is not part of it.
  - **No overlap note on sick leave.** Reporting or editing sick leave (or one of
    its categories) shows nothing about who else is off: nobody picks when to be
    ill, and a warning that the team would be thin only discourages reporting it.
  - **Each person's public holidays are shaded on their row** (§7.2), from the region
    code they set, so a team spread over several regions reads correctly. Whoever
    sees a person on the timeline sees these days, and so can tell where that
    person's public holidays come from. People without a code get the days that apply
    everywhere.
  - **What colleagues see: three words.** Every event carries `shownAs`, what
    colleagues and other apps see of the leave, whatever its type:
    - `vacation` ("Vacation") for the type keyed `annual`;
    - `sick` ("Sick") for the type keyed `sick` itself, while the admin lets
      colleagues see sick leave (§12) and the person does not hide theirs on their
      profile (user config `sick_as_out_of_office`, §15.2);
    - `absent` ("Absent") for everything else: the categories of sick leave
      (`doctors_note`, `child_sick`, `work_prohibition`), family leave and its
      categories, unpaid and special leave, every confidential type (§5.7) and every
      type HR adds.

    The rule lives in `LeaveVisibility` and applies everywhere colleagues or other
    apps look: the timeline, the team calendar (§10), the user status and the
    out-of-office (§10.1), and `IAbsenceProvider` with its event (§14b). The switch
    and the toggle can only hide more: nothing reveals another type to colleagues.
  - **Whose leave type is shown.** The type itself (`typeId`) travels with an event
    only to somebody who could open that request and read the type off it anyway:
    its owner, their line manager, or HR (§2, `canView`), and a confidential type to
    HR alone (§5.7). Everyone else gets `typeId: null` and the client draws
    `shownAs`: "Vacation" in the colour and emoji of the `annual` type, "Sick" in
    those of the `sick` type, and "Absent" as a plain grey bar with no icon, each
    with its word in the accessible label and in the legend, so colour is not the
    only cue. With no viewer the type is withheld from all (fail-closed). Who hides
    their sick leave is read in one query per feed, and only when somebody in it is
    off sick.
    - The rule protects a *colleague's* privacy: a peer learns that somebody is on
      vacation, off sick or away, never why beyond that. It is not a restriction on
      HR, who record sick leave, nor on the line manager who approved the absence,
      and withholding the type from them only degraded their own view: with no type
      to label the absence, the client fell back to a generic marker, so an HR
      timeline of sick colleagues read as a row of public holidays.
    - "Absent" must be **neutral about the reason**. Withholding why somebody is
      away and then implying a cheerful reason is worse than either revealing it or
      saying nothing.
- **Conflict warning:** when a manager reviews a request, compute the maximum number
  of concurrently-absent members of the employee's current team on any day in the
  requested range. If it meets or exceeds a configurable threshold (admin setting
  **max concurrent absences per team**, default e.g. 2, or a percentage), show a
  prominent warning in the review panel. It is a warning, not a hard block.
- **Short-notice warning:** a request whose leave starts sooner than the admin's
  **expected notice period** (calendar days, default 14; `0` switches the check off)
  is flagged to the line manager and to HR. Like the conflict warning it informs a
  decision and blocks nothing, and it appears wherever the decision is made: on the
  request's Details tab, in the notification and in the subject line of the email
  that asks for a decision (§11) — including the escalation to HR and the pending
  reminder, by which point the notice given has shrunk further.
  - Calendar days, not working days: "two weeks' notice" is a fortnight on the wall
    calendar. Measured against the *server's* today (§3.9), so one request gets one
    answer for the manager, for HR and for the job that mails them.
  - Only while a decision is outstanding (`PENDING` / `ESCALATED`), and so never for
    leave with no approval workflow — sick leave is recorded after the fact and
    auto-approved types are booked straight through (§4.1), so nobody is weighing the
    notice, and nobody can give notice of falling ill.
- **Before the ask, not only after it:** the request dialog runs the same team-scope
  overlap query as the dates are picked and names the colleagues already off then,
  as an `info` note — or a `warning` when booking would take the team to the
  concurrency threshold. It is advisory in the strongest sense: it never disables
  submit, a failed lookup simply omits the hint, and the employee stays free to book
  a clash they have already agreed with their team. The point is that the person
  choosing the dates learns what the manager will see at the moment they can still
  cheaply choose differently.
  - Shown only for one's *own* leave. The endpoint answers for the caller's team, so
    HR recording an absence for somebody else would otherwise be shown the wrong
    team's names, and no hint beats a misleading one.
  - Leave *types* are withheld by the same rule as on the timeline, and the note
    names people only: a colleague's sick leave does not become visible because
    somebody opened the booking form.
- Provide an API endpoint to query overlaps for a date range + scope (team/company).

---

## 9. Background Jobs

Registered in `appinfo/info.xml` `<background-jobs>` and/or via `IJobList`, using
`TimedJob`:

1. **EscalationJob** (hourly): finds overdue `PENDING` requests and escalates (§5.4).
2. **ReminderJob** (daily): sends reminder notifications to managers with pending
   requests approaching the escalation window: to the employee's current manager,
   and only when they can decide the request (`canDecide()`). A request that became
   confidential while pending (§5.7) is left to HR, who hear of it when it escalates
   (§5.4). Each request once: the job stores the
   cut-off it last processed, so a second run on the same day sends nothing and a
   missed day is caught up on the next run (at most 7 days back).
   It also sends the yearly carry-over expiry reminder to employees (§6.2).
3. **YearRolloverJob** (daily, acts once per year / idempotent): computes carry-over
   and seeds next-year entitlements (§6.2); expires unused carry-over.
4. **CommentMailJob** (every 5 minutes): mails the queued comments of every request
   nobody has commented on for 10 minutes, one mail per recipient (§11).
5. **RetentionJob** (daily): deletes what the two retention settings (§12) no longer
   keep. Both are 0 (never) by default, and the job does nothing while they are.
   - **Leave** goes once the set number of full years have passed since its last day:
     with 3 years, on 2026-11-18 everything that ended before 2023-11-18, in any
     status. Its comments, history, attachments (rows and files), queued comment mails
     and notifications go with it.
   - **A former employee** goes once the set number of full years have passed since
     the contract end date (§6.4): all their requests as above, their entitlements and
     the entitlement history, the contract periods, a carry-over rule of their own and the employee history, with HR's
     notifications about their manager changes. The employment row stays with its start
     and end dates: without them someone still in the employees group would count as a
     current employee again, and the year rollover would give them the default days.
     Nobody without an end date is a former employee, and one with nothing but that row
     left is neither counted nor touched again.
   - On 29 February, the same day N years back is 28 February when that year has
     no 29th.
   - It works in batches of 100 requests or people, at most 50 batches of each rule
     a day, so a long backlog takes a few days. `occ absence:retention` deletes all of
     it at once, and `--dry-run` only counts what would go: requests, attachments,
     entitlements and former employees.
   - A run that deletes something writes one admin audit log entry and one
     `nextcloud.log` line (`retention_applied`) with the counts only.
6. **PurgeRetryJob** (daily): runs the purges of deleted accounts that failed again
   (§17).
7. **EncryptAttachmentsJob** (every 5 minutes): encrypts the attachments stored before
   attachments were encrypted, up to 1000 a run (§3.8). Once all are, a run is one
   query.
8. **PresenceSyncJob** (every 15 minutes): sets and removes the status and the
   out-of-office of people on leave, and their working days in their working hours
   (§10.1).

All jobs must be idempotent and safe to run repeatedly.

---

## 10. Calendar Integration (CalDAV)

Leave in force (`APPROVED` or `WITHDRAWAL_PENDING`) appears in Nextcloud Calendar via
CalDAV, in read-only calendars that are not stored: the app registers a DAV calendar
plugin (`<sabre><calendar-plugins>` in `info.xml`, `OCA\Absence\DAV\CalendarPlugin`)
that puts them in the users' calendar homes and builds them from the requests on
every read, so they always match the app and need no write, clean-up or sync. A type
or visibility change, a cancellation or a deleted account shows at once. Their ACL
grants the owner `write-properties` (colour, visibility, stored per user by the
server); creating, changing, moving or deleting events and deleting the calendar are
refused.

- **Two calendars (either can be switched off on the Settings page, §12):**
  1. **Personal:** a "My absences" calendar in each employee's calendar home, with an
     all-day `VEVENT` (`TRANSP: OPAQUE`, so it counts as busy) per leave in force.
     The owner and their calendar delegates read it. It is offered for every user
     principal with leave in force, so free/busy lookups by colleagues see it, while
     the ACL keeps everyone else out. Event titles follow the employee's language and
     never name a confidential type (§5.7). An event with replacements has a
     `DESCRIPTION`: "Replacement: <name>", or "Replacements:" then one line per
     person with the days they cover (§5.1). The team calendar's events have it too,
     in the viewer's language.
  2. **Team absences:** a calendar in the calendar home of every employee and HR
     member (`PermissionService::isEmployeeOrHr()`), while *Keep a shared team
     calendar* is on and the app is set up (§12). It holds the leave in force of
     every employee (§2.2) that overlaps the previous, the current or the next
     calendar year of the server (§3.9), from January 1 of last year to December 31
     of next year: the leave colleagues plan around, next year's bookings included,
     without the calendar becoming everybody's absence history. Titles read
     "Name · Vacation", "Name · Sick" or "Name · Absent" (§8), in the viewer's
     language, for every viewer, HR and managers included: the calendar is shared
     and synced as a whole, and its events are the same for all but the language. It also shows the
     weekdays, Monday to Friday, someone's contract period leaves out (§6.4), as
     "Name · Non-working day": one all-day event per period, repeating weekly
     (`RRULE:FREQ=WEEKLY;BYDAY=…`) from the period's first day in the window to the
     day before the next period, or the end of the window. The contract end date is
     not used, as it stays with the person, their manager and HR. Only the owner reads
     it, not their calendar delegates: a delegate's access follows the owner's, and
     would show every colleague's leave to people who need not be employees or HR
     themselves. It is transparent (`schedule-calendar-transp: transparent`, and
     `TRANSP: TRANSPARENT` on every event): Sabre's free/busy lookup
     (`Schedule\Plugin::getFreeBusyForEmail()`) skips transparent calendars and the
     free/busy generator skips transparent events, so colleagues' leave never makes
     anybody busy. Its default colour is a darker shade of the personal calendar's, so the two read apart; each person can still pick their own.
- **Cost:** one read of the team calendar costs a fixed number of queries: the leave
  in the window, the employees with their display names (one read of the employees
  group, `EmployeeDirectory::displayNames()`), their contracts and the leave types. Event ETags are a
  hash of the event, which changes only with the leave, its title or the settings
  behind the title, and `getctag` is a hash of all of them.
- **The stored team calendar of earlier versions** lived under
  `principals/system/absence`, shared with the employees and HR groups, with one
  event written per approval and referenced in `calendar_event_uri`. The
  `Version1019…` migration deletes it for good, with its events, those in the trash
  bin and its shares, clears `calendar_event_uri`, and removes `CalendarSyncJob` and
  its `calendar_sync_cursor`; `Version1031…` then drops the column. It marks the calendar as in the trash bin first, so the
  dav app deletes it without an activity for every member of those groups.
- **The stored personal calendars of 1.0.12** lived in each employee's calendar
  home under the uri `absence`, with one event per approval named
  `absence-<request id>-<8 hex>.ics`. The built-in personal calendar does not replace
  them (the server lists it as `app-generated--absence--absence`), so they would show
  every leave twice and never follow a cancellation. The `Version1024…` migration
  deletes each of them for good when it holds only such events, those in the trash
  bin included; a calendar with events of the person's own keeps them and loses only
  the leave. An empty one goes only when it still has the name `Absence`.
  The kept ones are finished by the `MoveOwnEventsOutOfOldCalendars` repair step on
  every upgrade: the person's own events move, unchanged and without new
  invitations, to their default calendar (`dav`/`defaultCalendar`, or `personal`),
  and the calendar is deleted once empty. An event the target already has, by uid or
  name, stays, and so does everything without a target; the calendar is then
  renamed "Absence (your own events)". A default calendar pointing at the old one
  goes back to `personal`. Without the dav app the step waits for the next upgrade.

### 10.1 User status, out-of-office and working hours

Leave in force shows where people already look for it: their user status, their
out-of-office in *Settings > Availability*, and their working hours there.

**User status.** While leave in force (`APPROVED`, or `WITHDRAWAL_PENDING` until the withdrawal is
accepted) covers today, the person's user status shows it, with a predefined status
of the `user_status` app and the status *Do not disturb*:

| What colleagues see (§8) | Status |
|--------------------------|--------|
| Vacation (`annual`) | 🌴 Vacationing (`vacationing`) |
| Sick (`sick` itself, unless the admin or the person hides it) | 🤒 Out sick (`sick-leave`) |
| Absent (everything else: hidden sick leave, its categories, family leave, confidential and other types) | 🛑 Out of office (`out-of-office`) |

- **Days** are the person's own: from 00:00 on the first day to the end of the last,
  in the timezone they set (`core`/`timezone`), else the server's
  (`ClockService::todayFor()`). This applies to everything below.
- **Their own status comes back.** It is set with a backup of the one the person had
  (`IManager::setUserStatus(…, createBackup: true)`), as calls and office hours do, and
  reverted after the leave (`revertUserStatus()`), which restores theirs. Someone with
  no status of their own is left with none. Out-of-office, office hours and calendar
  statuses other automations set are reverted first, so that the backup is the
  person's own. A status the person picks during the leave is theirs: it is neither
  replaced nor reverted. While a call holds the backup, the next run tries again.
- **No leave status is left behind.** Switching between online and away during the
  leave drops the backup and keeps the leave's message: after the leave only that
  message is removed, and the online or away they chose stays.
- **A leave status another automation took away is set again** on the next run: the
  office hours automation reverts an out-of-office status while no out-of-office is in
  effect. The app sets it again when what is there instead was clearly not picked by
  the person: no status, a status of another automation, or one without a message
  that they never chose (`isUserDefined`). Anything else may be the status they had
  before or one they just picked, and stays. `IUserStatus` tells neither the message id nor who
  set a status, so this reads `user_status`'s own `StatusService` from the container;
  without it the status is left as it is.
- **Privacy:** on their own profile (§15.2) the person can switch on *Hide my sick
  leave from colleagues* (user config `sick_as_out_of_office`, off by default), and
  the admin can keep sick leave from colleagues altogether (§12). Either way their
  sick leave is "Absent" here as everywhere colleagues look (§8). The person's own
  choice applies at once; the admin's within 15 minutes, with the next run of the
  job.

**Out-of-office.** The leave in force covering today, else the one starting
tomorrow, is the person's out-of-office (the one of *Settings > Availability* that Mail, Talk and the
user status follow): its first and last day, the short status that says what
colleagues see (§8), *Vacation*, *Sick* or *Absent*, and the message "I'm out of
office until <last day>." followed by "Please contact <name> instead." when the leave
has a replacement, who is also set as the replacement. When another takes over later, it
reads "Please contact <today's> until <their last day>, then <next>.", and both the
message and the replacement move on the day the next one takes over. Both are in the person's
language, the date in their locale. The message names no leave type. The automatic
replies of Mail can carry the short status outside the company: whoever does not
want "Sick" there hides their sick leave on their profile. The day after the last, the next leave takes
its place, or it goes.

- Nextcloud keeps one out-of-office per person, so the leave takes it only from the
  day before it starts, not when it is approved: until then it stays free for whatever
  the person plans in between. One the person set themselves that has not ended is
  never replaced: the leave is then not added. One that has ended is replaced.
- The app recognises its own by a signature of what it wrote (`ooo_signature`). Once
  the person changes it, it is theirs and the app no longer touches it, not even after
  the leave; once theirs has ended, the leave takes the out-of-office back. One they
  removed during the leave stays off for that leave (`ooo_request` keeps which leave
  that was).
- There is no public API to write it: the app uses the dav app's `AbsenceService`
  from the container, the service behind the Availability settings. With the
  out-of-office hidden on the server (`IAvailabilityCoordinator::isEnabled()`) nothing
  is set.
- Removing it does not go through `AbsenceService::clearAbsence()`: on Nextcloud 34 to
  36 that removes the start and end jobs of everybody's out-of-office
  (`OutOfOfficeEventDispatcherJob`), and the apps that follow them (user status, Mail)
  then miss the start or the end of other people's. The app deletes the row through the
  dav app's `AbsenceMapper`, removes the two jobs of that out-of-office only and
  dispatches `OutOfOfficeClearedEvent` itself.

**Working hours.** The weekdays the person's contract period in force today (§6.4)
leaves out are switched off in their working hours (*Settings > Availability*, a
`VAVAILABILITY` in the `calendar-availability` property of their CalDAV inbox), so
office-hours automations and free/busy know their days off.

- Without working hours they get 09:00 to 17:00 on their working days, in their
  timezone.
- With working hours of their own, only the days outside the contract lose their time
  ranges. Nothing is switched on or added: a contract day they left off stays off, and
  their times stay.
- This happens when the weekdays differ from the ones the app last applied
  (`work_weekdays`): when HR saves the contract, and on the day a new period starts.
  Changes the person makes in between stay until the contract changes again. People
  without contract data are left alone.
- Like the inbox property, it is written through the dav app's `PropertyMapper` from
  the container.

**For all three:**

- **Who:** active employees (§2.2) the app is enabled for, while the setting is on (§12).
  For anybody else the app removes the status and the out-of-office it set; working
  hours describe the contract, not a leave, and stay.
- **When:** right after every change of the leave (`LeaveRequestChangedEvent`: approval,
  HR recording, cancellation, an accepted or refused withdrawal, edits by the person or
  HR) and of the contract, and every 15 minutes from `PresenceSyncJob`, which starts
  and ends leave on its days and catches up on what did not happen at once: a leave import (§6.5), a
  retention purge, a disabled account, an app that was disabled. Its first run after the
  upgrade covers the leave already approved that has not ended. 15 minutes keeps a day
  starting and ending close to midnight, and a run with nothing to change only reads:
  the leave in force that has not ended, the people with a working pattern and their
  contracts, and what the app set, in a fixed number of queries, plus the out-of-office
  of each person with leave ahead. The other apps are written to only on a change.
- **What the app set** is kept per person in `absence_presence` (`employee_uid`,
  `status_message`, `ooo_request`, `ooo_signature`, `work_weekdays`), so that it only
  ever changes its own. The row goes once nothing is set, and with the account (§17),
  whose out-of-office the app then removes: the dav app would keep it.
- **Without `user_status`** or the out-of-office nothing is set and nothing is lost:
  the job carries on once they are back. Each of the three is updated on its own; a
  failure is logged and never stops the leave workflow.

---

## 11. Notifications, Email, Activity & Server Log

All four channels are required.

**Who can be told anything:** an existing, enabled account for which the app is
enabled. An admin can restrict the app to some groups, for example while it is
introduced team by team; nobody outside them gets a notification, an email or an
activity entry from it, as all of them lead to a page they cannot open.

- **Nextcloud notifications:** implement `OCP\Notification\INotifier`. Events:
  new request (→ manager), decision made (→ employee), escalation (→ HR),
  reminder (→ manager), withdrawal request (→ the manager who can decide it and is not away today, else
  HR; one the manager leaves unanswered for the escalation window reaches HR once), **comment added**
  (→ the employee and their manager, plus HR once the request has been escalated:
  the HR members who took it up by deciding or commenting, all of HR while nobody
  has; on a confidential absence HR only, by the same rule; never back to the
  comment's own author), **replacement assigned**
  (→ replacement, on approval) and **replacement cancelled** (→ replacement, when
  approved leave is cancelled) — §5.1, and **absence recorded by HR** (→ the
  employee's line manager, dates only, no leave type and no reason; §5.6). These are pushed (a standard NC notification is
  delivered to push automatically).
- **Carry-over about to expire** (→ the employee, §6.2): how many carried-over
  days expire and on which date, as a notification and an email that link to My
  leave. It names no leave type and carries no buttons.
- **Manager changed** (→ the employee, their new managers and their former ones,
  never the person who made the change, §2.1; not HR, who find it in the person's
  history): only for a change a signed-in user made. A notification without email
  and without buttons: "Your manager was changed" for the employee, "{name} now
  reports to you" for a new manager, "{name} no longer reports to you" for a former
  one, and "{actor} changed it from {before} to {after}." It stores uids only, and
  the names are read when it is shown. It links to the employee's profile, where the
  change is in the history, and a former manager to their team.
- **Approval happens in the app, never in the notification.** The four
  notifications that wait for approval — new request, escalation, reminder,
  withdrawal — carry one button, **Review**, a `WEB` link to `#/requests/{id}`.
  Approving or declining a leave from a toast would hide what the decision needs:
  the balance, the coverage, the team calendar and the comments. A region change
  waiting for HR likewise opens the employee's profile.
  - *What waits for approval* opens their message: the dates in the reader's
    locale and the working days, for example "Jan 11, 2027 – Jan 22, 2027 · 10 days"
    (one date for a single day; a half day stored before §3.3 reads "1.5 days",
    with the reader's decimal separator). The short-notice warning and the
    applicant's note follow it. No leave type: it would have to be held back on
    a confidential request (§5.7), and the request one click away shows it to
    whoever may see it. A notification stored without the working days names
    the dates only; one stored without dates keeps the plain text it had then
    ("Review it in Absence.").
  - Notifications that merely report an outcome (approved, declined, comment,
    replacement, absence recorded by HR) carry no decision buttons: nothing is owed on them.
- **Email:** via `OCP\Mail\IMailer` with templated messages
  (`OCP\Mail\IEMailTemplate`) for each of the above events. Respect the user's
  configured email + language.
  - **Escalations are mailed once a day.** An escalation notifies HR at once in the
    app, but sends no email of its own: `EscalationDigestJob` mails every HR member,
    on the first run of a weekday from 07:00 server time, one list of the requests
    that wait for HR, oldest first, without their own. Who and when only, with
    "short notice" where it applies; the reasons are in the app. Nobody gets an
    empty list.
  - **Comment e-mails are batched.** The notification of a comment goes out right
    away; its e-mail is queued (§3.6). Once nobody has commented on the request for
    10 minutes, each recipient gets one mail with all the comments they have not been
    mailed yet, so a back-and-forth or an escalated thread does not send a mail per
    message. The recipients are the same as for the notification, so nobody is mailed
    their own comments. When the mail is sent, comments written while the request was
    confidential, and every comment of a request that is confidential by then, only go
    to HR (§5.7).
- **What people wrote travels with the message.** Free text on a request — the
  applicant's `reason`, the `decision_comment`, the body of a comment (§3.6) — is
  carried by the notification and the email that announce the event, attributed to
  its author. By default a recipient never has to open the app to find out what was
  actually said. The email quotes the text in full; the notification, which renders
  on one line, carries a whitespace-collapsed opening of it and where a note is
  present it takes the place of boilerplate like "Review it in Absence.".
  One deliberate exception: the replacement (§5.1) is told the dates only, never the
  reason — cover duty does not come with a right to read it.
  On a confidential request (§5.7) only HR recipients get the text and its author;
  the employee and the manager are told what the app shows them, the dates and the
  outcome.
  - **Emails can leave the text out** (§12). Emails may reach private inboxes, so
    HR or an admin can switch the quoting off. A mail then keeps its heading, its
    summary sentence (for comments, how many new ones there are), the short-notice
    warning and the button to the request. Notifications keep their opening of the
    text either way.
- **Activity:** implement `OCP\Activity\IProvider` / setting so all state changes
  appear in the Activity app feed, filterable to an "Absence" activity type. Include
  activity for HR overrides and balance adjustments.
- **Audit trail in the logs:** every important action is dispatched as a
  `CriticalActionPerformedEvent`, which the *Auditing / Logging* app (`admin_audit`)
  writes to the admin audit log when it is enabled, and is written to
  `nextcloud.log` at info level, tagged `["app" => "absence"]` with a
  machine-readable `action`, so it follows the instance log level. Both carry the
  action, the actor and the ids (request, attachment, entitlement, employee) and
  nothing else: no reason, comment or decision text, leave type of a request,
  disability flag or attachment file name. Those stay in the database, where access
  is controlled (§3.7). Covered actions: the full request lifecycle (create,
  edit, superseding edit, HR edit, approve, reject, cancel, withdrawal
  request/approve/reject, escalate, comment), attachments, entitlement changes,
  bulk-set, carry-over rollover/expiry, leave import (§6.5), leave-type and public holiday
  changes, admin-config changes, manager changes (§2.1), and GDPR user-data purge.
  An entry is written once its change is saved: inside a larger save, like the
  employees JSON (§6.4) or the entitlement import (§6.3), entries wait for the
  whole of it and are dropped when it is rolled back (`AuditLog`). One change
  writes one entry: the public holidays switch (§7.2) writes the public holiday line, not the
  generic setting line as well.
  - The trace of an exception the app logs carries the arguments of each call,
    unless PHP's `zend.exception_ignore_args` is on. The parameters that carry what
    people wrote (reasons, notes, comments, the leave import list, attachment file
    names) are marked `#[\SensitiveParameter]`, so the trace has a placeholder in
    their place.
  - The app does not change the system config. Earlier versions added `absence` to
    `log.condition.apps`; a repair step removes that entry on update.
  - The same call site also writes the per-request history event (§3.7), keeping the
    log, history and activity in sync.

---

## 12. App Settings (in-app page)

**The app is closed until the HR group and the employees group are chosen and
exist.** Anyone opening it sees "Absence isn't set up yet"; only admins and HR are
told why, and get *Open the settings*, where a note says the same. For a group that
is missing, admins get *Create the HR group* / *Create the employees group*
(`POST /api/v1/settings/groups/{hr|employees}`): it creates `hr` or `employees` (or takes
the existing one), chooses it and logs it to the audit log, without adding members.
The first employees group opens the app at once; later changes go through the
confirmation below. Neither setting can be emptied, and the session carries
`configured`.

The settings live on a **Settings** page inside the app (`#/hr/settings`), reached
from the app navigation footer. Under its title, a list of links leads to each
section of the table below: a link scrolls to its section and moves the keyboard
focus to the section heading without changing the URL, and
`#/hr/settings?section=<id>` opens the page on that section. There is no
Administration settings section. HR
members and Nextcloud admins can open it: admins need it without being in HR,
because a fresh install has nobody in HR and someone has to pick the HR group.
Everyone else gets 403 from its endpoints (`GET`/`PUT /api/v1/settings`,
`GET /api/v1/settings/employees-preview`).

HR and admins may change everything **except the HR group, which only admins may
change** (HR sees it read-only, "Only admins can change this."). The server checks
both rules and validates every value: day counts are integers from 0 to 365 (the
concurrent-absences threshold up to 9999), day amounts are numbers from 0 to 9999.9
(what the entitlement columns hold), switches are booleans, the policy and visibility
are enums, the expiry is empty or a real `MM-DD` day (`02-29` counts, `02-30` does
not), the apps are app ids (lowercase letters, digits and underscores), the retention periods are whole years from 0 to 30, and both groups must exist
(the employees group may be empty). A number stored above its maximum is read as the
maximum, and a negative retention period as 0 (never).
Each change is logged as `admin_config_updated` with the changed keys.

| Section | Setting | Default | Notes |
|---------|---------|---------|-------|
| Who is who | HR group id | none | **Required**: which NC group is HR (§2). Admins only. Installs that relied on the old default `hr` keep it: the upgrade stores it when that group exists. |
| Who is who | Employees group | none | **Required**: only members count as employees (§2.2). Until one is chosen the app is closed (below). The select shows its member count. |
| Vacation | Default annual entitlement (days) | 28 | The days of everyone HR hasn't set days for (§6.4). A change first asks who gets it: new employees only, or everyone for their contract (§6.1). |
| Vacation | Carry-over policy | `capped` | `none` / `unlimited` / `capped`. |
| Vacation | Carry-over cap (days) | 5 | Used when `capped`. |
| Vacation | Carry-over expiry | none / `MM-DD` (e.g. `03-31`) | §6.2. HR can give one employee a rule of their own instead of these three settings (§6.2). |
| Approvals | Escalation window | 3 working days | For EscalationJob (§5.4). |
| Approvals | Reminder lead time | 1 day before escalation | For ReminderJob. |
| Approvals | Max concurrent team absences | 2 | Conflict threshold (§8). |
| Approvals | Expected notice period | 14 calendar days | Short-notice threshold (§8); `0` disables. |
| Calendar | CalDAV: personal read-only "My absences" calendar | true | §10. |
| Calendar | CalDAV: read-only team calendar of each employee and HR member | true | §10. |
| What colleagues see | Colleagues may see sick leave | true | Colleagues and other apps see leave as "Vacation", "Sick" or "Absent" (§8): on the timeline, the team calendar, in the status and out-of-office, and through `IAbsenceProvider` (§14b). On: each person decides on their profile whether their sick leave shows as "Sick". Off: it is "Absent" for everyone, and the profile switch is hidden. It can only hide: no setting shows colleagues any other type. `colleagues_see_sick_leave`; it replaced `shared_calendar_visibility` (neutral/reveal) in 1.0.0-beta.12: the upgrade (`Version1029…`) turns it on where types were revealed and off where they were not, the old default, and deletes the old key. A new install starts with it on. |
| Status and out-of-office | Set the status and out-of-office of people on leave | true | §10.1, with their contract days in their working hours. Off: nothing new is set, and the next run of the job (within 15 minutes) reverts the statuses and removes the out-of-office the app set, as they would otherwise stay after the leave. Working hours stay as they are. |
| Emails | Quote reasons and comments in emails | true | §11. Off: a mail says what happened and links to the request; notifications keep their preview. |
| Public holidays | Everyone can add and edit public holidays | off | §7.2. Importing a whole list stays with HR. Each switch is also written to the public holiday history. |
| Handbooks | Handbook for everyone, Handbook for HR | empty | §13.1. An `http(s)://` link that parses and names a host, or a path on this server (`/` followed by anything but `/` or `\`); empty hides the entry. |
| Other apps | Share the working time percentage with | none | App ids, sorted, chosen among the enabled apps (an app id typed or stored before the app was disabled stays). Only those apps get an answer from `getWorkingTimeShares()` (§14b). A switch HR can see and undo, not a lock: apps on the same server could read the tables. |
| Retention | Delete leave after (years) | 0 (never) | Full years after a request's last day; its comments, history and attachments go with it (§9). Deleting is permanent, and the page says so. |
| Retention | Delete former employees after (years) | 0 (never) | Full years after the contract end date; all their Absence data goes but the contract start and end dates (§9). Never anyone without an end date. |
| Leave types | Leave types | seeded (§3.2) | Add/edit/enable/disable, colors, flags. HR only, since the list includes the confidential types (§5.7). |

**Changing the employees group** asks for confirmation first. The dialog shows, from
`GET /api/v1/settings/employees-preview?group=` (computed by `EmployeeDirectory`, the
only component that enumerates employees), who leaves the list and who joins: counts
plus the first few display names, "and N more". People leaving can no longer request
leave and drop out of balances, reports and timelines, but their data is kept; people
joining start with the default vacation days. The user types the group name to
confirm ("Change group").

There are no personal settings pages: the region code and whether their sick leave
is hidden from colleagues (§8) are set on the profile page (§15.2) and the working weekdays come from the
contract HR keeps (§6.4). Notification preferences defer to the global Nextcloud
notification settings.

---

## 13. HR Overview, Statistics & Export

The HR area (visible only to HR-group members) provides:

1. **Employees list** (`#/hr/employees`, `GET /api/v1/employees?year`, HR-only):
   everyone the directory counts as an employee (§2.2), one row each, with their
   region code (§7.2), working days and contract percentage of the period in force
   today (§6.4), start date and end date (both as the locale's date, the same
   format on every row), manager (§2.1), and for the selected year the annual days
   (§6.4), taken and available, and sick days. Missing data is flagged rather than left
   blank: *No region code*, *No contract data* (no working pattern) and *No start
   date*. Having no manager is not missing data: the person at the top and often HR
   have none, and their requests go straight to HR, so the cell reads *No manager* in
   muted text. The subtitle names the employees group by its display name. Filters:
   all, missing data (any of the three), part-time (fewer
   than five weekdays or under 100 %), and starting or leaving in the year; a search
   by name or user id; rows shown 50 at a time. Each row opens the person's profile,
   and its *Edit* opens the **employee editor**, the same one as the *Edit* button on
   the profile: one dialog with the region code (the same picker as the person's,
   suggestion included, §7.2), the contract (§6.4), the year's days of each counting
   type with the pro rata figure and history (§6.1, §6.6) and the carry-over rule
   (§6.2). One Save at the bottom stores every part that changed, the contract
   before the days; a part that fails says why and keeps what was typed, and
   closing with unsaved changes asks first. Approving or declining a requested
   region is saved at once. The profile's cards only show them. *Edit as
   JSON* edits everybody's region code, dates and contract at once (§6.5). Managers
   are not edited here: the header links to the org chart in Contacts when it is
   enabled. The server answers in a fixed number of queries whatever the headcount
   (contracts, balances, managers from the stored `settings/manager` preference,
   region codes and sick days are each read for everyone at once); enumerating the
   accounts is the user backend's own cost. The balances report below
   (`GET /api/v1/reports/balances`) stays for the CSV and Excel export. The usage sums are
   aggregated by the database (`SUM(working_days)` grouped by employee, type and
   status for the report year), so the report scales with headcount, not with
   how many years of requests have accumulated; only the netting rule for
   pending superseding edits (§5.3) is applied in PHP, to the handful of rows
   it can concern. Single-employee balance views load only the requested year
   for the same reason.
2. **Company-wide trends (charts):** absence days over time (by month), by leave
   type, by department/group; headcount-on-leave heatmap. Stat tiles show approved
   leave days in the range, the **average sick days per employee over the calendar
   year** (total sick days ÷ all employees, not just the affected ones), the
   busiest month, and the number of leave types used. Below the charts, a **"most
   vacation still to take"** list ranks employees by *available* annual days
   (neither taken nor booked) for the year of the range's end date, top 10,
   flagging anyone with more than half their entitlement still unplanned — the
   view HR uses to nudge people before the year closes. Use a lightweight charting
   approach consistent with Nextcloud (e.g. `vue-chartjs`/Chart.js already used
   elsewhere in the ecosystem — confirm a bundled option; otherwise a small SVG
   chart component). Follow the `dataviz` design guidance for palette/accessibility.
3. **Who's-off calendar (org-wide):** all absences, filterable by team/type, for
   planning.
4. **Insights (diagnostic):** where the trends above describe what happened, the
   Insights tab (`GET /api/v1/reports/insights`, HR-gated) points at what to act on,
   for a chosen year:
   - **Approval health** — median and 95th-percentile time from request creation to
     decision, and a per-manager table (decisions, median, escalations). Only leave
     that went to a manager is counted, so HR-recorded absences (booked without a
     decision) never flatter the figure. Escalation rate = escalated ÷ requests that
     needed a decision. Durations under one hour read *under an hour*, not *0 hours*.
   - **Most sick days**: the ten employees with the most recorded sick days in
     the year, with how many absences those days came in, most days first. Plain
     totals: no score, weighting or threshold. Each bar is scaled to the first row.
     Meant to show HR who could use some support, and not shown to line managers.
   - **Leave utilisation** — annual `used ÷ entitlement`, company-wide and per team,
     plus a watchlist of employees with no non-sick leave in the last ~90 days
     (computed from a rolling one-year window), longest-neglected first.
   - **Leave liability** — accrued-but-untaken annual leave (Σ `remaining`) as a
     balance-sheet figure, company- and team-wide, plus the carry-over at risk
     and the date it expires (the first one, when a rule of someone's own, §6.2, has
     another date): the sum of what the expiry would remove today (§6.2),
     the figure each person reads on their own balance. Nothing is at risk once
     the date has passed, or in a year other than the current one. Teams are
     grouped by the manager each employee reports to; those without a manager form
     one group, *People without a manager*. All of it is HR-only: it names people and includes health-adjacent
     figures.
5. **Export:** CSV and Excel (`.xlsx`) export of raw requests and of the balances
   report, with date-range and group filters (the group filter narrows to the
   employees of one Nextcloud group; an unknown group yields an empty export, never
   a silently widened one), for payroll/external HR. CSV via native PHP; XLSX via a
   bundled library (e.g. PhpSpreadsheet) or a documented CSV fallback if a
   dependency is undesirable. The group pickers are fed by `GET /api/v1/groups`
   (HR-only), so ordinary employees cannot enumerate the instance's groups through
   this app.
   Both files identify the employee by display name, account id and e-mail address
   (columns `Employee`, `Account ID`, `Email`, in that order), so two people with the
   same name can be told apart and payroll can match rows to its own records. The
   e-mail cell is empty when the account has none or was deleted; the account id stays.
   Every CSV field is quoted. A text cell that starts with `=`, `+`, `-`, `@`, a tab
   or a carriage return, also after leading spaces or quotes, gets a leading `'` so
   spreadsheets show it as text instead of running it; numbers stay numbers.

Managers get a scoped version (their reports only) of the who's-off calendar — the
Team timeline — and, below it, a **scoped balances table** of their direct reports
(entitlement / used / pending / available for the current year). It is served by
`GET /api/v1/team/balances` (`balance#team`), which is not HR-gated: the manager
relationship itself is the permission — the same rule (`canViewBalanceOf`) that
already lets a manager read each report's balance one by one, and the request detail
already shows it to whoever may decide. The endpoint is always scoped to the
*caller's own* reports; for a non-manager it is simply empty.

---

### 13.1 Handbooks

The app ships no handbook of its own. HR links one in the settings (§12): a
handbook for everyone and one for HR, typically Collectives pages HR keeps up to
date, or any `https://` link or path on this server. Each becomes a navigation
entry (the HR one for HR only) that opens in a new tab, and is hidden while empty
or when the browser cannot parse the stored link.

---

## 14. HTTP API (Controllers)

RESTful controllers under `lib/Controller/`, routes as `#[ApiRoute]` (OCS) and
`#[FrontpageRoute]` (the SPA page) attributes on their methods, all
guarded by the appropriate middleware/attribute-based access checks
(`#[NoAdminRequired]` for employee endpoints; explicit HR/manager checks in a shared
`PermissionService`). All list endpoints paginate and accept filters.

The API is OCS under `/ocs/v2.php/apps/absence/api/v1`, described in `openapi.json`:
each controller method declares its answers per status (`@return DataResponse<…>`,
shapes in `lib/ResponseDefinitions.php`), `composer run openapi` writes the file, and
the `openapi` workflow fails a pull request whose file is stale. Every domain error
answers `{message}` with its status (400, 403, 404, 409, 422) and anything unexpected
500. Below, `/api/v1/…` paths are below `/ocs/v2.php/apps/absence`. Only the page
itself stays an app route. The attachment download and the CSV exports are OCS
routes too, opened as plain links: they need no CSRF token and the session
cookie is enough.

**Attachments (§3.8)**
- `GET  /api/v1/requests/{id}/attachments`: list (HR + employee only; [] for the others who see the request).
- `POST /api/v1/requests/{id}/attachments`: multipart upload (field `file`); a
  type other than PDF, JPEG, PNG, HEIC/HEIF or WebP is a 422 (§3.8).
- `GET  /api/v1/attachments/{id}`: download (plain link; permission is the gate).
- `DELETE /api/v1/attachments/{id}`: HR or the uploader.
- An attachment the caller may not see is a 404 "Attachment not found", like an
  unknown id, on download and delete. Only somebody who sees the file but may not
  remove it gets a 403 on delete.

**Requests**
- `GET  /api/v1/requests`: list (scoped by role: own / reports / all-for-HR; filters: status (one, or several separated by commas), type, date range, employee, group).
  `limit` is kept within 1 to 500 and `offset` at 0 or more; an unknown `status` is a 400.
  With `decision=true`, each request the caller may decide and that waits for a decision
  carries `decision: { waitingSince, availableAfter, othersOff }` for the Approvals rows
  (§15.2). The balance follows `canViewBalanceOf` like the detail; balances and team
  absences are read for the whole page at once, not per row.
- `POST /api/v1/requests`: create (§5.1).
- `GET  /api/v1/requests/{id}`: detail (with comments, coverage summary, and the
  employee's **balance** for that leave type in the year the leave starts — gated on
  `canViewBalanceOf`, so a colleague who may read the request still cannot read the
  allowance. Null for a type that counts against nothing. It is there because "took
  three days" says nothing about whether any are left, and finding out otherwise
  means abandoning the view for the Balances report).
  A request the caller may not see is a 404 "Request not found", like an unknown id,
  on every route of one request (detail, edit, cancel, decisions, comments and its
  attachment list and upload): ids are sequential and would otherwise tell how many
  requests exist. HR sees every request, so for HR a 404 means there is none.
- `PUT  /api/v1/requests/{id}`: edit (§5.3; behavior depends on current status).
  A field left out stays as it is; an empty `replacementUid` removes the replacement.
- `POST /api/v1/requests/{id}/cancel`: cancel / request withdrawal.
- `POST /api/v1/requests/{id}/approve`: manager/HR approve (optional comment).
- `POST /api/v1/requests/{id}/reject`: manager/HR reject (comment required).
  Both require `updatedAt`, the value the decider last saw (422 without it): a
  request changed since is not decided (409). Every transition (edit, cancel, approve,
  reject) is decided on the request as it is inside the transaction, and is a
  409 when another change got there first.
- `POST /api/v1/requests/{id}/comments`: add comment.

**Balances & entitlements**
- `GET  /api/v1/balance`: current user's balance (all years/types or filtered).
- `GET  /api/v1/team/balances`: balances of the caller's own direct reports (§13);
  empty for a non-manager, never someone else's team.
- `GET  /api/v1/employees?year`: HR only, the employees list (§13).
- `GET  /api/v1/employees/json`, `POST /api/v1/employees/json {json, dryRun, fingerprint}`: HR only,
  everybody's region code, dates, contract and carry-over rule as JSON, checked or written (§6.5).
  Writing needs the `fingerprint` of the review, 409 when the data changed since.
- `PUT  /api/v1/profiles/{uid}/carryover {policy, cap, expiry}`: HR only, someone's own
  carry-over rule from the next rollover on, `policy: null` for the company setting
  (§6.2). Answers the rule, the company setting and the year of the next rollover,
  as `carryOver` on `GET /api/v1/profiles/{uid}`.
- `GET  /api/v1/employees/{uid}/balance`: manager (reports) / HR only.
- `GET  /api/v1/entitlements` / `PUT /api/v1/entitlements/{id}`: HR manage.
- `POST /api/v1/entitlements/bulk`: HR bulk set.
- `PUT  /api/v1/entitlements/{id}`: HR manage. **`adjustmentDelta` adds to** the stored
  manual adjustment; `manualAdjustment` **sets** it outright. Corrections are made as
  deltas ("+2 for the wedding", later "−2, booked in error") and must cancel to
  nothing — treating the second as an absolute set is what made 25 → +2 → 27 → −2
  land on 23 instead of back on 25. Sending both is refused rather than guessed at.
- `POST /api/v1/import/leave` (`json`, `dryRun`): HR only, the leave import (§6.5).
- `GET  /api/v1/entitlements/{id}/history`: HR only: who changed which figure on an
  entitlement, from what to what, and the note they gave. One row per figure per
  save, so a single adjustment reads on its own rather than having to be diffed
  out of a blob.

**Coverage & calendar**
- `GET  /api/v1/coverage?from&to&scope=team|company`: overlaps + conflict count (§8).
- `GET  /api/v1/employees/teammates?uid`: the replacement picker's suggestions (§5.1):
  `[{uid, displayName}]`. `uid` defaults to the caller; only HR may name somebody else.
- `GET  /api/v1/employees/{uid}/away?from&to`: `{away: bool|null}`, whether that employee
  is off on any day of the range, at most 366 days (§5.1). Employees and HR only. HR
  and teammates count leave in force or asked for; other employees, while the team
  calendar is shared and the app set up, leave in force only. `null` otherwise, and
  for a uid that is no employee.
- `GET  /api/v1/calendar?from&to&scope`: events for the in-app calendar/timeline, and
  the people of the team by name, also those without an absence (`people`, empty for the company scope, which lists who is off only), and the public holidays of the people shown (`holidays`, by uid).

**Reference data**
- `GET  /api/v1/leave-types`.
- `GET  /api/v1/groups`: group ids + display names for the HR report/export filters
  (HR only).
- HR/admin CRUD for leave types.
- `GET /api/v1/holidays?year&region` (everyone), `POST /api/v1/holidays`,
  `PUT|DELETE /api/v1/holidays/{id}` (HR, or every employee when allowed),
  `POST /api/v1/holidays/import {json, dryRun}` (HR) and `GET /api/v1/holidays/history`
  (everyone): public holidays (§7.2). Who may edit is an app setting (§12).
  `createdBy`, `updatedBy`, `actorUid` and their names are null for an account that is
  neither an employee nor HR.
  `GET /api/v1/holidays/applying?code&from&to` returns the days a region code gets and
  `GET /api/v1/holidays/regions` the codes that have public holidays; both are open to everyone.

**HR reporting**
- `GET  /api/v1/reports/balances`: balances report (filters).
- `GET  /api/v1/reports/trends`: aggregated stats for charts.
- `GET  /api/v1/reports/sick-leave`: sick-leave overview, every employee sorted by days
  lost (the view shows no rank numbers). Counts the leave type keyed `sick` by
  default, without its categories and without family leave (§5.7); `typeId` counts another type instead, which the *Sick leave* view exposes
  as a type picker labelled *Leave type counted*, starting on the type keyed `sick`. The response carries
  the types it aggregated, so the page can name what it is counting rather than
  implying "sickness" is a fixed concept — and can say so plainly when an instance has
  no matching type instead of showing a table of zeroes.
- `GET  /api/v1/export/requests?from&to&group&manager&region&employeeUid&typeId&status`, `GET /api/v1/export/balances?year&group`: CSV files.
  The people filter (`PeopleFilter`) keeps the members of a group, the direct reports of a
  manager and the people of a region code (a country keeps its regions: `DE` keeps `DE-BY`),
  each optional and narrowing the others; one that matches nobody keeps nobody, never
  everybody. `status` takes one status or several separated by commas.

**Settings (§12, HR and admins)**
- `GET  /api/v1/settings`: current values, the group list, and the employees-group member count.
- `PUT  /api/v1/settings`: `{ values: { key: value } }`; the HR group is admin-only.
- `GET  /api/v1/settings/employees-preview?group=`: who leaves and who joins if the employees group changes.

On the read endpoints, `from` and `to` are real `YYYY-MM-DD` dates and `year` lies
between 2000 and 2100. Anything else is a 422 with a message, before anything is read.

All write endpoints require CSRF protection (default AppFramework) and validate role
server-side. Never trust client-computed `working_days` or `manager_uid`.

### 14b. Integration API for other apps

Apps on the same server (duty rotas, coverage planners) ask who is away through PHP,
not HTTP:

- **`OCA\Absence\Api\IAbsenceProvider`**, from `\OCP\Server::get(IAbsenceProvider::class)`
  once the app is enabled, with the calls below.
- **`OCA\Absence\Event\LeaveRequestChangedEvent`** carries the history action (§3.7)
  and the request as an `OCA\Absence\Api\Absence`: id, user, first and last day,
  working days, status (`approved` for APPROVED and WITHDRAWAL_PENDING, `pending` for
  PENDING and ESCALATED, `closed` once rejected or cancelled), type key and label (below), plus
  `getPreviousAbsence()` with the old dates and type after an edit. It is dispatched after the
  transaction commits, never for a rolled-back change, and not for comments or for
  leave brought in by the leave import (§6.5). Deleting a
  user removes their requests without an event; core's `UserDeletedEvent` covers that.
- **`getWorkingDaysSettings($userId)`** returns the working weekdays and the public holiday region
  code (as country and region) this app uses for its own estimate (§7.1), so another
  app need not ask again.
- **`getPublicHolidays($regionCodes, $from, $to)`** returns the public holidays
  (§7.2) for those region codes, recurring ones once per year in the range.
- **`getAvailability($userIds, $from, $to)`** answers, for each active employee and each
  day of the range (at most 366 days), whether they are expected at work: a working day
  of their contract, not a public holiday of their region, no approved leave. Nothing
  about why: no leave type, reason, percentage or pending request. Before the contract
  start, which is not confidential (§6.4), nobody is expected. An end date still
  to come is not used, like on the team calendar (§10): after it the last period goes
  on, so a rota cannot tell that someone leaves. Once it has passed the person has
  left, and the days after it are not working days, so a rota does not plan someone
  whose account is still enabled. Disabling the account takes them out of the answer
  (§2.2). It replaced
  `getAbsencesForUsers()`, `getAbsencesForEveryone()` and `getContracts()`, deprecated
  in 1.0.0-beta.8 and gone before 1.0.0, so the stable contract tells other apps
  availability only.
- **`getWorkingTimeShares($appId, $userIds)`** returns each person's working time
  percentage from each day on, oldest first, a period that only changes the weekdays
  left out, and `null` where HR entered none. Nothing else: no weekdays, start or end
  date, or leave. It answers the same people as `getAvailability()`, and only an app
  listed in the settings (§12); any other gets an empty answer. Each read goes to the
  admin audit log with the app and the people. It is for apps that share work by
  working time, like shifts: 60% over three days and 100% over three days look the
  same in the availability.
- **The type is named as colleagues see it (§8):** `typeKey` `annual` with its label
  is "Vacation", `sick` with its label is "Sick", and null for both is "Absent": sick
  leave the admin or the person hides, and every other type, confidential or not.
  A consumer then learns the dates and nothing else, and shows a neutral "Absent".
  Other apps show their own users what they get here, so they get no more than a
  colleague sees on the team calendar. The shape of `Absence` did not change in
  1.0.0-beta.12; until then an admin setting named every type but the confidential
  ones, or none.

---

## 15. Frontend (Vue 3 + @nextcloud/vue) — Design System & UX

Single-page app mounted from the app's main navigation entry, including the HR/admin
Settings page (§12). Build with Vite (the tree already uses Vite, see `build/frontend`). Use
`@nextcloud/vue`, `@nextcloud/axios`, `@nextcloud/router`, `@nextcloud/l10n`,
`@nextcloud/dialogs`, and `vue-material-design-icons` for icons.

### 15.0 Design principles

The app must feel **native to Nextcloud, pretty, elegant, and playful** — not a
generic form-over-table CRUD tool.

- **Native first, always the design system.** Never hand-roll a control that
  `@nextcloud/vue` already provides. All layout, spacing, radius, elevation, and color
  come from **Nextcloud CSS variables** (`--color-*`, `--border-radius*`,
  `--default-grid-baseline` spacing scale, `--animation-*`). No hard-coded hex colors,
  no custom pixel spacing that ignores the grid baseline.
- **Elegant.** Generous whitespace, a calm neutral canvas (`--color-main-background`),
  content grouped on subtly elevated cards (`--color-background-hover`), one clear
  primary action per view. Density and typography follow Nextcloud defaults — no dense
  spreadsheets except where HR genuinely needs a data table.
- **Playful, tastefully.** Personality lives in small moments, never at the expense of
  clarity or accessibility:
  - Leave types carry a **color + emoji/MDI icon** (🌴 annual, 🤒 sick, 🕊️ special,
    …) used consistently across chips, calendar events, and cards.
  - **Friendly empty states** via `NcEmptyContent` with an illustrative icon and warm
    one-liner ("No requests yet — time to plan a break? 🌴").
  - **Micro-interactions**: gentle transitions on status changes — suppressed under
    `prefers-reduced-motion`. (Decisions themselves stay quiet: approving shows no
    toast or confetti; the updated status chip is the feedback.)
  - **Balance shown as delightful progress rings/bars**, not just numbers — a donut
    ring of the available days out of the entitlement per type, animated on load.
  - Warm, human microcopy throughout (§15.5).
- **Accessible & adaptive (non-negotiable).** WCAG AA contrast in light *and* dark
  themes, full keyboard nav, visible focus rings, ARIA labels, respects
  `prefers-reduced-motion` and high-contrast themes. Playfulness decorates; it never
  carries meaning alone.
- **Responsive.** Works from mobile width up; navigation collapses per Nextcloud
  behavior; tables become card lists on narrow screens. A request row narrower than
  512 px (a phone, or a list next to the open sidebar) stacks: the name and the
  date line wrap instead of being cut, and the waiting time and the chips go under
  them.

### 15.1 App shell & layout (standard three-region Nextcloud frame)

Use the canonical Nextcloud app scaffold so the sidebar, content, and detail sidebar
behave exactly like every other Nextcloud app:

```
NcContent(app-name="absence")
├── NcAppNavigation                         ← LEFT sidebar (primary navigation)
│   ├── NcAppNavigationNew ("＋ New request")   ← prominent primary CTA at top
│   ├── NcAppNavigationItem  My leave           (icon: mdiBeach)
│   ├── NcAppNavigationItem  Approvals  [badge]  (managers and HR; badge = pending count + escalated count for HR)
│   ├── NcAppNavigationItem  Team               (icon: mdiAccountGroup)
│   ├── NcAppNavigationItem  Public holidays
│   ├── NcAppNavigationItem  Handbook           (handbook link, §13.1, when set; new tab)
│   ├── NcAppNavigationCaption "HR"             (HR only)
│   ├── NcAppNavigationItem    Balances
│   ├── NcAppNavigationItem    Statistics
│   ├── NcAppNavigationItem    Who's off
│   ├── NcAppNavigationItem    HR handbook      (HR's handbook link, §13.1, when set)
│   ├── NcAppNavigationItem    Exports
│   └── #footer: NcAppNavigationItem Settings     (HR and admins, §12)
├── NcAppContent                            ← CENTER (the active routed view)
│   └── router-view
└── NcAppSidebar                            ← RIGHT detail sidebar (request detail)
      └── NcAppSidebarTab(s): Details · Coverage · Comments · History
```

- **Left `NcAppNavigation`** is the required primary sidebar. Items are gated by role
  (§2): managers see *Approvals* with a live pending-count `NcCounterBubble`; for HR the
  count adds the escalated requests, which HR decides on that page. HR sees
  the *HR* section (grouped under an `NcAppNavigationCaption`). Every item uses an
  `@mdi` icon. The **`NcAppNavigationNew` "New request"** button sits at the top as the
  single prominent primary action. A page header button that repeats a navigation action
  (*New request* on My leave, *Record absence* on Absences) only shows while the
  navigation is closed, so there is always exactly one.
- **Center `NcAppContent`** hosts the routed view. Every view uses the one page wrapper
  (`src/styles/page.scss`): title and content share the same left edge, clear of the
  navigation toggle; tables and timelines take the full width, forms, lists and cards
  stop at a reading width.
- **Right `NcAppSidebar`** opens when a request is selected, with tabbed detail
  (Details / Coverage / Comments / History) — the standard Nextcloud master-detail
  pattern, used instead of a modal for *viewing* a request. Each comment shows when it
  was written (relative, the full date on hover); the box to add one is labelled
  "Write a comment".
- Route with `vue-router`; deep-link each view (`#/my`, `#/approvals`, `#/team`,
  `#/hr/balances`, …). A link to a request (`#/requests/{id}`, from notifications,
  Activity and the dashboard) opens it in the sidebar over the page it belongs to for
  the viewer: *My leave* for their own, *Approvals* when it waits there for them,
  otherwise *Absences* for HR and *Team* for everyone else. The link's query
  (`?sick=back`) is kept.

### 15.2 Views

- **My leave** (`#/my`) — a **"next break" hero** (gradient card with a countdown to,
  or "enjoy your leave!" during, the soonest upcoming approved leave). The countdown
  is in whole days until the leave is **under 48 hours away**, at which point it ticks
  in seconds (`H:MM:SS`, tabular figures) under the eyebrow *Almost there* — "1 day to
  go" is a poor description of an afternoon. The ticking element carries `role="timer"`,
  which is silent by default: an `aria-live` region here would read the clock aloud
  every second. The page's clock also keeps the day count honest across midnight for a
  tab left open, and only commits a new value when the rendered text can have changed,
  so a hero reading "12 days to go" does not re-render the request list once a second
  all year. Then one compact
  **balance card** per counting leave type: an animated **balance ring** (the available
  number **counts up** on load) beside a **breakdown ledger** (base allowance
  + carry-over ± adjustment = entitlement, minus used and pending → **available**).
  Below, two **monthly `BarChart`s** for the current year — approved leave taken per
  month and sick days per month (empty months at zero; a year without sick days shows
  the line "No sick days in {year}" in place of an empty sick chart), then the
  list of my requests. Each row carries a
  leave-type **accent stripe** and a status chip, hover-lifts, and animates in/out via
  `<TransitionGroup>`. While loading, a **skeleton** placeholder shows instead of a
  spinner. The empty state uses an **animated palm illustration** + warm copy + CTA.
  Selecting a request opens the right `NcAppSidebar`.
- **New/Edit request**: an `NcDialog` form: the title is its heading and accessible
  name, only the fields scroll and the **Cancel / Send request** buttons stay in view.
  Fields in order: leave-type picker (`NcSelect` showing
  color+icon; employees only see **self-requestable** types — sick leave is excluded,
  §5.6), **From / To** date fields using the standard native picker
  (`NcDateTimePickerNative`, locale-formatted), and a required **Working days** number
  field (`NcTextField type="number"`), prefilled and editable (§7). Its hint is muted
  and turns into a warning only when the number entered differs from what the dates
  add up to. A **live preview** shows the type's emoji and the day count in the type
  colour with the type name under it, and the balance impact as *before → after* plus
  a fill bar. Then the notes: negative `available`
  shows an inline `NcNoteCard type="warning"` (warn, don't block), and a second
  note names the **colleagues already off** during the picked dates (§8), debounced
  as the dates move, one entry per person, "and N more" past three. For types with
  `requires_replacement`, a **mandatory replacement picker** (`NcSelect` + org-wide
  user autocomplete, self excluded) comes next, then the optional reason
  (`NcTextArea`, labelled "(optional)" unless the type requires a note). Submit
  disabled until valid.
  **Editing** keeps the request's own leave type picked and offered, marked
  "(disabled)" when it was disabled since, and saves the type only when it was changed.
  The replacement is saved with every edit: an emptied picker, or a type that asks
  for none, removes the stored one (`replacementUid: ''`).
- **Record absence** (HR only) — the *same* dialog opened in **HR mode** from the HR
  nav: adds an **employee search** (`NcSelect` with user autocomplete) and offers *all*
  enabled types (including sick), starting on **Sick leave** when that type is enabled,
  with the confidential types as categories of sick or family leave (§5.7);
  the balance preview is hidden (it's another person's
  leave). The primary button reads **"Record absence"** (not "Send request": there is no
  request/approval flow). Submitting posts `employeeUid` and books the leave directly
  as approved (§5.6).
- **Approvals** (managers) — queues (team + escalated) with a skeleton on the first
  load only (a refresh keeps the list in place, and the decided row leaves it), rows with the
  same accent-stripe/transition treatment, soonest start date first. Instead of a status
  chip (every row waits) a row says what the decision needs: how long it has waited
  (since it was asked for, a withdrawal since the withdrawal), the days of the type
  *available after* approval (left out for a type that counts against nothing), and a
  warning chip naming a team mate off on overlapping days ("Alice Martin off too",
  "and N more"; the team and statuses of §8, names only, never a type). Withdrawals
  keep their chip. The list asks for this with `decision` (§14). Opening one reveals the request **progress
  stepper** and **coverage panel** (§8) in the sidebar with a conflict warning when the
  threshold is met. **Approve** is the primary `NcButton` and **Decline** a secondary
  one; Decline unfolds the reason box below them and moves the focus into it (a reason
  is required), and only its final **Decline request** button is red (`error`). A
  successful approve updates the list quietly (no toast or confetti). After a decision
  made on this page the sidebar moves on to the next request waiting: the one after it
  in the list, else the one before it, with the keyboard focus on its heading, so a
  queue is decided without going back to the list. With none left the sidebar closes,
  the list shows its empty state and the focus goes to the page title. A decision made
  anywhere else (a profile opened from a notification, *Absences*) closes the sidebar
  and refreshes the open lists, as before.
- **Team / Who's off** — a **Gantt-style month timeline** (`TeamTimeline`, §15.7):
  a sticky avatar rail with continuous rounded leave **pills** (colored by type, hatched
  while pending), shading of the weekend of the viewer's locale, each person's public holidays, a "today" line, month navigation + a "Today" jump,
  and a legend. A colleague's leave reads "Vacation", "Sick" or "Absent" (§8), in the
  colours of the `annual` and `sick` types and neutral grey; the legend lists each
  once, after the types on show. Every day of the month fits the width; when a day column would get
  narrower than 24 px the day area scrolls sideways and the name rail stays in place.
  `scope="team"` for managers and employees (an employee's team includes their own
  manager, §8), `scope="company"` for HR. Every pill is a button that opens a small
  popover (`AbsenceDetailsPopover`, `NcPopover`) with the person's name, the type as
  this viewer may see it (the pill's own label: "Vacation", "Sick" or "Absent" for a
  colleague, §8), the dates and, until approved, the status ("Pending", "With HR"),
  so touch and keyboard users get what the mouse sees in the tooltip. Escape closes
  it and focus goes back to the pill. With `selectable` a pill opens the request
  in the sidebar instead, in one click, since the sidebar has every detail; only
  *Who's off* sets it, because HR may read every request the org-wide calendar shows while a
  team timeline can include leave the viewer is not allowed to open.
- **Absences** (`#/hr/absences`, HR only) — the counterpart to *Record absence*: the
  full list of recorded absences with filters for employee (user autocomplete), leave
  type, status and year, paged with a "Load more" button. Rows are the same
  `RequestListItem` as elsewhere (with the person's days of that type still to book,
  "N available", for a single year) and open the detail sidebar, whose **Edit** and
  **Cancel** controls are what let HR correct a wrong vacation or sick day (§5.6).
  People are named, never printed as user ids: requests are serialized with an
  `employeeName` (display name, or *Deleted account* when no account has the uid),
  and the sidebar names the employee under its title whenever the leave is not
  the viewer's own.
  An **Import leave** button next to *Record absence* opens the leave import (§6.5):
  paste or pick the JSON, **Review** shows per person the entries, days and skipped
  duplicates (or every invalid entry, and that nothing was imported), then
  **Import N entries** writes them.
  Accepts `?employee=&employeeName=&type=&status=&year=` so other views can deep-link
  into it — the *Sick leave* overview does, from each employee row.
- **Manager** (people with direct reports who are not HR, HR has the same list of
  everyone): *Absences* (`#/team/absences`), HR's *Absences* list read only and
  limited to their direct reports (`scope=reports`, §2.1), whoever recorded the leave,
  with the same filters; the employee filter offers their reports. "See all their
  absences" on a report's profile opens it filtered to that person.
- **HR** (HR group only): *Employees* (§13: one row per person with region code,
  working days, contract, start, manager and the year's days, taken, available and sick
  days; filter chips, search, "Load more", the employee editor from each row's *Edit*,
  skeleton on load; `#/hr/balances` redirects there), *Statistics* (stat tiles + a **`LineChart`** area for monthly trend and a
  **`DonutChart`** with legend for by-type, following the `dataviz` palette & a11y
  rules, themed to Nextcloud vars), *Who's off* (org-wide Gantt timeline); both pages narrowed by group, manager and
  country or region with the people filter of the exports, *Exports*
  (a month or a date range, group, manager, country or region, type and status, + CSV
  buttons), and *Export current view* on the Absences list downloads the list as it is
  filtered (with a year picked), plus entitlement / leave-type / public holiday management.
- **Profile** (`#/profile`, `#/profile/:uid`) — the first entry of the navigation. The person's
  vacation balance and next leave (HR edits the vacation days there with the entitlement
  editor of the Employees list, §13): on one's own profile the ring and a link to *My
  leave* for the details, on someone else's the ring with its ledger. Next to it, a
  month calendar of their absences, its weeks starting on the viewer's first day of the
  week (§16): approved leave in force only (§3.1), on working
  days, with their non-working days hatched and the public holidays of their region code;
  each leave shows its type's emoji, and its name where the card is wide enough, "Absent"
  for a confidential type unless the viewer is HR (§5.7); its tooltip names who covers,
  with their days when there are several (§5.1). The labelled entry (the first day of
  a leave and of each week it runs into) is a button that opens the same details in a
  popover, with the dates, as on the team timeline. The days the person covers for a
  colleague on leave in force show as a dashed 🤝 entry, "Covering for <name>", whose
  labelled entry opens a popover with the days they cover, from
  `GET /api/v1/employees/{uid}/covering` (the person and HR always, their manager while
  the team calendar is shared, §10; a failed read leaves them out). It goes back at most 12 months
  from the current one and forward without limit, and links to the full list (*My leave*
  for the person, *Absences* for HR, *Team* for the manager). It reads the request list
  (`mine`, `hr` with the employee, or `reports` filtered to the person) and
  `GET /api/v1/holidays/applying`. Then their region code
  (editable by the person: *Save* first shows the change dialog of §7.2), the number of
  public holidays this year and the next ones with a link to the list, on one's own
  profile while the admin lets colleagues see sick leave a *What colleagues see* card
  with the switch *Hide my sick leave from colleagues* (§8, §10.1), the
  contract (§6.4: read-only, editable by HR; the "Since" line of today's working pattern is
  left out when it began on the start date, and the note says who sees it, "you, your
  manager and HR" on one's own profile), the carry-over rule (§6.2: the person's own or
  the company setting, read-only; HR edits it with *Use the company setting*, *No
  carry-over*, *Up to a limit* or *Unlimited*, the limit and the expiry day under it with
  the company's value as helper text, and a note on the year the change applies from),
  sick days this year (HR only when sick
  leave is a confidential type, §5.7), and the history of
  changes (the person and HR only). The person, their manager and HR may open it
  (`GET /api/v1/profiles/{uid}`), the same rule as balances. An account that does not
  exist is refused with the same 403 as someone else's profile; only HR, who may open
  every profile, gets a 404. A refused profile is an `NcEmptyContent` with the person's
  name, "Only {name}, their manager and HR can see this profile." and a link back to the
  Team view. The name comes from the people search, which follows the admin's
  user-enumeration settings; a person it does not reveal is named by their user id.
  Links to the person's card in
  Contacts, where managers and teams are kept, when Contacts is enabled.
- **Settings** (`#/hr/settings`, HR and admins, §12): One section per row, title and
  short description on the left, fields on the right: *Who is who*, *Vacation*,
  *Approvals*, *Calendar*, *Emails*, *Public holidays*, *Handbooks*, *Retention* (with a
  warning that deleting is permanent), *Leave types*. Fields save on change (`NcTextField`,
  `NcSelect`, `NcCheckboxRadioSwitch`); the employees group goes through the
  confirmation `NcDialog` of §12; *Manage leave types* opens an `NcModal` listing every
  type with an edit form (key on creation only, emoji, name, colour, flags, enabled).

All list/loading transitions and the illustration animations are suppressed
under `prefers-reduced-motion`.

### 15.3 Required @nextcloud/vue component inventory

Build exclusively from these (extend only for a genuine gap):
`NcContent`, `NcAppNavigation`, `NcAppNavigationNew`, `NcAppNavigationItem`,
`NcAppNavigationCaption`, `NcAppContent`, `NcAppSidebar`,
`NcAppSidebarTab`, `NcButton`, `NcModal`/`NcDialog`, `NcSelect`,
`NcDateTimePickerNative`, `NcTextField`, `NcTextArea`, `NcCheckboxRadioSwitch`,
`NcNoteCard`, `NcEmptyContent`, `NcLoadingIcon`, `NcAvatar`, `NcUserBubble`,
`NcCounterBubble` (nav badges), `NcActions`/`NcActionButton` (row menus),
`NcChip`/status pills, `NcListItem`, `NcSettingsSection`, `NcPopover` (absence details),
`NcDateTimePickerNative` (From/To in the dialog + HR filters), `NcTextField` (manual
working days). Icons from `vue-material-design-icons`. (The Dashboard widget is an API widget, §15.6, not
`NcDashboardWidget`.)

App-specific components built on top of the above (see §15.7): `BalanceRing`,
`BalanceCard`, `StatusChip`, `LeaveTypeChip`, `RequestListItem`, `RequestDialog`,
`RequestSidebar`, `RequestStepper`, `CoveragePanel`, `TeamTimeline`,
`AbsenceDetailsPopover`, `SkeletonList`, `PalmIllustration`, `DonutChart`, `LineChart`, `BarChart`.

### 15.4 Visual language

- **Status colors** map to Nextcloud semantic vars — but chips render the label using
  the **contrast-optimised `--color-*-text`** variants (`--color-warning-text`,
  `--color-success-text`, `--color-error-text`; muted `--color-text-maxcontrast` for
  cancelled) on a **solid tint** (`color-mix(... 18%, --color-main-background)`) with a
  subtle border — so labels stay legible in both themes. `PENDING`/`ESCALATED` →
  warning, `APPROVED` → success, `REJECTED` → error, `CANCELLED` → muted,
  `WITHDRAWAL_PENDING` → warning.
- **Leave-type color** comes from `absence_leave_types.color` (§3.2) and is the single
  source for chips, the row **accent stripe**, calendar/timeline pills, chart segments,
  and ring segments — consistent everywhere. Leave-type chips pull their text 50%
  toward `--color-main-text` for contrast (colors are arbitrary/HR-defined).
- **Elevation & shape**: cards use `--border-radius-large` and hover
  `--color-background-hover`; never custom shadows outside Nextcloud tokens.

### 15.5 Microcopy & tone

Warm, concise, human, translatable. Examples (final strings via l10n):
empty my-leave → "Nothing booked yet — your next adventure starts here 🌴";
request sent → "On its way ✈️";
escalation → "Your manager's been quiet, so HR will take a look." Decisions are
deliberately quiet — approval shows no toast, and neither does cancelling or
withdrawing (the sidebar shows the new status, §5.3). Clarity always wins:
error and validation copy stays plain and helpful.

A balance has one headline word and number: **Available** (entitlement − used −
pending, §3.4). The balance ring, the ledger, the request detail (short lines:
Available, Used, Pending), HR's *Employees* list and the dashboard widget all use
it. Labels inside components are in sentence case, not uppercase.

### 15.6 Dashboard widget (implemented, role-aware)

A Dashboard tile that adapts to the viewer's role:

- **Every employee** sees a balance summary line (available annual leave, used,
  pending) followed by their own upcoming/pending leave (type + date range + status).
- **Line managers** additionally see their team's requests awaiting a decision.
- **HR** additionally sees the escalated queue across the whole company.

Every item deep-links into the app (`#/requests/{id}` or `#/my`); the list is capped
at the dashboard's requested limit with a friendly empty state.

Implemented as an **API widget** (`OCP\Dashboard\IAPIWidgetV2` + `IAPIWidget` for
back-compat + `IIconWidget` for the palm-tree icon), registered via
`registerDashboardWidget()`. The core Dashboard renders the item list, so no separate
frontend bundle is required. (A richer custom-rendered variant with a balance ring and
grouped sections — via `OCA.Dashboard.register()` and its own JS entry — is a possible
future enhancement.)

### 15.7 Custom components & motion

Signature components built on top of `@nextcloud/vue`:

- **`BalanceRing`**: animated SVG donut of the available days out of the entitlement
  for one leave type, labelled "available"; the arc grows and the centre number counts
  up on load.
- **`BalanceCard`** — a My-leave card pairing a compact `BalanceRing` with the
  breakdown ledger (base + carry-over ± adjustment = entitlement, − used − pending
  → available, right-aligned beside the ring).
- **`TeamTimeline`** — Gantt-style month view: sticky avatar rail, continuous rounded
  leave pills (hatched while pending, each a button opening its details in an
  `AbsenceDetailsPopover`), weekend and public holiday shading, "today" line, month
  nav.
- **`RequestStepper`** — horizontal progress stepper (Requested → Review/With HR →
  Approved/Declined/Cancelled/Withdrawing) shown atop the sidebar Details tab.
- **`RequestSidebar`** — master-detail sidebar with Details (stepper + facts + actions),
  Coverage, Comments, and History (§3.7) tabs; a loading state while the request is
  fetched, and a confirmation dialog before a cancel or withdrawal (§5.3).
- **`SkeletonList`** — shimmer placeholder shown while lists load (instead of a spinner).
- **`PalmIllustration`** — animated empty-state SVG (swaying palm, bobbing sun) that
  **follows the calendar**: blossom and a passing bird in spring, full sun in summer,
  fronds turning and shedding in autumn, a snow-capped island and snowfall in winter.
  Meteorological seasons, flipped for southern-hemisphere users off the country
  already chosen for public holidays — no new setting, and no snow in a Sydney
  January. A `season` prop forces one for screenshots and tests.
- **`DonutChart` / `LineChart`** — dependency-free, theme-aware SVG charts for HR stats
  (by-type donut with legend; monthly-trend area line). **`BarChart`** (same family)
  powers the monthly leave-taken and sick-days charts on My leave.
  The line and bar charts size their view box to the measured width, so axis and value
  labels render at `--font-size-small` at any width; an axis skips labels only when
  neighbours would overlap.
- **`StatTile`**: the headline figure tile of the HR pages. One neutral style for
  every tile (no per-tile tint or accent), with a material design icon. HR section
  headings use material design icons too; emoji stay for leave types, which HR picks.
- **`StatusChip` / `LeaveTypeChip`** — contrast-optimised pills (§15.4).

**Motion policy:** every animation (ring count-up, list `<TransitionGroup>`, timeline
pills, skeleton shimmer, illustration, stepper pulse, chart draw) is disabled
under `prefers-reduced-motion: reduce`.

---

## 16. Internationalization

- Target the **latest stable Nextcloud (34)** with **full multi-language support**.
- All user-facing PHP and JS strings wrapped in translation functions
  (`$l->t(...)` / `t('absence', ...)`). Provide `l10n/` structure and `.pot`
  extraction via the standard Nextcloud transifex/`translationtool` setup.
- Dates/numbers localized via Nextcloud locale APIs; week-start respects locale.
  The first day of the week is the one of the personal settings, else of the locale
  (`getFirstDay()`): the profile calendar starts its rows there, and the working days
  of a contract are listed and picked in that order. Weekdays are stored and sent
  as ISO numbers, 1 (Monday) to 7. Saturday and Sunday stay the weekend of the profile
  calendar, on which no leave shows; the team timeline only shades the days
  and uses the weekend of the viewer's locale.
- Seeded leave-type labels use translatable defaults.
- A translation with a placeholder that carries user text (a name, a label, a search)
  and that Vue renders as text (mustache, attribute, toast) passes
  `{ escape: false, sanitize: false }`: Vue escapes it already. Escaping shows "R&D" as
  "R&amp;D", and sanitizing drops anything that looks like a tag ("Ann <Lee>" becomes "Ann "). The app has no `v-html`; a string headed for HTML
  would keep both.

---

## 17. Security & Data Protection

- Strict server-side authorization on every endpoint via a central `PermissionService`
  (is-owner / is-manager-of / is-HR / is-admin).
- An employee may only read their own data; a manager only their reports; HR all.
- Sick-leave reasons/notes are sensitive: never expose reason/note text to peers.
- Colleagues and other apps see three words of anybody's leave, never its type:
  "Vacation", "Sick" or "Absent" (§8), on the timeline, the team calendar, in the
  status and the out-of-office (§10, §10.1) and through `IAbsenceProvider` (§14b).
  Each person can hide their sick leave as "Absent", and the admin can do so for
  everyone; nothing reveals more.
- Attachments are encrypted at rest with the instance secret (§3.8), as
  server-side encryption does not reach appdata.
- Full audit trail on three levels: per-request history (§3.7), the Activity feed,
  and an admin audit log entry per action (§11) for all decisions, overrides, and
  balance edits.
- Input validation and rate-limiting on create/edit endpoints
  (`#[UserRateLimit]` where appropriate).
- GDPR: a `OCP\User\Events\UserDeletedEvent` listener purges a deleted user's leave
  data, takes back the notifications about their requests and their manager changes and
  the comment notifications that quote them, and nulls them where they acted on other
  people's records; names are then shown as *Deleted account*. A purge that fails is
  kept in `absence_purge_retry` and run again daily until it goes through, unless an
  account has that uid again. `occ absence:purge-deleted-users` lists the uids the
  tables still name that no account has (an account deleted while the app was disabled)
  and purges them with `--force`. It never runs on its own: while a user backend such
  as LDAP cannot be reached, every account it holds looks deleted.
- Personal data export: a user migrator (`OCP\UserMigration\IMigrator`, id `absence`)
  adds the person's own Absence data to the export of the *User migration* app
  (`occ user:export`, or *Data migration* in the personal settings), as JSON under
  `absence/`: `requests.json` (each request as its detail reads for them, with the
  comments, history and attachment list they see), the files of those attachments
  under `attachments/<id>/`, `balances.json` (this year and every year with
  entitlements or leave), `contract.json` (employment, contract periods, their own
  carry-over rule and the history), `leave-types.json` (the types they may know) and `settings.json` (their
  region code). What the API withholds from them stays out: the category and content of a
  confidential absence and its files (§5.7), the disability flag (§5.8) and the
  entitlement history. HR answers requests for that part. The import brings in
  nothing: leave records belong to the employer's instance, so it only says so and
  never fails the migration.
- Storage limitation: two retention settings (§12) delete leave a set number of
  years after it ended, and everything about a former employee but their contract
  dates a set number of years after their contract end date (§9). Both are 0 by default: until someone chooses a
  period, records stay until the account is deleted. The periods are a decision for
  HR and the works council, not a default the app can pick. Deleting is permanent:
  backups aside, nothing brings the records back, and past balances, reports and
  statistics no longer count them.

---

## 18. Testing

- **PHPUnit** unit tests for services (BalanceService, PermissionService, carry-over,
  the replacement/state-machine logic) and mappers, plus integration tests for
  controllers. Aim for high coverage on the balance/state-machine logic.
- **Frontend** unit tests (Vitest) for balance preview and date logic; component
  tests for the request form.
- **State-machine tests** covering every transition in §4, including edit/withdrawal
  and escalation edge cases and year-boundary accounting.
- Lint/format per repo standards (`composer cs:check`, `psalm`, `eslint`, `stylelint`).

---

## 19. Deliverables & App Skeleton

As built:

```
apps/absence/
├── appinfo/
│   └── info.xml            # id=absence, ns=Absence, NC 34–36, nav entry, jobs, notifier, activity, repair steps, settings
├── composer.json           # OCA\Absence\ autoload, dev deps (phpunit, psalm, cs-fixer, nextcloud/ocp)
├── package.json            # frontend deps (@nextcloud/vue 9, vue 3, @nextcloud/vite-config)
├── vite.config.js          # inlineCSS injection → js/absence-*.mjs
├── psalm.xml
├── img/                    # app.svg (white), app-dark.svg (black) — account-clock glyph
├── lib/
│   ├── AppInfo/Application.php   # registers Notifier, Dashboard widget, UserDeleted listener
│   ├── Controller/         # Page, Request, Balance, Entitlement, Coverage, Calendar,
│   │                       # LeaveType, Report, Export, Config (+ ApiControllerTrait)
│   ├── Db/                  # LeaveRequest, LeaveType, Entitlement, RequestComment,
│   │                       # RequestEvent + matching QBMappers
│   ├── Service/            # ConfigService, ManagerResolver, PermissionService,
│   │                       # BalanceService, RequestService, CoverageService, CalendarService,
│   │                       # NotificationService, ActivityPublisher, ReportService, ExportService,
│   │                       # EntitlementService, SessionService
│   ├── BackgroundJob/      # EscalationJob, ReminderJob, YearRolloverJob
│   ├── Dashboard/AbsenceWidget.php   # role-aware API widget (§15.6)
│   ├── Notification/Notifier.php
│   ├── Activity/           # Provider + Setting
│   ├── Exception/          # AbsenceException + Validation/Forbidden/NotFound/Conflict
│   ├── Migration/          # Version1000Date… schema; Version1001/1002/1003 (columns);
│   │                       # SeedLeaveTypes; RemoveAuditLogCondition (§11)
│   ├── Settings/           # Personal (the app settings are an in-app page, §12)
│   └── Listener/UserDeletedListener.php   # GDPR purge (§17)
├── src/                    # Vue 3 SPA: App.vue, router, store, api,
│   │                       # utils/ (dates),
│   │                       # views/ (MyLeave, Approvals, Team, hr/*, settings/PersonalSettings),
│   │                       # components/ (BalanceRing, BalanceCard, StatusChip, LeaveTypeChip,
│   │                       # RequestListItem, RequestDialog, RequestSidebar, RequestStepper,
│   │                       # CoveragePanel, TeamTimeline, SkeletonList,
│   │                       # PalmIllustration, DonutChart, LineChart, BarChart)
│   └── {main,personal-settings}.js
├── templates/              # main.php, personal-settings.php (mount points)
├── tests/                  # phpunit.xml
├── README.md
└── SPECIFICATION.md        # this file
```

Note: `CalendarSyncJob` from the original plan is not needed: the calendars are built
from the leave on every read (§10).

**Definition of done for phase 1 — all met:**
- ✅ Employee can apply; manager can approve/reject; HR sees overview, stats, export.
- ✅ Full balance tracking with entitlements + carry-over.
- ✅ Full-day requests, configurable leave types, manually entered + manager-verified working-day counts (§7).
- ✅ Notifications (bell), email, activity, **and the admin audit log** for all state changes.
- ✅ Escalation to HR on manager non-response.
- ✅ Edit/cancel/withdraw workflow with balance restoration.
- ✅ Approved leave shown in Nextcloud Calendar (personal + team), gone on cancellation.
- ✅ Coverage conflict warnings for managers.
- ✅ Per-request history timeline visible to employee/manager/HR (§3.7, §15.1).
- ✅ Role-aware Dashboard widget (§15.6).
- ✅ Multi-language, NC 34, lint-clean; core logic covered by executable tests.

**Phase 2 (nice-to-have):** file attachments for doctor's notes (§3.8), ICS import
for public holidays, percentage-based coverage thresholds, department analytics dashboards,
a richer custom-rendered Dashboard widget,
mobile-tuned views.

---

## 20. Summary of Key Decisions (from requirements interview)

| Topic | Decision |
|-------|----------|
| Approval flow | Manager approves; HR escalation & override; HR handles no-manager cases |
| Manager source | `IUser::getManagerUids()` — the NC 34 manager account field (denormalized per request); no `IAccountManager::PROPERTY_MANAGER` exists |
| Leave types | Annual/paid, sick, unpaid, special (configurable; color + emoji icon; `employee_requestable` flag) |
| Sick leave | HR-recorded (no approval, not self-requested); visible to employee/manager/HR, and as "Sick" to colleagues unless the person or the admin hides it (§5.6, §8) |
| Replacement | Mandatory for annual/unpaid/special (org-wide picker); replacement gets a push notification on approval and on cancellation (§5.1) |
| Balances | Full tracking: entitlement, used, pending, remaining, available, carry-over |
| Calendar | Nextcloud Calendar via CalDAV (personal + team), built from the leave on every read |
| Notifications | Nextcloud notifications + email + activity stream + admin audit log |
| Public holidays | A list HR maintains by region code, with a JSON import (§7.2); never used to recompute working days |
| Working days | Entered manually by the employee, verified by the manager (no auto-calc, no region) |
| Coverage | Team overlap view + conflict warnings for managers |
| Granularity | Whole dates and full days only, no half days (§3.3) |
| HR reports | Per-employee balances, company trends/charts, CSV/Excel export, who's-off calendar |
| What colleagues see | "Vacation", "Sick" or "Absent", never the leave type: timeline, team calendar, status, out-of-office, other apps (§8) |
| Status and out-of-office | Leave in force sets the predefined user status and the Availability out-of-office (vacation, sick or out of office, naming the replacement), the contract days switch the working hours; the person's own status and out-of-office are kept; on by default, an admin switch (§10.1) |
| Lifecycle | Full edit workflow (edit/cancel/withdraw with re-approval + balance restore) |
| HR role | Configurable Nextcloud group (none until an admin chooses it) |
| Escalation | Auto-escalate to HR after a configurable pending window |
| History | Per-request timeline (§3.7) shown to employee/manager/HR |
| Dashboard | Role-aware API widget (§15.6) |
| Platform | Nextcloud 34 (compatible up to 36), standard PHP + Vue 3 app, full multi-language |

---

## 21. Implementation notes (deltas from the original design)

Recorded during the build so the spec matches the code:
- **Vacation days in the profile history** (§6.4, §6.4a): changes of someone's
  vacation days only read in the entitlement history, apart from their contract and
  carry-over rule. A change made by hand now also goes to the profile history, and
  the timeline puts the profile, the vacation days and the leave of a year together.

- **Manager resolution** uses `OCP\IUser::getManagerUids()` (§2.1). The originally
  proposed `IAccountManager::PROPERTY_MANAGER` does not exist in NC 34 — the manager
  relationship lives on `IUser`, not in the account-properties list.
- **Audit logging** (§11) was added: an admin audit log entry and an info-level
  `nextcloud.log` line per important action, with ids only.
- **Per-request history** (§3.7, `absence_request_events`) was added and surfaced in
  the sidebar History tab, written from the same `audit()` call site.
- **Dashboard widget** (§15.6) implemented as a role-aware `IAPIWidgetV2` (no custom
  frontend bundle).
- **Leave types** carry an `icon` (emoji) column in addition to `color` (§3.2), used
  consistently across chips, calendar, timeline and the widget. UI chips use
  Nextcloud's contrast-optimised `--color-*-text` variables on solid tints for
  readability in both themes (§15.4).
- **App icon** is a palm tree: `img/app.svg` is white (for the coloured top bar, which
  the server inverts on bright backgrounds); `img/app-dark.svg` is black (for light
  surfaces — settings, notifications, activity).
- **Default entitlement** falls back to the configured default only for the `annual`
  type; other counting types start at zero until HR grants an entitlement, and
  carry-over rollover only processes employees/types that already had an entitlement,
  plus the annual type of employees on the default (avoids fabricating balances).
- **Frontend build**: standalone per-app `@nextcloud/vite-config` with
  `inlineCSS: { relativeCSSInjection: true }`, so a single `Util::addScript` styles the
  whole app (no separate stylesheet to enqueue). Output: `js/absence-*.mjs`.
- **CalendarSyncJob** was dropped — synchronous CalDAV writes on decision suffice for
  phase 1 (§10, §19).
- **Platform range** widened to NC 34–36 in `info.xml`.
- **Sick leave is HR-recorded, not self-requested** (§5.6): added an
  `employee_requestable` flag to leave types (sick = false), a migration to add it on
  existing installs (`Version1002…`, app bumped to 1.0.2), HR create-on-behalf via an
  `employeeUid` on `create`, and a "Record absence" HR action (employee search + all
  types) in the frontend. Employees no longer see sick leave in their request picker.
  The "Approved" chip and approval stepper are hidden for HR-recorded approved leave,
  and only HR may edit/cancel it (`canModify`).
- **Manual working days; no public holidays/region** (§7): removed the automatic working-day
  calculation and the whole public-holiday/region concept. The employee now enters
  `working_days` (validated `> 0`), the manager verifies it, and balances/trends attribute
  it to the request's start year/month. Deleted `WorkingDayCalculator`, the
  `Holiday`/`HolidayMapper`/`HolidayController` + routes, the personal settings page
  (region), the admin "default region" option, the frontend `RangeCalendar` + client-side
  working-day helpers; the request dialog uses the standard native date pickers plus a
  manual "Working days" field. App bumped to 1.0.4. (The `absence_holidays` table is left
  as an unused orphan on already-installed instances.)
- **Working-day prefill** (§7.1, added after the public holidays feature was removed): the
  request dialog prefills `working_days` from the user's Availability weekdays and a
  lazily-loaded `date-holidays` dataset, configurable in a personal-settings section on
  the Availability page. Purely client-side convenience — the server still stores the
  number as entered.
- **Escalation & reminder windows count working days** (Mon–Fri approximation, §5.4):
  a request filed on Friday does not burn its manager's window over the weekend.
- **One in-flight edit per approved request** (§5.3): a second superseding edit is
  rejected with 409 while one is pending.
- **Mandatory replacement** (§5.1): a `requires_replacement` leave-type flag (annual/
  unpaid/special = true) + a `replacement_uid` on requests (`Version1003…`, app bumped
  to 1.0.3). The request dialog shows a mandatory org-wide user picker; the backend
  validates it; the replacement gets a **push notification** on approval and on
  cancellation of approved leave (new `replacement_assigned` / `replacement_cancelled`
  notification + email subjects). Shown in the request sidebar.
- **UI polish pass** (§15.2, §15.7): skeleton loaders, leave-type accent stripes +
  list transitions, count-up balance rings, a "next break" hero, an animated palm
  empty-state, approval confetti (since removed, see below), a Gantt-style team
  timeline, a request progress
  stepper, a visual range-calendar picker with presets + a live balance bar, and
  upgraded HR charts (donut + area line + stat tiles). All motion respects
  `prefers-reduced-motion`.
- **My-leave overview & quieter decisions** (§15.2, §15.7): each balance ring gained a
  **breakdown ledger** beside it (`BalanceCard`: base + carry-over ± adjustment =
  entitlement, − used − pending → available) and the view gained two **monthly
  `BarChart`s** (approved leave taken, and sick days, for the current year — always
  visible, empty months at zero; multi-month requests are split across months
  pro rata by calendar days). The approval **confetti and "Approved — enjoy! 🎉"
  toast were removed** (decisions are quiet; the status chip is the feedback), the
  sidebar's dangling Settings link was dropped (no personal settings, §12), the
  reason field is labelled "(optional)" when the type doesn't require a note, and the
  HR record dialog's primary button reads **"Record"** instead of "Submit request".
  Fixed: `workingDays` was not accepted by the create endpoint (every new request
  failed validation), and page titles now clear the floating navigation-toggle button.
- **Integration API** (§14b): `IAbsenceProvider` and `LeaveRequestChangedEvent` let
  other apps plan around absences without reading the tables. Events are queued while
  `RequestService` runs a transaction and dispatched after the outermost commit.
  The type first came for every type that wasn't `hr_only`, sick leave included,
  whatever the visibility setting, with a `confidential` flag on the HR-only ones. It
  then followed the shared-calendar visibility (null unless `reveal`), and the flag
  went: a breaking change for consumers of `Absence::$confidential` and of the type
  under the neutral default. It now names `annual` and `sick` only (§8, §14b).
- **Public holidays are back as a hand-kept list** (§7.2). The removed feature computed
  working days from them; this one does not: a plain list per region code in the
  existing `absence_holidays` table (plus `created_by`/`updated_by`), with a JSON import
  and export (page and `occ`), a change history, and an HR switch that lets everyone
  edit it. Other apps read it through `getPublicHolidays()`.
- **Public holiday region code instead of a detected country** (§7.2): the personal settings
  ask for the region code and show what a change does before saving it. The guess from
  locale and phone number is gone, and so is the `date-holidays` dependency: the
  prefill reads the list.
- **Contract data and a profile page** (§6.4, §15.2): HR enters start and end dates and
  the working pattern from a date on; the prefill reads those weekdays instead of the
  ones people set for themselves, which become a contract period on the upgrade
  (`Version1018…`, §6.4) and are then deleted. The
  personal section on the Availability page is gone: the region code moved to the
  profile page.
- **Shorter table names** (`Version1013…`, `Version1014…`): three tables were renamed
  for Oracle's 30-character limit. Each is copied in one transaction, and the old table
  is only dropped when the new one holds at least as many rows; otherwise the upgrade
  stops with the old table intact.
- **HR → Employees** (§13, §15.2): the *Balances* page became a list of every employee
  with their region code, contract, manager and the year's days, flagging missing data,
  from one HR-only endpoint (`GET /api/v1/employees`) that costs a fixed number of
  queries. The per-type balance rows and stat tiles went with the old table; each
  counting entitlement is still edited from the row's menu, and the balances export
  is the header's *Export* button.
- **Employees as JSON** (§6.5): HR edits everybody's region code, dates and contract as
  one JSON list on the Employees page, reviews what changes, and applies all of it or
  nothing; `occ absence:export-employees` and `absence:import-employees` wrap the same
  service. Region codes HR sets go to the history and, unlike the person's own changes,
  to the admin audit log. The uid or e-mail lookup of the entitlement import moved to
  `EmployeeDirectory` so both imports share it.
- **Region code reminders** (§7.2): HR notifies the employees without a complete region
  code (none, or a country that has regional public holidays), at most once a week each;
  completing the code takes the notification back.
- **Settings moved into the app** (§12, §15.2): the declarative Administration →
  Absence form and its section are gone. A Settings page in the app navigation footer
  (`SettingsService`, `/api/v1/settings`) is open to HR and admins; only admins change
  the HR group. Changing the employees group previews who leaves and joins before it
  is confirmed. The setter now rejects malformed values (text or fractions for day
  counts, non-booleans for switches) instead of casting them. Leave types got their
  first management UI there. The holiday-editing switch moved there from the *Public
  holidays* page, and `PUT /api/holidays/editing` is gone; the setting still goes
  through `HolidayService`, so the public holiday history keeps who switched it.
- **Leave import** (§6.5): HR imports past leave as JSON (HR → Absences, or
  `occ absence:import-leave`), booked as approved HR-recorded leave without
  notifications, activity, CalDAV writes or change events.
- **Read-only personal calendar** (§10): the personal events were first written into
  an ordinary calendar owned by the employee, who could then edit, move or delete
  them, or add their own. The personal calendar is now built from the leave on every
  read by a DAV calendar plugin and is read-only. The public `OCP\Calendar\ICalendarProvider` route was not used: the
  dav app's wrapper for it expects `search()` to return Sabre components, while
  `OCP\Calendar\IManager` consumers expect arrays. Calendar-based user status
  (`OCA\DAV\CalDAV\Status\StatusService`) only reads calendars the dav app stores,
  so it no longer sees personal leave; scheduling free/busy does.
- **Handbooks are links** (§13.1): the built-in handbook pages and their 8.7 MB of
  screenshots are gone; HR links handbooks kept elsewhere (Collectives) in the settings.
- **Replacement away check** (§5.1, §14): it answered every employee about every
  colleague while the team calendar switch was on, counting leave still asked for,
  and refused a uid that is no employee with an error. HR and teammates still get
  leave in force or asked for. Everyone else gets leave in force only, what the team
  calendar carries, and only while that calendar is shared (switched on and the app
  set up). A uid that is no employee gets `null`, like any question left unanswered.
- **Hidden attachments are not found** (§14): downloading or deleting an attachment
  the caller may not see answered 403 while an unknown id answered 404, which told
  how many attachments exist. Both are now a 404 "Attachment not found".
- **Confidential requests in messages** (§5.7, §11): the decision and a declined
  withdrawal carried the decision comment or the refusal, and who wrote it, to an
  employee who doesn't see them in the app, and the reminder carried the reason to
  the manager. Messages now carry only what the recipient reads in the app.
- **Reminders** (§9) went to the employee's current manager even when they could
  no longer decide the request, as once HR made it confidential (§5.7). They go only
  to someone who can decide it now.
- **HR edits nobody else sees** (§5.7, §5.8): an HR edit of the disability flag
  alone wrote an empty "HR edited" history entry the employee and manager read, and
  an activity for the employee. An HR edit now writes a history entry only when it
  has something to say, and an activity only when the employee sees a change.
- **Region changes in the audit log** (§6.5, §11): the admin audit log entry for a
  region code change named the codes before and after. It names the person and who
  changed it, like every other entry; the codes stay in the person's history.
- **Approvals remembered in the browser** (§15.2): *My leave* keeps in localStorage
  which of the person's approvals it has celebrated. It kept every approved request;
  it keeps those not over yet now, so the browser holds no list of past approvals.
- **Team calendar per viewer** (§10): the team calendar was stored under
  `principals/system/absence`, a principal the server does not serve, so the
  Calendar app waited forever on its owner. It was shared with the employees and HR
  groups: switching it off unshared nothing, titles kept the visibility of the day
  they were written, past leave stayed, deleted events spent 30 days in the CalDAV
  trash, and every write put an activity in the stream of everybody it was shared
  with. Every employee and HR member now gets a read-only team calendar in their own
  calendar home, built from the leave on every read like the personal calendar:
  three calendar years, current titles, transparent, and read by its owner only.
  `Version1019…` deletes the stored calendar; `CalendarSyncJob`, the
  `ShareTeamCalendar` repair step and the `calendar_sync_cursor` key are gone, and
  `Version1031…` drops `calendar_event_uri`, which nothing wrote since.
- **Coverage counts the current team** (§8): the coverage of a request and the
  decision queue's list of who else is off counted the team of the manager stored on
  the request, and its cancellation showed in that manager's activity. After a change
  of manager, the new one saw the old team's names and dates. Both follow the
  employee's current manager now; `manager_uid` stays the record of who was asked.
- **Two unread notes dropped** (`Version1023…`): `absence_requests.attachment_note`
  (§3.1) had no screen, and `absence_entitlements.adjustment_note` (§3.4) was a third
  copy of the adjustment note, shown nowhere and overwritten by the next adjustment.
  Both columns and their API fields are gone. The note HR gives with an adjustment
  stays in the entitlement history (§3.7b) and the activity entry. A client that
  still sends `attachmentNote` is not refused: the parameter is ignored.
- **Manager changes are recorded** (§2.1, §11): core lets subadmins of any group an
  employee is in set the employee's manager, which gives the new manager the
  employee's requests, balances and profile. The app keeps every change in the
  employee's history and the admin audit log, and notifies the employee and HR when
  a signed-in user made it; changes without one are recorded only. The profile's
  history shows them, with "System" as the author of an unattended change.
- **Attachments are encrypted at rest** (§3.8, §17): they were stored as plaintext in
  appdata, which server-side encryption skips. New uploads are encrypted with
  `ICrypto`; `Version1022…` adds the `encrypted` flag and `EncryptAttachmentsJob`
  encrypts the files stored before.
- **Attachment types** (§3.8): any file was taken, stored and served with the type
  the browser named, so an employee could hand HR a web page, an SVG picture or a
  document with macros as a doctor's note. Only PDF and common pictures are taken
  now, told from the content, and downloads are served with the type of their
  content; older files of other types download as `application/octet-stream`.
- **Emails without the text** (§11, §12): emails always quoted reasons, decision
  comments and comments in full. The `mail_quote_text` switch, on by default, leaves
  that text out of them; notifications keep their preview.
- **Free text in the history is for HR** (§3.7): reasons, import notes, decision
  comments and comments were copied word for word into `detail`, which the employee
  and the manager read, so a reason HR had since cleared, or the comments of a deleted
  account, stayed in their History tab. `detail` now holds the entry without them and
  `hr_detail` the entry as HR reads it. The upgrade (`Version1021…`) splits the stored
  entries along the formats the app writes. An entry whose text cannot be told apart
  from the rest (a closing quote inside the text, a quote in a type label or a name)
  goes to `hr_detail` whole, and the others then see the event without a detail.
- **Personal data export** (§17): the spec asked for it, and nothing provided it; HR
  exports leave out reasons, comments, history and attachments. A user migrator now
  puts what the person sees in the app into the *User migration* export, withheld
  where the API withholds it. The HR-only rows of the balances moved from
  `BalanceController` to `PermissionService::filterVisibleBalanceRows()`, so the API
  and the export share them.
- **Retention** (§9, §12, §17): records were only ever deleted with the account, so
  sick leave, reasons and doctor's notes stayed forever, also for people who left but
  whose account is only disabled. Two settings, 0 (never) by default, now delete old
  leave and former employees, from a daily job in batches and from
  `occ absence:retention [--dry-run]`. The year rollover already gave nobody an
  entitlement for a year after their contract end date (§6.2), so it is unchanged.
  A former employee keeps their employment row with its start and end dates, the
  least that keeps an account still in the employees group from counting as a
  current employee again and getting the default days from the rollover. Once only
  that row is left, later runs and dry runs skip the person.
- **Availability ignores a future contract end** (§6.4, §14b): `getAvailability()` answered
  false for every day after the contract end date, so an app showing colleagues'
  availability, like a rota, told them that someone leaves and when, a date that
  stays with the person, their manager and HR. While the end is still to come the last
  contract period goes on after it, as on the team calendar. Once it has passed the
  days after it are not working days again: the person has left, and an account HR
  has not disabled yet must not look available. Days before the contract start stay unavailable: the
  start date is not confidential.
- **Free text in error traces** (§11): the trace of a logged exception carried the
  reasons, notes and comments passed down from the controllers whenever
  `zend.exception_ignore_args` was off. Those parameters are now
  `#[\SensitiveParameter]`.
- **Purge of deleted accounts** (§17): the purge moved from the listener into
  `UserPurgeService`. It ran once; now a failed purge is kept in `absence_purge_retry`
  (`Version1020…`) and retried daily. A file that cannot be deleted keeps its row, and
  the purge waits for it instead of leaving the file behind. It wrote the valid uid
  `deleted_user` as the actor on other people's records; the actor is now null
  (`Version1020…` also makes `absence_attachments.uploader_uid` nullable, and turns
  the old `deleted_user` into null when no account has that uid). The request history
  tells a deleted actor from an occ import by the event type. The entitlement,
  contract and public holiday histories cannot, so a null actor there keeps its label (*An
  administrator*, *Import*). The jobs' actor `system` is never looked up as an
  account, and purging an account with that uid leaves the jobs' history rows alone.
  Comment notifications are taken back per request: the notifications app matches app,
  user, object and subject, not who wrote the comment, so the other comment
  notifications on those requests go too. `occ absence:purge-deleted-users` finds what
  accounts deleted while the app was disabled left behind.
- **Most sick days** (§13, Insights): the Insights tab first ranked sick leave by the
  Bradford Factor (*spells² × days*, flagged at 500 and 900). It weighs frequent
  short absences far above one long illness, so it put people with a chronic
  condition at the top as "serious" cases. It now shows plain totals.
- **User status, out-of-office and working hours** (§10.1): the original design kept
  the app away from `user_status` and its out-of-office feature (§1.1, §12). Leave in
  force now sets the person's predefined status and their out-of-office, and the
  contract's weekdays their working hours, on by default and switched off for the
  whole instance on the Settings page. The out-of-office and the working hours have no
  public API to write them: the app uses the dav app's services. The confidential sick kinds first showed as *Out sick* like sick leave
  itself, unless the person switched their status to *Out of office* on their profile;
  they now show as *Out of office*, like everything colleagues see as "Absent" (§8).
- **Family leave** (§3.2, §5.7): every confidential type used to be a category of
  sick leave, maternity and parental leave included. A seeded `family` type now
  holds maternity, parental and the new caregiver leave; doctor's note, child sick
  leave and the work prohibition stay under sick leave. Existing records keep their
  type: only where the dialog lists them moved. Sick figures never counted the
  categories, so they are unchanged.
- **Carry-over per employee** (§6.2): one company carry-over setting applied to
  everyone. HR can now give one person a rule of their own, kept per year it starts
  in (`absence_carryover`, `Version1028…`), and the rollover, the expiry, the balance
  figures, the reminder and the liability read each person's. The reminder keeps
  the company's once-a-year marker for everyone else and a per-person one for those
  with a rule of their own.
- **Three words for colleagues** (§8, §12): an admin setting showed colleagues and
  other apps every leave type but the confidential ones (`reveal`) or none
  (`neutral`, "Absent"), and the person could only keep "Sick" out of their own
  status. Colleagues now see "Vacation", "Sick" or "Absent" everywhere, the status
  and the out-of-office included; the setting became whether colleagues may see
  sick leave (`Version1029…`), and the person's switch hides their sick leave
  everywhere colleagues look. The seeded `annual` type is called "Vacation"
  (`Version1030…`).
- **Timeline pills open their details** (§15.2): a pill showed only its emoji, with
  the type, dates and status in a hover tooltip, and was a button only on HR's *Who's
  off*, where a click opened the request. Touch and keyboard users could not read a
  colleague's absence. Every pill is now a button with a details popover, and on
  *Who's off* a click still opens the request. The profile
  calendar's labelled entries work the same way.
- **Cancelling asks first** (§5.3): an employee's cancel of their own request, and the
  withdrawal of approved leave, went through on one click, closed the sidebar and
  showed a toast; only HR's outright cancel was confirmed. All of them now ask in a
  confirmation dialog first, and the sidebar stays on the request with its new status instead of a toast.
- **Deciding a queue** (§15.2): Approve and Decline were filled green and red
  (the original design had primary / error), the loudest controls in the app, and
  every decision closed the sidebar and reloaded the Approvals list behind a
  skeleton, dropping the keyboard focus. Approve is now primary and Decline
  secondary, red only on the final *Decline request*; a decision on the Approvals
  page opens the next request waiting with the focus on its heading, and the list
  refreshes in place.
