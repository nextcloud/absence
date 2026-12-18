/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type {
	ApplyingHolidaysParams,
	Attachment,
	AttachmentDeleted,
	BalanceParams,
	BalancesReportParams,
	BatchChanges,
	CalendarResponse,
	CarryOverUpdateData,
	Contract,
	ContractUpdateData,
	Coverage,
	CoverageParams,
	CoverageScope,
	Covering,
	DefaultPreview,
	EmployeeBalance,
	EmployeeBalanceRow,
	EmployeeList,
	EmployeeListParams,
	EmployeeSearchParams,
	EmployeeSearchResult,
	EmployeesJsonExport,
	EmployeesJsonPlan,
	EmployeesPreview,
	EmployeesPreviewParams,
	EmptyResponse,
	Entitlement,
	EntitlementBulkResult,
	EntitlementCreateData,
	EntitlementEvent,
	EntitlementListParams,
	EntitlementUpdateData,
	Group,
	Holiday,
	HolidayChange,
	HolidayData,
	HolidayImportResult,
	HolidayListParams,
	HolidayRecord,
	HolidayRegions,
	Insights,
	InsightsParams,
	JsonImportData,
	LeaveImportResult,
	LeaveRequest,
	LeaveRequestDetail,
	LeaveType,
	LeaveTypeCreateData,
	LeaveTypeListParams,
	LeaveTypeUpdateData,
	NameMatch,
	NextYearEstimate,
	PeopleFilterValues,
	PersonalConfig,
	PersonalConfigUpdateData,
	PersonalConfigValues,
	Profile,
	ProfileCarryOver,
	ProRataSuggestion,
	RegionReminder,
	RegionReminderData,
	RequestApproveData,
	RequestCommentData,
	RequestCommentRecord,
	RequestCreateData,
	RequestListParams,
	RequestRejectData,
	RequestsExportFilter,
	RequestUpdateData,
	SessionInfo,
	Settings,
	SettingsGroupKind,
	SettingsInput,
	SettingsUpdateData,
	SickLeaveParams,
	SickLeaveReport,
	SickToday,
	TimelineEntry,
	Trends,
	TrendsParams,
	UserRef,
	VacationYear,
} from '../types/index.ts'

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { filterQuery } from '../utils/peopleFilter.ts'

/** The envelope every OCS answer comes in */
interface OcsResponse<T> {
	ocs: { data: T }
}

/**
 * @param path the path below the app's OCS API, with its leading slash
 */
function ocsUrl(path: string): string {
	return generateOcsUrl('/apps/absence/api/v1' + path)
}

/**
 * @param path the OCS endpoint
 * @param params the query
 */
async function ocsGet<T>(path: string, params?: object): Promise<T> {
	return (await axios.get<OcsResponse<T>>(ocsUrl(path), { params })).data.ocs.data
}

/**
 * @param path the OCS endpoint
 * @param body the JSON body
 */
async function ocsPut<T>(path: string, body: object): Promise<T> {
	return (await axios.put<OcsResponse<T>>(ocsUrl(path), body)).data.ocs.data
}

/**
 * @param path the OCS endpoint
 * @param body the JSON body, or a form
 */
async function ocsPost<T>(path: string, body?: object): Promise<T> {
	return (await axios.post<OcsResponse<T>>(ocsUrl(path), body)).data.ocs.data
}

/**
 * @param path the OCS endpoint
 */
async function ocsDelete<T>(path: string): Promise<T> {
	return (await axios.delete<OcsResponse<T>>(ocsUrl(path))).data.ocs.data
}

/**
 * @param uid a user id, which may hold a slash
 */
function user(uid: string): string {
	return encodeURIComponent(uid)
}

export default {
	// Session & config
	getSession: () => ocsGet<SessionInfo>('/session'),
	updatePersonalConfig: (values: PersonalConfigValues) => ocsPut<PersonalConfig>('/personal/config', { values } satisfies PersonalConfigUpdateData),

	// Profiles (§6.4): the person, their manager and HR read, HR edits the contract and the carry-over rule
	getProfile: (uid: string) => ocsGet<Profile>(`/profiles/${user(uid)}`),
	getTimeline: (uid: string, year: number) => ocsGet<TimelineEntry[]>(`/profiles/${user(uid)}/timeline`, { year }),
	updateContract: (uid: string, contract: ContractUpdateData) => ocsPut<Contract>(`/profiles/${user(uid)}/contract`, contract),
	// HR overrides the company carry-over setting for one person (§6.2); policy null goes back to it
	updateCarryOver: (uid: string, rule: CarryOverUpdateData) => ocsPut<ProfileCarryOver>(`/profiles/${user(uid)}/carryover`, rule),
	updateRegion: (uid: string, code: string) => ocsPut<{ regionCode: string }>(`/profiles/${user(uid)}/region`, { code }),
	// HR decide the code someone asked for (§7.2)
	approveRegion: (uid: string) => ocsPost<{ regionCode: string }>(`/profiles/${user(uid)}/region/approve`),
	rejectRegion: (uid: string) => ocsPost<{ regionCode: string }>(`/profiles/${user(uid)}/region/reject`),
	// App settings page (HR and admins)
	getSettings: () => ocsGet<Settings>('/settings'),
	updateSettings: (values: SettingsInput) => ocsPut<Settings>('/settings', { values } satisfies SettingsUpdateData),
	// Creates the HR or employees group and chooses it, admins only.
	createSettingsGroup: (kind: SettingsGroupKind) => ocsPost<Settings>(`/settings/groups/${kind}`),
	// Who leaves and who joins the employees if the employees group becomes `group` ('' = everyone).
	previewEmployeesGroup: (group: string) => ocsGet<EmployeesPreview>('/settings/employees-preview', { group } satisfies EmployeesPreviewParams),

	// Requests
	listRequests: (params?: RequestListParams) => ocsGet<LeaveRequest[]>('/requests', params),
	getRequest: (id: number) => ocsGet<LeaveRequestDetail>(`/requests/${id}`),
	createRequest: (data: RequestCreateData) => ocsPost<LeaveRequest>('/requests', data),
	updateRequest: (id: number, data: RequestUpdateData) => ocsPut<LeaveRequest>(`/requests/${id}`, data),
	cancelRequest: (id: number) => ocsPost<LeaveRequest>(`/requests/${id}/cancel`),
	// `updatedAt` is the request as the decider saw it: the server answers 409 if it changed since
	approveRequest: (id: number, comment: string | null | undefined, updatedAt: string | null) => ocsPost<LeaveRequest>(`/requests/${id}/approve`, { comment, updatedAt } satisfies RequestApproveData),
	rejectRequest: (id: number, comment: string, updatedAt: string | null) => ocsPost<LeaveRequest>(`/requests/${id}/reject`, { comment, updatedAt } satisfies RequestRejectData),
	addComment: (id: number, body: string) => ocsPost<RequestCommentRecord>(`/requests/${id}/comments`, { body } satisfies RequestCommentData),

	// Sick leave after it is reported (§5.6)
	sickBack: (id: number, firstDayBack: string) => ocsPost<LeaveRequest>(`/requests/${id}/back`, { firstDayBack }),
	sickExtend: (id: number, until: string | null) => ocsPost<LeaveRequest>(`/requests/${id}/extend`, until ? { until } : {}),
	sickConfirm: (id: number) => ocsPost<LeaveRequest>(`/requests/${id}/confirm`),
	sickToday: () => ocsGet<SickToday[]>('/sick/today'),

	// Attachments (doctor's notes etc.): HR and the employee only
	uploadAttachment: (id: number, file: File) => {
		const form = new FormData()
		form.append('file', file)
		return ocsPost<Attachment>(`/requests/${id}/attachments`, form)
	},
	deleteAttachment: (id: number) => ocsDelete<AttachmentDeleted>(`/attachments/${id}`),
	attachmentUrl: (id: number) => ocsUrl(`/attachments/${id}`),

	// Balances & entitlements
	getMyBalance: (year?: number) => ocsGet<EmployeeBalance>('/balance', { year } satisfies BalanceParams),
	// Balances of the caller's own direct reports (empty for non-managers).
	getTeamBalances: (year: number) => ocsGet<EmployeeBalanceRow[]>('/team/balances', { year } satisfies BalanceParams),
	getEmployeeBalance: (uid: string, year: number) => ocsGet<EmployeeBalance>(`/employees/${user(uid)}/balance`, { year } satisfies BalanceParams),
	getVacationHistory: (uid: string) => ocsGet<VacationYear[]>(`/employees/${user(uid)}/vacation-history`),
	listEntitlements: (employeeUid: string, year: number) => ocsGet<Entitlement[]>('/entitlements', { employeeUid, year } satisfies EntitlementListParams),
	createEntitlement: (data: EntitlementCreateData) => ocsPost<Entitlement>('/entitlements', data),
	updateEntitlement: (id: number, data: EntitlementUpdateData) => ocsPut<Entitlement>(`/entitlements/${id}`, data),
	// A changed default can be handed on to the people who had the old one this year.
	previewDefaultEntitlement: (from: number, to: number, year: number) => ocsGet<DefaultPreview>('/entitlements/default-preview', { from, to, year }),
	applyDefaultEntitlement: (from: number, to: number, year: number, uids: string[]) => ocsPost<EntitlementBulkResult>('/entitlements/apply-default', { from, to, year, uids }),
	// What the contract would give for the year, for HR to take over or not.
	proRataEntitlement: (employeeUid: string, year: number) => ocsGet<ProRataSuggestion>('/entitlements/pro-rata', { employeeUid, year }),
	// The person, their manager and HR; null when the contract ends this year (§6.2a)
	nextYearEstimate: (uid: string) => ocsGet<NextYearEstimate | null>(`/employees/${user(uid)}/next-year`),
	// HR and the person's manager add to the adjustments of a year (§6.1a)
	adjustDays: (uid: string, data: { year: number, typeId: number, days: number, note: string }) => ocsPost<Entitlement>(`/employees/${user(uid)}/adjustments`, data),
	// The same for a contract HR are editing and have not saved yet
	proRataForContract: (year: number, contract: ContractUpdateData) => ocsPost<ProRataSuggestion>('/entitlements/pro-rata', { year, ...contract }),
	// Who changed an entitlement, which figure, from what to what, and why.
	entitlementHistory: (id: number) => ocsGet<EntitlementEvent[]>(`/entitlements/${id}/history`),
	// Past leave as approved, HR-recorded leave; with dryRun only the review.
	importLeave: (json: string, dryRun: boolean) => ocsPost<LeaveImportResult>('/import/leave', { json, dryRun } satisfies JsonImportData),

	// Coverage & calendar
	getCoverage: (from: string, to: string, scope: CoverageScope) => ocsGet<Coverage>('/coverage', { from, to, scope } satisfies CoverageParams),
	getCalendar: (from: string, to: string, scope: CoverageScope, people: Partial<PeopleFilterValues> = {}) => ocsGet<CalendarResponse>('/calendar', { from, to, scope, ...people } satisfies CoverageParams),

	// Reference data
	listLeaveTypes: (onlyEnabled: boolean) => ocsGet<LeaveType[]>('/leave-types', { onlyEnabled } satisfies LeaveTypeListParams),
	createLeaveType: (data: LeaveTypeCreateData) => ocsPost<LeaveType>('/leave-types', data),
	updateLeaveType: (id: number, data: LeaveTypeUpdateData) => ocsPut<LeaveType>(`/leave-types/${id}`, data),

	// Public holidays (§7.2): everyone reads, HR maintains
	listHolidays: (year: number, region?: string | null) => ocsGet<Holiday[]>('/holidays', { year, region } satisfies HolidayListParams),
	createHoliday: (data: HolidayData) => ocsPost<HolidayRecord>('/holidays', data),
	updateHoliday: (id: number, data: HolidayData) => ocsPut<HolidayRecord>(`/holidays/${id}`, data),
	deleteHoliday: (id: number) => ocsDelete<EmptyResponse>(`/holidays/${id}`),
	holidayHistory: () => ocsGet<HolidayChange[]>('/holidays/history'),
	// The days a region code gets: its own, its country's and the everywhere ones
	listApplyingHolidays: (code: string, from: string, to: string) => ocsGet<HolidayRecord[]>('/holidays/applying', { code, from, to } satisfies ApplyingHolidaysParams),
	listHolidayRegions: () => ocsGet<HolidayRegions>('/holidays/regions'),
	importHolidays: (json: string, dryRun: boolean) => ocsPost<HolidayImportResult>('/holidays/import', { json, dryRun } satisfies JsonImportData),

	// HR's list of every employee with their contract, manager and days of a year
	listEmployees: (year: number) => ocsGet<EmployeeList>('/employees', { year } satisfies EmployeeListParams),
	// How many of them lack data HR has to fill in this year, for the navigation
	countEmployeesMissingData: () => ocsGet<{ count: number }>('/employees/missing'),
	// Everybody's region code, dates and contract as JSON, checked (dryRun) or written
	exportEmployeesJson: () => ocsGet<EmployeesJsonExport>('/employees/json'),
	// Applying sends the `fingerprint` of the review: the server answers 409 if the list or the data changed since
	importEmployeesJson: (json: string, dryRun: boolean, fingerprint?: string) => ocsPost<EmployeesJsonPlan>('/employees/json', { json, dryRun, fingerprint }),
	// Who each pasted line names, for the batch changes
	matchEmployees: (lines: string[]) => ocsPost<NameMatch[]>('/employees/match', { lines }),
	// The same changes for many employees, reviewed (dryRun) or made with the review's fingerprint
	batchChangeEmployees: (uids: string[], changes: BatchChanges, dryRun: boolean, fingerprint?: string) => ocsPost<EmployeesJsonPlan>('/employees/batch', { uids, changes, dryRun, fingerprint }),
	// HR reminds the people without a region code; dryRun only says who
	remindMissingRegion: (dryRun: boolean) => ocsPost<RegionReminder>('/employees/remind', { dryRun } satisfies RegionReminderData),

	// Employee search for the people pickers. Deliberately not core's autocomplete:
	// only the server can tell a guest account from a colleague, and guests are not
	// employees (§2.2). The endpoint wraps the same collaborator search, so the
	// admin's user-enumeration settings still apply.
	searchUsers: (search: string) => ocsGet<EmployeeSearchResult[]>('/employees/search', { search } satisfies EmployeeSearchParams),
	// The teammates the replacement picker offers before anything is typed: mine, or an employee's for HR.
	teammates: (uid?: string) => ocsGet<UserRef[]>('/employees/teammates', uid ? { uid } : {}),
	// Whether a colleague is off on any day of the range, nothing more (§5.1).
	isAway: (uid: string, from: string, to: string) => ocsGet<{ away: boolean | null }>(`/employees/${user(uid)}/away`, { from, to }),
	covering: (uid: string, from: string, to: string) => ocsGet<Covering[]>(`/employees/${user(uid)}/covering`, { from, to }),

	// Group list for the HR report/export filters (HR-only endpoint).
	listGroups: () => ocsGet<Group[]>('/groups'),

	// Reports & export
	reportBalances: (year: number, people: Partial<PeopleFilterValues> = {}) => ocsGet<EmployeeBalanceRow[]>('/reports/balances', { year, ...people } satisfies BalancesReportParams),
	reportTrends: (from: string, to: string, people: Partial<PeopleFilterValues> = {}) => ocsGet<Trends>('/reports/trends', { from, to, ...people } satisfies TrendsParams),
	// `typeId` overrides which leave type is counted; omitted, the server falls
	// back to the type keyed "sick".
	reportSickLeave: (year: number, people: Partial<PeopleFilterValues> = {}, typeId?: number | null) => ocsGet<SickLeaveReport>('/reports/sick-leave', { year, ...people, typeId } satisfies SickLeaveParams),
	reportInsights: (year: number) => ocsGet<Insights>('/reports/insights', { year } satisfies InsightsParams),
	exportRequestsUrl: (from: string, to: string, filter: RequestsExportFilter = {}) => {
		const query = new URLSearchParams({ from, to, ...filterQuery({ ...filter }) })
		return ocsUrl('/export/requests?' + query.toString())
	},
	exportBalancesUrl: (year: number, group?: string | null) => {
		const query = new URLSearchParams({ year: String(year) })
		if (group) {
			query.set('group', group)
		}
		return ocsUrl('/export/balances?' + query.toString())
	},
}
