<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Someone's profile (§15.2): their leave, region code and holidays, contract,
  - carry-over rule and sick days. The person, their manager and HR see it; HR
  - edits the contract and the carry-over rule.
-->
<template>
	<div class="page page--narrow page--roomy">
		<NcEmptyContent
			v-if="refusedName !== null"
			:name="refusedName"
			:description="t('absence', 'Only {name}, their manager and HR can see this profile.', { name: refusedName }, { escape: false, sanitize: false })">
			<template #icon>
				<NcAvatar
					:user="profileUid"
					:displayName="refusedName"
					:size="64"
					:disableMenu="true"
					hideStatus />
			</template>
			<template #action>
				<NcButton :to="{ name: 'team' }">
					{{ t('absence', 'Back to the team') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<header v-else class="page__header page__header--center">
			<div class="profile__who">
				<!-- The contacts menu (mail, Talk…) for someone else; one's own has nothing to offer -->
				<NcAvatar :user="profileUid" :size="44" :disableMenu="!profile || profile.self" />
				<div>
					<h2 class="page__title">
						{{ profile ? profile.displayName : '' }}
					</h2>
					<p v-if="profile && !error" class="profile__sub">
						<template v-if="profile.manager">
							{{ t('absence', 'Reports to {name}', { name: profile.manager.displayName }, undefined, { escape: false, sanitize: false }) }}
						</template>
						<template v-else>
							{{ t('absence', 'No manager: requests go to HR') }}
						</template>
						<template v-if="profile.contacts">
							·
							<a :href="contactsUrl" target="_blank" rel="noopener noreferrer">{{ t('absence', 'See team relations') }} ↗</a>
						</template>
					</p>
				</div>
			</div>
			<div v-if="profile && (sessionStore.session.isHr || profile.canEditContract || (profile.canAdjust && balances.length))" class="profile__actions">
				<NcButton v-if="sessionStore.session.isHr" @click="openRecordForm?.({ uid: profileUid, displayName: profile.displayName })">
					<template #icon>
						<CalendarPlusOutline :size="20" />
					</template>
					{{ t('absence', 'Record absence') }}
				</NcButton>
				<NcButton v-if="profile.canAdjust && balances.length" @click="adjusting = true">
					<template #icon>
						<PlusMinusVariant :size="20" />
					</template>
					{{ t('absence', 'Adjust days') }}
				</NcButton>
				<NcButton v-if="profile.canEditContract" @click="editing = true">
					<template #icon>
						<PencilOutline :size="20" />
					</template>
					{{ t('absence', 'Edit') }}
				</NcButton>
			</div>
			<!-- One's own only, with where to change it: on someone else's it is noise -->
			<p v-if="profile && profile.self && profile.timezone" class="profile__sub">
				{{ t('absence', 'Time zone: {zone}', { zone: profile.timezone }) }}
				· <a :href="settingsUrl" target="_blank" rel="noopener noreferrer">{{ t('absence', 'Change') }} ↗</a>
			</p>
		</header>

		<AdjustDaysDialog
			v-if="adjusting && profile && balances[0]"
			:uid="profileUid"
			:displayName="profile.displayName"
			:year="year"
			:row="balances[0]"
			@close="adjusting = false"
			@saved="adjusting = false; load()" />

		<EmployeeEditDialog
			v-if="editing && profile"
			:uid="profileUid"
			:displayName="profile.displayName"
			:year="year"
			@close="editing = false"
			@changed="load" />

		<NcEmptyContent v-if="error" :name="error" />
		<SkeletonList v-else-if="!profile && refusedName === null" />
		<div v-else-if="profile" class="profile__grid">
			<section class="profile__card">
				<h3>{{ t('absence', 'Vacation {year}', { year: profile.holidays.year }) }}</h3>
				<template v-if="profile.self">
					<VacationOverview
						v-for="row in balances"
						:key="row.typeId"
						:row="row"
						:requests="ownRequests">
						<RouterLink class="profile__link" :to="{ name: 'my' }">
							{{ t('absence', 'Details in My leave') }} <span class="absence-arrow absence-directional">→</span>
						</RouterLink>
					</VacationOverview>
				</template>
				<template v-else>
					<BalanceCard v-for="row in balances" :key="row.typeId" :row="row" />
				</template>
				<NextYearEstimate v-if="nextYear" :estimate="nextYear" class="profile__note" />
				<p v-if="profile.nextLeave && !profile.self" class="profile__note">
					{{ n('absence', 'Next leave: {range}, {count} working day', 'Next leave: {range}, {count} working days', profile.nextLeave.workingDays, { range: formatRange(profile.nextLeave.startDate, profile.nextLeave.endDate), count: profile.nextLeave.workingDays }) }}
				</p>
			</section>

			<section class="profile__card">
				<ProfileCalendar
					:uid="profileUid"
					:self="profile.self"
					:isHr="sessionStore.session.isHr === true"
					:regionCode="profile.regionCode"
					:periods="profile.contract.periods" />
			</section>

			<section class="profile__card">
				<h3>{{ t('absence', 'Contract') }}</h3>
				<template v-if="current">
					<p class="profile__value">
						{{ weekdayNames(current.weekdays) }}<template v-if="current.percent !== null">
							· {{ t('absence', '{percent}%', { percent: current.percent }) }}
						</template>
					</p>
					<p v-if="since" class="profile__note">
						{{ t('absence', 'Since {date}', { date: formatDate(since) }) }}
					</p>
				</template>
				<p v-else class="profile__note">
					{{ t('absence', 'No working pattern yet: Monday to Friday is assumed.') }}
				</p>
				<p v-if="profile.contract.start" class="profile__note">
					{{ t('absence', 'Started on {date}', { date: formatDate(profile.contract.start) }) }}<template v-if="profile.contract.end">
						· {{ t('absence', 'Leaves on {date}', { date: formatDate(profile.contract.end) }) }}
					</template>
				</p>
				<p class="profile__note">
					{{ profile.self ? t('absence', 'Set by HR. Visible to you, your manager and HR.') : t('absence', 'Set by HR. Visible to this person, their manager and HR.') }}
				</p>
			</section>

			<section class="profile__card">
				<h3>{{ t('absence', 'Public holidays') }}</h3>
				<!-- The same picker for the person and for HR, suggestion included -->
				<RegionCodeField
					v-if="profile.self || profile.canEditContract"
					:uid="profile.self ? undefined : profileUid"
					:savedCode="profile.regionCode"
					:suggestion="profile.suggestedRegion"
					:proposedCode="profile.proposedRegion"
					@saved="onRegionSaved" />
				<p v-else class="profile__value">
					{{ profile.regionCode ? `${regionFlag(profile.regionCode)} ${profile.regionCode}` : t('absence', 'No region code yet') }}
				</p>
				<p class="profile__figure">
					{{ n('absence', '{count} public holiday in {year}', '{count} public holidays in {year}', profile.holidays.count, { count: profile.holidays.count, year: profile.holidays.year }) }}
					· {{ n('absence', '{count} still to come', '{count} still to come', profile.holidays.remaining, { count: profile.holidays.remaining }) }}
				</p>
				<p v-if="profile.holidays.upcoming.length" class="profile__note">
					{{ t('absence', 'Next: {days}', { days: profile.holidays.upcoming.map((day) => `${day.label}, ${formatDate(day.date)}`).join(' · ') }, undefined, { escape: false, sanitize: false }) }}
				</p>
				<RouterLink class="profile__link" :to="{ name: 'holidays' }">
					{{ t('absence', 'See the list') }}
				</RouterLink>
			</section>

			<section v-if="profile.sickAsOutOfOffice !== null" class="profile__card">
				<h3>{{ t('absence', 'What colleagues see') }}</h3>
				<p class="profile__note">
					{{ t('absence', 'Colleagues see your leave as "Vacation", "Sick" or "Absent". Your manager and HR see the leave type.') }}
				</p>
				<StatusPrivacySwitch :saved="profile.sickAsOutOfOffice" />
			</section>

			<section class="profile__card">
				<h3>{{ t('absence', 'Carry-over') }}</h3>
				<p class="profile__value">
					{{ describeCarryOverRule(profile.carryOver.override ?? profile.carryOver.company) }}
				</p>
				<p class="profile__note">
					{{ profile.carryOver.override
						? t('absence', 'Set by HR, from the rollover into {year}.', { year: profile.carryOver.override.from })
						: t('absence', 'The company setting.') }}
				</p>
			</section>

			<section v-if="profile.sick" class="profile__card">
				<h3>{{ t('absence', 'Sick days {year}', { year: profile.sick.year }) }}</h3>
				<p class="profile__figure">
					{{ n('absence', '{count} day', '{count} days', profile.sick.days, { count: profile.sick.days }) }}
					· {{ n('absence', '{count} time', '{count} times', profile.sick.times, { count: profile.sick.times }) }}
				</p>
			</section>

			<section class="profile__card profile__card--wide">
				<h3>{{ t('absence', 'Vacation by year') }}</h3>
				<VacationHistory :uid="profileUid" />
			</section>

			<section v-if="profile.history" class="profile__card">
				<h3>{{ t('absence', 'History') }}</h3>
				<ul v-if="profile.history.length" class="profile__history">
					<li v-for="(change, index) in profile.history" :key="index">
						<span class="profile__note">{{ formatDate(change.createdAt.slice(0, 10)) }} · {{ change.actorName || (change.field === 'manager' ? t('absence', 'System') : t('absence', 'Import')) }}</span>
						{{ describe(change) }}
					</li>
				</ul>
				<p v-else class="profile__note">
					{{ t('absence', 'No changes yet.') }}
				</p>
			</section>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { BalanceRow, CarryOverOverride, ContractPeriod, LeaveRequest, NextYearEstimate as NextYearEstimateData, Profile, ProfileChange } from '../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import CalendarPlusOutline from 'vue-material-design-icons/CalendarPlusOutline.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import PlusMinusVariant from 'vue-material-design-icons/PlusMinusVariant.vue'
import AdjustDaysDialog from '../components/AdjustDaysDialog.vue'
import BalanceCard from '../components/BalanceCard.vue'
import EmployeeEditDialog from '../components/EmployeeEditDialog.vue'
import NextYearEstimate from '../components/NextYearEstimate.vue'
import ProfileCalendar from '../components/ProfileCalendar.vue'
import RegionCodeField from '../components/RegionCodeField.vue'
import SkeletonList from '../components/SkeletonList.vue'
import StatusPrivacySwitch from '../components/StatusPrivacySwitch.vue'
import VacationHistory from '../components/VacationHistory.vue'
import VacationOverview from '../components/VacationOverview.vue'
import api from '../services/api.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { describeCarryOverRule } from '../utils/carryOver.ts'
import { patternSince } from '../utils/contract.ts'
import { formatDate, formatRange, toIso } from '../utils/dates.ts'
import { displayNameOf } from '../utils/displayName.ts'
import { isForbidden, serverMessage } from '../utils/errors.ts'
import { openRecordKey } from '../utils/injectionKeys.ts'
import { latestOnly } from '../utils/latest.ts'
import { namesOrNobody } from '../utils/people.ts'
import { regionFlag } from '../utils/regions.ts'
import { dayNames, inWeekOrder } from '../utils/weekdays.ts'

const props = defineProps<{
	/** Someone else's profile; the viewer's own without it */
	uid?: string
}>()

const sessionStore = useSessionStore()
const requestsStore = useRequestsStore()
const openRecordForm = inject(openRecordKey)

/** Whose profile this is */
const profileUid = computed(() => props.uid ?? sessionStore.session.uid ?? '')

// Going from one profile to the next: the answer for the previous person
// must not land on the current one.
const startLoad = latestOnly()

const profile = ref<Profile | null>(null)
const balances = ref<BalanceRow[]>([])
const nextYear = ref<NextYearEstimateData | null>(null)
// One's own requests of this year on, to split the vacation days
const ownRequests = ref<LeaveRequest[]>([])
const error = ref<string | null>(null)
// The name of the person whose profile the viewer may not see
const refusedName = ref<string | null>(null)
// HR's editor for this person is open
const editing = ref(false)
const adjusting = ref(false)
const year = new Date().getFullYear()

const contactsUrl = computed(() => generateUrl('/apps/contacts/u/{uid}', { uid: profileUid.value }))

const settingsUrl = computed(() => generateUrl('/settings/user'))

/** The working pattern of today */
const current = computed<ContractPeriod | null>(() => {
	if (!profile.value) {
		return null
	}
	const today = toIso(new Date())
	return [...profile.value.contract.periods].reverse().find((period) => period.from <= today) ?? null
})

/** When today's working pattern began, null when that is the start date */
const since = computed(() => (current.value && profile.value ? patternSince(current.value.from, profile.value.contract.start) : null))

watch(profileUid, (uid) => {
	// The editor belongs to the previous person: saving it would write to this one
	editing.value = false
	requestsStore.openedProfileOf(uid)
	load()
})

onMounted(() => {
	requestsStore.openedProfileOf(profileUid.value)
	load()
	// A recorded absence changes the balance shown here
	window.addEventListener('absence:refresh', reload)
})

onBeforeUnmount(() => {
	window.removeEventListener('absence:refresh', reload)
})

/**
 * Load again without emptying the page first
 */
function reload(): void {
	load(true)
}

/**
 * Load the profile and the vacation balance of the person
 *
 * @param quiet keep what is shown until the new data is there
 */
async function load(quiet = false): Promise<void> {
	const isLatest = startLoad()
	if (!quiet) {
		profile.value = null
	}
	error.value = null
	refusedName.value = null
	try {
		const own = props.uid === undefined || props.uid === sessionStore.session.uid
		const [loaded, balance, requests, estimate] = await Promise.all([
			api.getProfile(profileUid.value),
			api.getEmployeeBalance(profileUid.value, year),
			own ? api.listRequests({ scope: 'mine', from: `${year}-01-01`, limit: 500 }) : [],
			// A side note: the profile shows without it
			api.nextYearEstimate(profileUid.value).catch(() => null),
		])
		if (!isLatest()) {
			return
		}
		balances.value = balance.balances.filter((row) => row.countsAgainstBalance && row.typeKey === 'annual')
		ownRequests.value = requests
		nextYear.value = estimate
		profile.value = loaded
	} catch (e) {
		if (!isLatest()) {
			return
		}
		if (isForbidden(e)) {
			const name = await displayNameOf(profileUid.value)
			if (isLatest()) {
				refusedName.value = name
			}
			return
		}
		error.value = serverMessage(e) || t('absence', 'Could not load this profile')
	}
}

/**
 * The short names of a working pattern's days
 *
 * @param weekdays ISO weekdays, Mon=1
 */
function weekdayNames(weekdays: number[]): string {
	const names = dayNames()
	return inWeekOrder(weekdays).map((day) => names[day - 1]).join(', ')
}

/**
 * One line of the history, in words
 *
 * @param change the change to the contract, the carry-over rule, the region code or the manager
 */
function describe(change: ProfileChange): string {
	if (change.field === 'manager') {
		return t('absence', 'Manager {before} → {after}', { before: namesOrNobody(change.before), after: namesOrNobody(change.after) }, undefined, { escape: false, sanitize: false })
	}
	if (change.field === 'carryover') {
		const rule = (value: CarryOverOverride | null) => (value ? describeCarryOverRule(value) : t('absence', 'company setting'))
		return t('absence', 'Carry-over: {before} → {after}', { before: rule(change.before), after: rule(change.after) })
	}
	if (change.field === 'region') {
		return t('absence', 'Region code {before} → {after}', { before: change.before || t('absence', 'none'), after: change.after || t('absence', 'none') })
	}
	const latest = change.after.periods.at(-1)
	if (!latest) {
		return t('absence', 'Contract changed')
	}
	const days = weekdayNames(latest.weekdays)
	const date = formatDate(latest.from)
	return latest.percent === null
		? t('absence', 'Contract: {days} from {date}', { days, date })
		: t('absence', 'Contract: {days}, {percent}% from {date}', { days, percent: latest.percent, date })
}

/**
 * A region code was saved, by the person or by HR: the holidays follow, and
 * the session too when it is one's own
 *
 * @param code the saved code, such as `DE-BY`
 */
function onRegionSaved(code: string): void {
	load()
	if (profile.value?.self) {
		sessionStore.session.holidayCountry = code.split('-')[0] ?? ''
		sessionStore.session.holidayRegion = code.split('-')[1] ?? ''
	}
}
</script>

<style scoped lang="scss">
.profile {
	&__who {
		display: flex;
		align-items: center;
		gap: 14px;
	}

	&__actions {
		display: flex;
		gap: 8px;
		margin-inline-start: auto;
	}

	&__sub {
		color: var(--color-text-maxcontrast);
		margin: 0;

		a {
			color: var(--color-primary-element);
			font-weight: 600;
		}
	}

	&__grid {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
		gap: 16px;
	}

	&__card--wide {
		grid-column: 1 / -1;
	}

	&__card {
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container);
		padding: 16px 18px;

		h3 {
			margin: 0 0 10px;
			font-size: var(--default-font-size);
			font-weight: 600;
		}
	}

	&__value {
		font-weight: 600;
		margin: 4px 0;
	}

	&__figure {
		font-size: var(--default-font-size);
		margin: 12px 0 4px;
	}

	&__link {
		color: var(--color-primary-element);
		font-weight: 600;
	}

	&__edit {
		margin-top: 8px;
	}

	&__note {
		color: var(--color-text-maxcontrast);
		margin: 6px 0;
	}

	&__history {
		margin: 0;
		padding: 0;
		list-style: none;
		display: flex;
		flex-direction: column;
		gap: 6px;
	}
}
</style>
