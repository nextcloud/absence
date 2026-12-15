<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="page page--narrow page--roomy">
		<header class="page__header page__header--center">
			<h2 class="page__title">
				{{ t('absence', 'My leave') }}
			</h2>
			<NcButton class="page__primary" variant="primary" @click="openNew">
				<template #icon>
					<Plus :size="20" />
				</template>
				{{ t('absence', 'New request') }}
			</NcButton>
		</header>

		<section v-if="nextBreak" class="hero" :style="{ '--accent': nextBreak.color }">
			<span class="hero__emoji" aria-hidden="true">{{ nextBreak.icon }}</span>
			<div class="hero__text">
				<span class="hero__eyebrow">{{ nextBreak.eyebrow }}</span>
				<!-- role="timer" is the ticking-value role, and it is silent by default —
				     an aria-live region here would read the countdown out every second. -->
				<strong
					class="hero__headline"
					:class="{ 'hero__headline--ticking': nextBreak.live }"
					:role="nextBreak.live ? 'timer' : undefined">{{ nextBreak.headline }}</strong>
				<span class="hero__sub">{{ nextBreak.sub }}</span>
			</div>
			<NcButton v-if="nextBreak.sickLeave" variant="primary" @click="backFrom = nextBreak.sickLeave">
				{{ t('absence', 'I\'m back') }}
			</NcButton>
		</section>

		<section
			v-for="group in balances"
			:key="group.year"
			class="overview"
			:aria-labelledby="'absence-balance-' + group.year">
			<h3 :id="'absence-balance-' + group.year" class="overview__title">
				{{ t('absence', 'Balance {year}', { year: group.year }) }}
			</h3>
			<BalanceCard v-for="row in group.rows" :key="row.typeId + '-' + row.year" :row="row" />
		</section>

		<section class="requests">
			<h3 class="requests__title">
				{{ t('absence', 'Upcoming and pending') }}
			</h3>
			<SkeletonList v-if="requestsStore.loading" :rows="4" />
			<template v-else-if="requestsStore.requests.length">
				<TransitionGroup
					v-if="requestParts.upcoming.length"
					tag="ul"
					name="rli"
					class="requests__list">
					<RequestListItem
						v-for="r in requestParts.upcoming"
						:key="r.id"
						:request="r"
						:active="requestsStore.selectedId === r.id"
						@select="requestsStore.select($event)" />
				</TransitionGroup>
				<p v-else class="requests__none">
					{{ t('absence', 'No upcoming leave and no open requests.') }}
				</p>
				<template v-if="requestParts.past.length">
					<NcButton
						class="requests__toggle"
						variant="tertiary"
						size="small"
						:aria-expanded="showPast ? 'true' : 'false'"
						aria-controls="absence-past-requests"
						@click="showPast = !showPast">
						<template #icon>
							<ChevronUp v-if="showPast" :size="20" />
							<ChevronDown v-else :size="20" />
						</template>
						{{ showPast
							? t('absence', 'Hide past requests')
							: t('absence', 'Show past requests ({count})', { count: requestParts.past.length }) }}
					</NcButton>
					<TransitionGroup
						v-show="showPast"
						id="absence-past-requests"
						tag="ul"
						name="rli"
						class="requests__list">
						<RequestListItem
							v-for="r in requestParts.past"
							:key="r.id"
							:request="r"
							:active="requestsStore.selectedId === r.id"
							@select="requestsStore.select($event)" />
					</TransitionGroup>
				</template>
			</template>
			<NcEmptyContent
				v-else
				:name="t('absence', 'No leave requests yet')"
				:description="t('absence', 'Your leave requests will appear here once you submit one.')">
				<template #icon>
					<PalmIllustration />
				</template>
				<template #action>
					<NcButton variant="primary" @click="openNew">
						{{ t('absence', 'Request time off') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</section>

		<YearInReview :year="year" />

		<section v-if="leaveByMonth || sickByMonth" class="charts">
			<div v-if="leaveByMonth" class="surface">
				<BarChart :title="t('absence', 'Leave taken by month ({year})', { year })" :data="leaveByMonth" />
			</div>
			<template v-if="sickByMonth">
				<div v-if="sickByMonth.some((bar) => bar.value > 0)" class="surface">
					<BarChart :title="t('absence', 'Sick days by month ({year})', { year })" :data="sickByMonth" />
				</div>
				<div v-else class="surface charts__empty">
					<!-- The empty chart keeps its title and size; the message takes the place of the bars -->
					<div class="charts__placeholder">
						<BarChart :title="t('absence', 'Sick days by month ({year})', { year })" :data="sickByMonth" />
					</div>
					<p class="charts__empty-text">
						{{ t('absence', 'No sick days in {year}', { year }) }}
					</p>
				</div>
			</template>
		</section>

		<SickFollowUpDialog
			v-if="backFrom"
			:request="backFrom"
			mode="back"
			@close="backFrom = null"
			@done="reload" />
	</div>
</template>

<script setup lang="ts">
import type { LeaveTypeLook } from '../stores/leaveTypes.ts'
import type { BalanceRow, LeaveRequest } from '../types/index.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import BalanceCard from '../components/BalanceCard.vue'
import BarChart from '../components/BarChart.vue'
import PalmIllustration from '../components/PalmIllustration.vue'
import RequestListItem from '../components/RequestListItem.vue'
import SickFollowUpDialog from '../components/SickFollowUpDialog.vue'
import SkeletonList from '../components/SkeletonList.vue'
import YearInReview from '../components/YearInReview.vue'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { celebratedIds } from '../utils/celebrations.ts'
import { addWorkingDaysByMonth, formatCountdown, formatDate, formatRange, toIso } from '../utils/dates.ts'
import { openNewKey } from '../utils/injectionKeys.ts'
import { locale } from '../utils/locale.ts'
import { balanceYears, NEXT_YEAR_FROM_MONTH, splitRequests } from '../utils/myLeave.ts'
import { isSickLeaveType } from '../utils/sickFollowUp.ts'

const requestsStore = useRequestsStore()
const leaveTypesStore = useLeaveTypesStore()
const sessionStore = useSessionStore()

/** The hero above the balances: the leave to look forward to, or the one going on */
interface NextBreak {
	icon: string
	color: string
	eyebrow: string
	headline: string
	sub: string
	/** Whether the headline counts down in seconds */
	live: boolean
	/** The sick leave the person is on, to say they are back */
	sickLeave?: LeaveRequest
}

/** One bar of a month chart */
interface MonthBar {
	label: string
	value: number
	color?: string
}

// Inside this window the hero counts down in seconds rather than whole days.
// Two days is roughly where "2 days to go" stops being the more useful sentence.
const LIVE_COUNTDOWN_MS = 48 * 60 * 60 * 1000

// Which of my own approvals have already been celebrated, so the confetti fires
// once when leave is approved — not again on every later visit, and never for the
// backlog that already existed the first time this browser ran the app.
const CELEBRATED_KEY = 'absence:celebrated'

const openNewRequest = inject(openNewKey)

// The clock the hero reads from. Kept in state rather than called inline so
// the countdown re-renders — and so a tab left open overnight still rolls
// its day count over at midnight instead of freezing on yesterday.
const now = ref(Date.now())
// The sick leave "I'm back" was clicked on
const backFrom = ref<LeaveRequest | null>(null)
// Next year's balance when the all-years answer has none: fetched from December on
const nextYearRows = ref<BalanceRow[]>([])
// Whether the requests that are done with are listed
const showPast = ref(false)
let clock: ReturnType<typeof setInterval> | undefined

// Primitives, so the parts of the page that read only the date do not
// re-render with every tick of the clock
const year = computed(() => new Date(now.value).getFullYear())
const month = computed(() => new Date(now.value).getMonth())
const todayIso = computed(() => toIso(new Date(now.value)))

/** The balance cards, grouped by year */
const balances = computed(() => {
	const loaded = requestsStore.balance.balances
	const extra = loaded.some((b) => b.year === year.value + 1) ? [] : nextYearRows.value
	return balanceYears([...loaded, ...extra], year.value, month.value)
})

/** My requests: what is still ahead or open, and what is done with */
const requestParts = computed(() => splitRequests(requestsStore.requests, todayIso.value))

/** Approved counting leave (annual etc.) per month of the current year. */
const leaveByMonth = computed(() => monthChart((type) => type.countsAgainstBalance !== false && type.key !== 'sick', null))

/** Sick days per month of the current year, or null when the type is not configured. */
const sickByMonth = computed(() => {
	const sickType = leaveTypesStore.leaveTypes.find((type) => type.key === 'sick')
	if (!sickType) {
		return null
	}
	return monthChart((type) => type.key === 'sick', sickType.color)
})

/** The soonest upcoming (or ongoing) approved leave, as a motivating hero. */
const nextBreak = computed<NextBreak | null>(() => {
	const today = toIso(new Date(now.value))
	const approved = requestsStore.requests
		.filter((r) => r.status === 'APPROVED' && r.endDate >= today)
		.sort((a, b) => a.startDate.localeCompare(b.startDate))
	const r = approved[0]
	if (!r) {
		return null
	}
	const type = leaveTypesStore.leaveType(r.typeId)
	const range = formatRange(r.startDate, r.endDate)
	if (r.startDate <= today) {
		// The hero already renders the leave type's own icon next to this text, so
		// the palm that used to be baked into the string was a second, type-blind
		// one — it wished a holiday on whatever the absence actually was. Sick
		// leave is not something to enjoy, either.
		const sick = isSickLeaveType(type)
		const headline = sick
			? t('absence', 'Get well soon.')
			: t('absence', 'Enjoy your time off')
		return {
			icon: type.icon,
			color: type.color,
			eyebrow: t('absence', 'You are off right now'),
			headline,
			sub: r.openEnded
				? `${type.label} · ${t('absence', 'since {date}, no end date yet', { date: formatDate(r.startDate) })}`
				: `${type.label} · ${range}`,
			live: false,
			sickLeave: sick ? r : undefined,
		}
	}
	const remaining = new Date(r.startDate + 'T00:00:00').getTime() - now.value
	// The last two days are the ones worth watching, and "1 day to go" is a
	// poor description of an afternoon — so the final stretch ticks.
	if (remaining <= LIVE_COUNTDOWN_MS) {
		return {
			icon: type.icon,
			color: type.color,
			eyebrow: t('absence', 'Almost there'),
			headline: t('absence', '{countdown} to go', { countdown: formatCountdown(remaining) }),
			sub: `${type.label} · ${range}`,
			live: true,
		}
	}
	return {
		icon: type.icon,
		color: type.color,
		eyebrow: t('absence', 'Your next break'),
		headline: n('absence', '%n day to go', '%n days to go', Math.round(remaining / 86400000)),
		sub: `${type.label} · ${range}`,
		live: false,
	}
})

onMounted(() => {
	reload()
	window.addEventListener('absence:refresh', reload)
	clock = setInterval(tick, 1000)
})

onBeforeUnmount(() => {
	window.removeEventListener('absence:refresh', reload)
	clearInterval(clock)
})

/**
 * Advance the hero's clock. The interval runs every second but only commits a
 * new value when the rendered text can have changed — otherwise a page showing
 * "12 days to go" would re-render its whole request list once a second, all
 * year, to display the same sentence.
 */
function tick(): void {
	const current = Date.now()
	if (nextBreak.value?.live || current - now.value >= 60000) {
		now.value = current
	}
}

/**
 * BarChart data (12 months of the current year) from my approved requests
 * whose type matches. Months without leave stay at zero so the chart is
 * always visible.
 *
 * @param typeMatches which leave types to count
 * @param color the colour of the bars
 */
function monthChart(typeMatches: (type: LeaveTypeLook) => boolean, color: string | null): MonthBar[] {
	const buckets = new Array<number>(12).fill(0)
	for (const r of requestsStore.requests) {
		if (r.status !== 'APPROVED' || !typeMatches(leaveTypesStore.leaveType(r.typeId))) {
			continue
		}
		addWorkingDaysByMonth(buckets, r.startDate, r.endDate, r.workingDays, year.value)
	}
	return buckets.map((value, month) => ({
		label: new Date(year.value, month, 1).toLocaleDateString(locale(), { month: 'short' }),
		value: Math.round(value * 10) / 10,
		...(color ? { color } : {}),
	}))
}

/**
 * Open the form for a new request
 */
function openNew(): void {
	openNewRequest?.()
}

/**
 * Load my requests and balances, then celebrate what was approved meanwhile
 */
async function reload(): Promise<void> {
	await Promise.all([
		requestsStore.loadRequests({ scope: 'mine' }),
		// No year on purpose: the server then answers with every year, which the request form reads.
		requestsStore.loadMyBalance(),
	])
	celebrateNewApprovals()
	await loadNextYear()
}

/**
 * From December on, fetch next year's balance when the all-years answer left it
 * out, as it does for a year without entitlements or leave yet.
 */
async function loadNextYear(): Promise<void> {
	const next = year.value + 1
	if (month.value < NEXT_YEAR_FROM_MONTH || requestsStore.balance.balances.some((b) => b.year === next)) {
		nextYearRows.value = []
		return
	}
	try {
		nextYearRows.value = (await api.getMyBalance(next)).balances.filter((b) => b.year === next)
	} catch {
		// Next year's cards are an extra: the page goes on without them
		nextYearRows.value = []
	}
}

/**
 * Fire a one-time celebration when one of my own leave requests has newly
 * been approved since the last visit. Sick leave and past-dated records are
 * excluded — this is for a trip to look forward to, not every status change.
 */
function celebrateNewApprovals(): void {
	// One list per account: several people can share a browser.
	const key = `${CELEBRATED_KEY}:${sessionStore.session.uid}`
	let raw: string | null
	try {
		raw = window.localStorage.getItem(key)
	} catch {
		return // no storage (private mode, etc.) — skip quietly.
	}
	const today = toIso(new Date())
	const remembered = celebratedIds(requestsStore.requests, today)
	const persist = () => {
		try {
			window.localStorage.setItem(key, JSON.stringify(remembered))
		} catch { /* ignore */ }
	}
	// First run on this browser: adopt the existing approvals silently so the
	// backlog never sets off a burst — only future approvals celebrate.
	if (raw === null) {
		persist()
		return
	}
	let seen: Set<unknown>
	try {
		const stored: unknown = JSON.parse(raw)
		if (!Array.isArray(stored)) {
			throw new TypeError('The celebrated list is not a list')
		}
		seen = new Set<unknown>(stored)
	} catch {
		persist()
		return
	}
	const fresh = requestsStore.requests.filter((r) => {
		if (r.status !== 'APPROVED' || seen.has(r.id) || r.endDate < today) {
			return false
		}
		// Only a genuine trip to look forward to — never sick leave, and never
		// a withheld confidential absence (its type is null on this view).
		const type = leaveTypesStore.leaveType(r.typeId)
		return type.countsAgainstBalance === true && type.key && type.key !== 'sick'
	})
	persist()
	const first = fresh[0]
	if (!first) {
		return
	}
	window.dispatchEvent(new CustomEvent('absence:celebrate'))
	const type = leaveTypesStore.leaveType(first.typeId)
	showSuccess(t('absence', 'Approved: {type}. Enjoy ✈️', { type: type.label }, { escape: false, sanitize: false }))
}
</script>

<style scoped lang="scss">

.hero {
	display: flex;
	align-items: center;
	gap: 16px;
	padding: calc(var(--default-grid-baseline, 4px) * 4);
	border-radius: var(--border-radius-container);
	background: linear-gradient(135deg,
		color-mix(in srgb, var(--accent) 22%, var(--color-main-background)),
		color-mix(in srgb, var(--accent) 8%, var(--color-main-background)));
	border: 1px solid color-mix(in srgb, var(--accent) 30%, transparent);

	&__emoji {
		font-size: 2.4rem;
		line-height: 1;
	}

	&__text {
		display: flex;
		flex-direction: column;
		gap: 2px;
	}

	&__eyebrow {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}

	&__headline {
		font-size: var(--default-font-size);

		// Proportional digits make a ticking clock jitter as the glyph widths change.
		&--ticking {
			font-variant-numeric: tabular-nums;
			font-feature-settings: 'tnum';
		}
	}

	&__sub {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}
}

.overview {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline, 4px) * 3);

	&__title {
		margin: 0;
		font-size: var(--default-font-size);
	}
}

.charts {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
	gap: calc(var(--default-grid-baseline, 4px) * 3);

	&__empty {
		position: relative;
	}

	&__placeholder :deep(.chart__svg) {
		visibility: hidden;
	}

	&__empty-text {
		position: absolute;
		inset: 0;
		display: flex;
		align-items: center;
		justify-content: center;
		margin: 0;
		color: var(--color-text-maxcontrast);
	}
}

.requests {
	&__title {
		margin: 0 0 12px;
		font-size: var(--default-font-size);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: 2px;
		padding: 0;
		margin: 0;
		list-style: none;
	}

	&__none {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__toggle {
		margin-block: calc(var(--default-grid-baseline, 4px) * 2);
	}
}
</style>
