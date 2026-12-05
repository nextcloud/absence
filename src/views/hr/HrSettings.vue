<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="page page--narrow page--flat">
		<header class="page__header">
			<h2 class="page__title">
				{{ t('absence', 'Settings') }}
			</h2>
		</header>

		<SkeletonList v-if="loading" :rows="8" />

		<NcEmptyContent
			v-else-if="!form"
			:name="t('absence', 'Could not load the settings')">
			<template #icon>
				<CogOutline :size="20" />
			</template>
		</NcEmptyContent>

		<template v-else>
			<nav class="sections" :aria-label="t('absence', 'Sections')">
				<ul class="sections__list">
					<li v-for="section in sections" :key="section.id">
						<a
							class="sections__link"
							:href="sectionHref(section.id)"
							@click.prevent="jumpTo(section.id)">{{ section.label }}</a>
					</li>
				</ul>
			</nav>
			<NcNoteCard v-if="missing(form.hr_group) || missing(form.employees_group)" type="warning">
				{{ t('absence', 'Absence stays closed until the HR group and the employees group are chosen.') }}
			</NcNoteCard>
			<section id="settings-who" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Who is who') }}
						<SavedCheck :savedAt="savedAt.who" />
					</h3>
					<p>{{ t('absence', 'Who counts as HR and as an employee.') }}</p>
				</div>
				<div class="settings__fields">
					<div class="settings__field settings__field--wide">
						<NcSelect
							v-if="session.isAdmin"
							:modelValue="hrGroupOption"
							:options="groups"
							:clearable="false"
							:disabled="saving"
							label="displayName"
							:inputLabel="t('absence', 'HR group')"
							@update:modelValue="(group) => save({ hr_group: group.id })" />
						<NcTextField
							v-else
							:modelValue="hrGroupOption.displayName"
							:label="t('absence', 'HR group')"
							:helperText="t('absence', 'Only admins can change this.')"
							disabled>
							<template #icon>
								<Lock :size="18" />
							</template>
						</NcTextField>
						<div v-if="session.isAdmin && missing(form.hr_group)" class="settings__missing">
							<span>{{ missingText(form.hr_group) }}</span>
							<NcButton :disabled="saving" @click="createGroup('hr')">
								{{ t('absence', 'Create the HR group') }}
							</NcButton>
						</div>
					</div>
					<div class="settings__field settings__field--wide">
						<NcSelect
							:modelValue="employeesGroupOption"
							:options="groups"
							:clearable="false"
							:disabled="saving"
							label="displayName"
							:inputLabel="t('absence', 'Employees group')"
							:placeholder="t('absence', 'Choose a group')"
							@update:modelValue="chooseEmployeesGroup">
							<template #selected-option="{ displayName }">
								{{ displayName }}
								<span v-if="employeesCount !== null" class="settings__muted">
									{{ n('absence', '· {count} person', '· {count} people', employeesCount, { count: employeesCount }) }}
								</span>
							</template>
						</NcSelect>
						<div v-if="session.isAdmin && missing(form.employees_group)" class="settings__missing">
							<span>{{ missingText(form.employees_group) }}</span>
							<NcButton :disabled="saving" @click="createGroup('employees')">
								{{ t('absence', 'Create the employees group') }}
							</NcButton>
						</div>
						<p class="settings__hint">
							{{ t('absence', 'Everyone else can\'t request leave and isn\'t listed.') }}
						</p>
					</div>
				</div>
			</section>

			<section id="settings-vacation" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Vacation') }}
						<SavedCheck :savedAt="savedAt.vacation" />
					</h3>
					<p>{{ t('absence', 'For everyone HR hasn\'t set days for. Change someone\'s days on their profile or in the Employees list.') }}</p>
				</div>
				<div class="settings__fields">
					<NcTextField
						v-model="form.default_entitlement"
						class="settings__field"
						type="number"
						min="0"
						max="9999"
						step="1"
						:label="t('absence', 'Default vacation days per year')"
						@change="saveField('default_entitlement')" />
					<div class="settings__field">
						<NcSelect
							:modelValue="carryOverOption"
							:options="carryOverOptions"
							:clearable="false"
							:disabled="saving"
							:inputLabel="t('absence', 'Carry-over')"
							@update:modelValue="(option) => save({ carryover_policy: option.id })" />
					</div>
					<NcTextField
						v-model="form.carryover_cap"
						class="settings__field"
						type="number"
						min="0"
						max="9999"
						step="1"
						:disabled="form.carryover_policy !== 'capped'"
						:label="t('absence', 'Carry-over limit (days)')"
						@change="saveField('carryover_cap')" />
					<NcTextField
						v-model="form.carryover_expiry"
						class="settings__field"
						placeholder="03-31"
						pattern="(0[13578]|1[02])-(0[1-9]|[12][0-9]|3[01])|(0[469]|11)-(0[1-9]|[12][0-9]|30)|02-(0[1-9]|[12][0-9])"
						:disabled="form.carryover_policy === 'none'"
						:label="t('absence', 'Carried days expire on')"
						:helperText="t('absence', 'MM-DD. Empty keeps them all year.')"
						@change="saveField('carryover_expiry')" />
				</div>
			</section>

			<section id="settings-approvals" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Approvals') }}
						<SavedCheck :savedAt="savedAt.approvals" />
					</h3>
					<p>{{ t('absence', 'When a manager doesn\'t answer.') }}</p>
				</div>
				<div class="settings__fields">
					<NcTextField
						v-for="field in approvalFields"
						:key="field.key"
						v-model="form[field.key]"
						class="settings__field"
						type="number"
						min="0"
						:max="field.max"
						step="1"
						:label="field.label"
						:helperText="field.hint"
						@change="saveField(field.key)" />
				</div>
			</section>

			<section id="settings-colleagues" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'What colleagues see') }}
						<SavedCheck :savedAt="savedAt.colleagues" />
					</h3>
					<p>{{ t('absence', 'Colleagues and other apps see vacation as "Vacation", sick leave as "Sick" and every other leave as "Absent": on the team timeline, the team calendar, in statuses and out-of-office. The person, their manager and HR see the leave type.') }}</p>
				</div>
				<div class="settings__fields settings__fields--stacked">
					<NcCheckboxRadioSwitch
						type="switch"
						:modelValue="form.colleagues_see_sick_leave"
						:disabled="saving"
						@update:modelValue="(on: boolean) => save({ colleagues_see_sick_leave: on })">
						{{ t('absence', 'Colleagues may see sick leave') }}
						<span class="settings__muted">{{ t('absence', '(each person can still hide theirs on their profile; off shows "Absent" for everyone)') }}</span>
					</NcCheckboxRadioSwitch>
				</div>
			</section>

			<section id="settings-calendar" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Calendar') }}
						<SavedCheck :savedAt="savedAt.calendar" />
					</h3>
				</div>
				<div class="settings__fields settings__fields--stacked">
					<NcCheckboxRadioSwitch
						type="switch"
						:modelValue="form.caldav_personal"
						:disabled="saving"
						@update:modelValue="(on: boolean) => save({ caldav_personal: on })">
						{{ t('absence', 'Add approved leave to each person\'s calendar') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						type="switch"
						:modelValue="form.caldav_shared"
						:disabled="saving"
						@update:modelValue="(on: boolean) => save({ caldav_shared: on })">
						{{ t('absence', 'Keep a shared team calendar') }}
					</NcCheckboxRadioSwitch>
				</div>
			</section>

			<section id="settings-status" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Status and out-of-office') }}
						<SavedCheck :savedAt="savedAt.status" />
					</h3>
					<p>{{ t('absence', 'Approved leave sets each person\'s status from the first day to the last, in their time zone, and their out-of-office in Availability from the day before, naming their replacement. Their own status comes back afterwards, and an out-of-office they set themselves is never replaced. The days outside their contract are switched off in their working hours. Both say "Vacation", "Sick" or "Absent", like everything colleagues see.') }}</p>
				</div>
				<div class="settings__fields settings__fields--stacked">
					<NcCheckboxRadioSwitch
						type="switch"
						:modelValue="form.presence_sync"
						:disabled="saving"
						@update:modelValue="(on: boolean) => save({ presence_sync: on })">
						{{ t('absence', 'Set the status and out-of-office of people on leave') }}
						<span class="settings__muted">{{ t('absence', '(off removes the statuses and out-of-office Absence set)') }}</span>
					</NcCheckboxRadioSwitch>
				</div>
			</section>

			<section id="settings-emails" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Emails') }}
						<SavedCheck :savedAt="savedAt.emails" />
					</h3>
					<p>{{ t('absence', 'Emails may go to private inboxes. Notifications show the start of the text either way.') }}</p>
				</div>
				<div class="settings__fields settings__fields--stacked">
					<NcCheckboxRadioSwitch
						type="switch"
						:modelValue="form.mail_quote_text"
						:disabled="saving"
						@update:modelValue="(on: boolean) => save({ mail_quote_text: on })">
						{{ t('absence', 'Quote reasons and comments in emails') }}
						<span class="settings__muted">{{ t('absence', '(otherwise just what happened, with a link)') }}</span>
					</NcCheckboxRadioSwitch>
				</div>
			</section>

			<section id="settings-holidays" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Public holidays') }}
						<SavedCheck :savedAt="savedAt.holidays" />
					</h3>
					<p>{{ t('absence', 'HR always edits the list. Importing a whole list stays with HR.') }}</p>
				</div>
				<div class="settings__fields settings__fields--stacked">
					<NcCheckboxRadioSwitch
						type="switch"
						:modelValue="form.holidays_everyone_edits"
						:disabled="saving"
						@update:modelValue="(on: boolean) => save({ holidays_everyone_edits: on })">
						{{ t('absence', 'Everyone can add and edit public holidays') }}
					</NcCheckboxRadioSwitch>
				</div>
			</section>

			<section id="settings-handbooks" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Handbooks') }}
						<SavedCheck :savedAt="savedAt.handbooks" />
					</h3>
					<p>{{ t('absence', 'Links in the navigation, for example to Collectives pages. Empty hides the entry.') }}</p>
				</div>
				<div class="settings__fields">
					<NcTextField
						v-model="form.handbook_url"
						class="settings__field settings__field--wide"
						type="url"
						:label="t('absence', 'Handbook for everyone')"
						:placeholder="URL_PLACEHOLDER"
						@change="saveField('handbook_url')" />
					<NcTextField
						v-model="form.hr_handbook_url"
						class="settings__field settings__field--wide"
						type="url"
						:label="t('absence', 'Handbook for HR')"
						:placeholder="URL_PLACEHOLDER"
						@change="saveField('hr_handbook_url')" />
				</div>
			</section>

			<section id="settings-other-apps" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Other apps') }}
						<SavedCheck :savedAt="savedAt['other-apps']" />
					</h3>
					<p>{{ t('absence', 'Other apps on this server learn who works on which day, never why. The apps chosen here also get each person\'s working time percentage, for example to share out shifts fairly. Every read goes to the admin audit log.') }}</p>
				</div>
				<div class="settings__fields">
					<NcSelect
						class="settings__field settings__field--wide"
						:modelValue="workingTimeApps"
						:options="apps"
						:disabled="saving"
						multiple
						label="name"
						:inputLabel="t('absence', 'Share the working time percentage with')"
						:placeholder="t('absence', 'No app')"
						@update:modelValue="(chosen: OtherApp[]) => save({ working_time_apps: chosen.map((app) => app.id).join(',') })" />
				</div>
			</section>

			<section id="settings-retention" class="settings">
				<div class="settings__intro">
					<h3 class="settings__title" tabindex="-1">
						{{ t('absence', 'Retention') }}
						<SavedCheck :savedAt="savedAt.retention" />
					</h3>
					<p>{{ t('absence', 'How long Absence keeps records. Once a day it deletes what is older. 0 keeps everything.') }}</p>
				</div>
				<div class="settings__fields">
					<NcNoteCard type="warning" class="settings__field--wide">
						{{ t('absence', 'Deleting is permanent: nothing can bring the records back, and reports and past balances no longer count them. An admin can see what would go first with occ absence:retention --dry-run.') }}
					</NcNoteCard>
					<NcTextField
						v-for="field in retentionFields"
						:key="field.key"
						v-model="form[field.key]"
						class="settings__field settings__field--wide"
						type="number"
						min="0"
						:max="MAX_RETENTION_YEARS"
						step="1"
						:label="field.label"
						:helperText="field.hint"
						@change="saveField(field.key)" />
				</div>
			</section>

			<section id="settings-leave-types" class="settings">
				<div class="settings__intro">
					<h3 tabindex="-1">
						{{ t('absence', 'Leave types') }}
					</h3>
				</div>
				<div v-if="session.isHr" class="settings__fields settings__fields--chips">
					<LeaveTypeChip
						v-for="type in enabledTypes"
						:key="type.id"
						:typeId="type.id" />
					<NcButton @click="managingTypes = true">
						{{ t('absence', 'Manage leave types') }}
					</NcButton>
				</div>
				<p v-else class="settings__hint">
					{{ t('absence', 'Leave types are managed by HR, as some of them are confidential.') }}
				</p>
			</section>
		</template>

		<EmployeesGroupDialog
			v-if="pendingEmployeesGroup"
			:group="pendingEmployeesGroup"
			:saving="saving"
			@close="pendingEmployeesGroup = null"
			@confirm="changeEmployeesGroup" />

		<DefaultEntitlementDialog
			v-if="changedDefault"
			:change="changedDefault"
			@close="changedDefault = null" />

		<LeaveTypesDialog v-if="managingTypes" @close="managingTypes = false" />
	</div>
</template>

<script setup lang="ts">
import type {
	CarryOverPolicy,
	DefaultEntitlementChange,
	Group,
	LeaveType,
	OtherApp,
	Settings,
	SettingsGroupKind,
	SettingsKey,
	SettingsValues,
} from '../../types/index.ts'
import type { SettingsSection } from '../../utils/settingsSections.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import Lock from 'vue-material-design-icons/Lock.vue'
import DefaultEntitlementDialog from '../../components/DefaultEntitlementDialog.vue'
import EmployeesGroupDialog from '../../components/EmployeesGroupDialog.vue'
import LeaveTypeChip from '../../components/LeaveTypeChip.vue'
import LeaveTypesDialog from '../../components/LeaveTypesDialog.vue'
import SavedCheck from '../../components/SavedCheck.vue'
import SkeletonList from '../../components/SkeletonList.vue'
import api from '../../services/api.ts'
import { useLeaveTypesStore } from '../../stores/leaveTypes.ts'
import { useSessionStore } from '../../stores/session.ts'
import { serverMessage } from '../../utils/errors.ts'
import { isNumeric } from '../../utils/numbers.ts'
import { sectionFromQuery } from '../../utils/settingsSections.ts'
import { keepUnsaved } from '../../utils/unsaved.ts'

const sessionStore = useSessionStore()
const leaveTypesStore = useLeaveTypesStore()
const route = useRoute()
const router = useRouter()

/** The sections that hold settings saved from the page */
type Section = Exclude<SettingsSection, 'leave-types'>

/** A link of the list of sections */
interface SectionLink {
	id: SettingsSection
	label: string
}

/** The settings a text field edits */
type TextKey = 'default_entitlement' | 'carryover_cap' | 'carryover_expiry' | 'handbook_url' | 'hr_handbook_url' | ApprovalField['key'] | RetentionField['key']

/** The settings as the fields hold them: a text field hands back a string or a number, whatever the setting is */
type SettingsForm = {
	[K in SettingsKey]: SettingsValues[K] | (K extends TextKey ? string | number : never)
}

/** The settings a save sends */
type SettingsPatch = Partial<SettingsForm>

/** A choice of the carry-over select */
interface CarryOverOption {
	id: CarryOverPolicy
	label: string
}

/** A number field of the approvals section */
interface ApprovalField {
	key: 'escalation_window_days' | 'reminder_lead_days' | 'max_concurrent_absences' | 'notice_period_days'
	label: string
	max: number
	hint?: string
}

/** A number field of the retention section */
interface RetentionField {
	key: 'leave_retention_years' | 'former_employee_retention_years'
	label: string
	hint: string
}

// The section each setting is shown in, to flash its check once saved
const SECTION_OF: Record<SettingsKey, Section> = {
	hr_group: 'who',
	employees_group: 'who',
	default_entitlement: 'vacation',
	carryover_policy: 'vacation',
	carryover_cap: 'vacation',
	carryover_expiry: 'vacation',
	escalation_window_days: 'approvals',
	reminder_lead_days: 'approvals',
	max_concurrent_absences: 'approvals',
	notice_period_days: 'approvals',
	caldav_personal: 'calendar',
	caldav_shared: 'calendar',
	colleagues_see_sick_leave: 'colleagues',
	mail_quote_text: 'emails',
	presence_sync: 'status',
	holidays_everyone_edits: 'holidays',
	handbook_url: 'handbooks',
	hr_handbook_url: 'handbooks',
	leave_retention_years: 'retention',
	former_employee_retention_years: 'retention',
	working_time_apps: 'other-apps',
}

// ConfigService::MAX_RETENTION_YEARS
const MAX_RETENTION_YEARS = 30

// Not written in the template: vue-tsc 3.3 takes the `//` of a static attribute for a comment and breaks its generated code
const URL_PLACEHOLDER = 'https://'

const loading = ref(true)
const saving = ref(false)
// Server values, and the editable copy the fields bind to
const values = ref<SettingsValues | null>(null)
const form = ref<SettingsForm | null>(null)
const groups = ref<Group[]>([])
const employeesCount = ref<number | null>(null)
const apps = ref<OtherApp[]>([])
const pendingEmployeesGroup = ref<Group | null>(null)
const managingTypes = ref(false)
const changedDefault = ref<DefaultEntitlementChange | null>(null)
// Section → when it was last saved
const savedAt = ref<Partial<Record<Section, number>>>({})
const carryOverOptions: CarryOverOption[] = [
	{ id: 'none', label: t('absence', 'No carry-over') },
	{ id: 'capped', label: t('absence', 'Up to a limit') },
	{ id: 'unlimited', label: t('absence', 'Unlimited') },
]

const approvalFields: ApprovalField[] = [
	{ key: 'escalation_window_days', label: t('absence', 'Escalate to HR after (working days)'), max: 365 },
	{ key: 'reminder_lead_days', label: t('absence', 'Remind the manager (days before)'), max: 365 },
	{ key: 'max_concurrent_absences', label: t('absence', 'Too many people off at once (per team)'), max: 9999 },
	{ key: 'notice_period_days', label: t('absence', 'Short notice under (days)'), max: 365, hint: t('absence', '0 switches the warning off.') },
]

const retentionFields: RetentionField[] = [
	{
		key: 'leave_retention_years',
		label: t('absence', 'Delete leave after (years)'),
		hint: t('absence', 'Counted from the last day of the leave. Its comments, history and attachments go with it.'),
	},
	{
		key: 'former_employee_retention_years',
		label: t('absence', 'Delete former employees after (years)'),
		hint: t('absence', 'Counted from the contract end date. All their leave, days and contract history go, only the contract dates stay. People without an end date are never deleted.'),
	},
]

const sections: SectionLink[] = [
	{ id: 'who', label: t('absence', 'Who is who') },
	{ id: 'vacation', label: t('absence', 'Vacation') },
	{ id: 'approvals', label: t('absence', 'Approvals') },
	{ id: 'colleagues', label: t('absence', 'What colleagues see') },
	{ id: 'calendar', label: t('absence', 'Calendar') },
	{ id: 'status', label: t('absence', 'Status and out-of-office') },
	{ id: 'emails', label: t('absence', 'Emails') },
	{ id: 'holidays', label: t('absence', 'Public holidays') },
	{ id: 'handbooks', label: t('absence', 'Handbooks') },
	{ id: 'other-apps', label: t('absence', 'Other apps') },
	{ id: 'retention', label: t('absence', 'Retention') },
	{ id: 'leave-types', label: t('absence', 'Leave types') },
]

const session = computed(() => sessionStore.session)

const hrGroupOption = computed<Group>(() => groupOption(form.value?.hr_group ?? ''))

const employeesGroupOption = computed<Group | null>(() => {
	const id = form.value?.employees_group ?? ''
	return id === '' ? null : groupOption(id)
})

// An app chosen before it was disabled still shows, by its id
const workingTimeApps = computed<OtherApp[]>(() => (form.value?.working_time_apps ?? '')
	.split(',')
	.filter((id) => id !== '')
	.map((id) => apps.value.find((app) => app.id === id) ?? { id, name: id }))

const carryOverOption = computed<CarryOverOption | undefined>(() => carryOverOptions.find((option) => option.id === form.value?.carryover_policy))

const enabledTypes = computed<LeaveType[]>(() => [...leaveTypesStore.enabledLeaveTypes].sort((a, b) => a.sortOrder - b.sortOrder))

onMounted(async () => {
	await load()
	const section = sectionFromQuery(route.query.section)
	if (section) {
		await nextTick()
		jumpTo(section)
	}
})

/**
 * The link to a section: the settings route with the section in its query, so
 * the link also works when opened on its own.
 *
 * @param section the section
 */
function sectionHref(section: SettingsSection): string {
	return router.resolve({ name: 'hr-settings', query: { section } }).href
}

/**
 * Scrolls to a section and moves the focus to its heading, without touching
 * the URL: the hash holds the app's route.
 *
 * @param section the section
 */
function jumpTo(section: SettingsSection): void {
	const element = document.getElementById(`settings-${section}`)
	if (!element) {
		return
	}
	const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches
	element.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' })
	element.querySelector<HTMLElement>('h3')?.focus({ preventScroll: true })
}

/**
 * Whether a string names a setting.
 *
 * @param key the string to check
 */
function isSettingsKey(key: string): key is SettingsKey {
	return key in SECTION_OF
}

/**
 * Loads the settings.
 */
async function load(): Promise<void> {
	loading.value = true
	try {
		apply(await api.getSettings())
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not load the settings'))
	} finally {
		loading.value = false
	}
}

/**
 * Takes the server's answer. After a save, `saved` names the settings it
 * sent: what was typed in the other fields stays.
 *
 * @param answer the settings payload
 * @param saved the keys a save sent
 */
function apply(answer: Settings, saved?: string[]): void {
	form.value = saved && form.value && values.value
		? keepUnsaved<SettingsForm>(form.value, values.value, answer.values, saved)
		: { ...answer.values }
	values.value = answer.values
	groups.value = answer.groups
	employeesCount.value = answer.employeesCount
	apps.value = answer.apps
}

/**
 * Whether a group setting points at no group, or one that is gone.
 *
 * @param id group id
 */
function missing(id: string): boolean {
	return !groups.value.some((group) => group.id === id)
}

/**
 * Why a group setting needs a group.
 *
 * @param id group id, '' while none is chosen
 */
function missingText(id: string): string {
	return id === '' ? t('absence', 'No group chosen yet.') : t('absence', 'This group doesn\'t exist.')
}

/**
 * Creates the HR or employees group and chooses it (admins).
 *
 * @param kind which group
 */
async function createGroup(kind: SettingsGroupKind): Promise<void> {
	saving.value = true
	try {
		apply(await api.createSettingsGroup(kind), [`${kind}_group`])
		savedAt.value.who = Date.now()
		// The session carries whether the app is open and this user is HR
		await sessionStore.refreshSession()
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not create the group'))
	} finally {
		saving.value = false
	}
}

/**
 * A group as a select option, also when it no longer exists.
 *
 * @param id group id
 */
function groupOption(id: string): Group {
	return groups.value.find((group) => group.id === id) || { id, displayName: id }
}

/**
 * Copies one setting from an object to another.
 *
 * @param target the object to write to
 * @param source the object to read from
 * @param key the setting
 */
function copySetting<K extends SettingsKey>(target: SettingsPatch, source: SettingsForm, key: K): void {
	target[key] = source[key]
}

/**
 * Saves a field once it changed.
 *
 * @param key the setting the field holds
 */
function saveField(key: TextKey): void {
	if (!form.value || !values.value || String(form.value[key]) === String(values.value[key])) {
		return
	}
	// An emptied number field holds NaN, which the server would only refuse
	if (typeof values.value[key] === 'number' && !isNumeric(form.value[key])) {
		copySetting(form.value, values.value, key)
		return
	}
	const patch: SettingsPatch = {}
	copySetting(patch, form.value, key)
	save(patch)
}

/**
 * Saves settings, and puts the fields back when the server refuses.
 *
 * @param patch the settings to change
 */
async function save(patch: SettingsPatch): Promise<boolean> {
	const keys = Object.keys(patch).filter(isSettingsKey)
	const oldDefault = values.value?.default_entitlement
	saving.value = true
	try {
		apply(await api.updateSettings(patch), keys)
		const newDefault = values.value?.default_entitlement
		if (oldDefault !== undefined && newDefault !== undefined && newDefault !== oldDefault) {
			offerDefaultToOthers(oldDefault, newDefault)
		}
		for (const key of keys) {
			savedAt.value[SECTION_OF[key]] = Date.now()
		}
		if (['hr_group', 'employees_group', 'holidays_everyone_edits', 'handbook_url', 'hr_handbook_url'].some((key) => key in patch)) {
			// The session carries whether the app is open, this user still is HR, may edit holidays, and the handbook links.
			await sessionStore.refreshSession()
		}
		return true
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not save the setting'))
		if (form.value && values.value) {
			for (const key of keys) {
				copySetting(form.value, values.value, key)
			}
		}
		return false
	} finally {
		saving.value = false
	}
}

/**
 * A changed default reaches nobody who already has days for this year. When
 * some of them had the old default, asks whether they follow.
 *
 * @param from the default before
 * @param to the default now
 */
async function offerDefaultToOthers(from: number, to: number): Promise<void> {
	try {
		const { year, count } = await api.entitlementsOnDefault(from)
		if (count > 0) {
			changedDefault.value = { from, to, year, count }
		}
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not check who had the old default'))
	}
}

/**
 * The first choice opens the app, nothing to confirm; a change says who leaves and joins.
 *
 * @param group the chosen group
 */
function chooseEmployeesGroup(group: Group): void {
	if (!form.value || group.id === form.value.employees_group) {
		return
	}
	if (form.value.employees_group === '') {
		save({ employees_group: group.id })
	} else {
		pendingEmployeesGroup.value = group
	}
}

/**
 * Saves the employees group that was confirmed.
 */
async function changeEmployeesGroup(): Promise<void> {
	if (!pendingEmployeesGroup.value) {
		return
	}
	if (await save({ employees_group: pendingEmployeesGroup.value.id })) {
		pendingEmployeesGroup.value = null
	}
}
</script>

<style scoped lang="scss">
.sections {
	margin-bottom: calc(var(--default-grid-baseline) * 4);

	&__list {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 1) calc(var(--default-grid-baseline) * 4);
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__link {
		color: var(--color-primary-element);

		&:hover,
		&:focus-visible {
			text-decoration: underline;
		}
	}
}

.settings {
	display: grid;
	grid-template-columns: minmax(180px, 1fr) 2.5fr;
	gap: 16px 24px;
	padding-block: 20px;
	border-top: 1px solid var(--color-border);
	scroll-margin-top: calc(var(--default-grid-baseline) * 4);

	&:first-of-type {
		border-top: none;
		padding-top: 0;
	}

	@media (max-width: 800px) {
		grid-template-columns: 1fr;
	}

	h3 {
		margin: 0;
		font-size: var(--default-font-size);
	}

	&__title {
		display: flex;
		align-items: center;
		gap: 6px;
	}

	&__intro p {
		margin: 4px 0 0;
		color: var(--color-text-maxcontrast);
	}

	&__fields {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
		gap: 16px;
		align-items: start;

		&--stacked {
			display: flex;
			flex-direction: column;
			gap: 4px;
		}

		&--chips {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			gap: 8px;
		}
	}

	&__field--wide {
		grid-column: span 2;

		@media (max-width: 800px) {
			grid-column: auto;
		}
	}

	&__missing {
		display: flex;
		align-items: center;
		gap: 8px;
		margin-top: 8px;
		color: var(--color-text-maxcontrast);
	}

	&__hint {
		margin: 4px 0 0;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__muted {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}
}
</style>
