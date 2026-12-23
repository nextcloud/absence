<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppSidebar
		v-if="detail"
		ref="sidebar"
		:name="type.label"
		:subname="subLabel"
		@close="$emit('close')">
		<template #description>
			<StatusChip :status="leaveTypesStore.displayStatus(detail)" />
		</template>

		<NcAppSidebarTab id="details" :name="t('absence', 'Details')" :order="1">
			<template #icon>
				<InformationOutline :size="20" />
			</template>
			<div class="section">
				<!-- Short notice bears on whether to approve at all, so it leads the tab
				     the decide buttons are on rather than sitting behind the Coverage one. -->
				<NcNoteCard v-if="shortNoticeLabel" type="warning">
					{{ shortNoticeLabel }}
				</NcNoteCard>
				<NcNoteCard v-if="detail.managerAway" type="info">
					{{ t('absence', '{name} is away until {date} and will look at this request when back.', { name: detail.managerAway.name, date: formatDate(detail.managerAway.until) }, undefined, { escape: false, sanitize: false }) }}
				</NcNoteCard>
				<NcStepper
					v-if="progress"
					:steps="progress.steps"
					:modelValue="progress.current"
					:ariaLabel="t('absence', 'Request progress')" />
				<dl class="facts">
					<dt>{{ t('absence', 'Employee') }}</dt>
					<dd class="facts__decided">
						<NcAvatar
							:user="detail.employeeUid"
							:displayName="employeeName"
							:size="24"
							hideStatus />
						<EmployeeName :uid="detail.employeeUid" :name="employeeName" :link="canOpenProfile" />
					</dd>
					<dt>{{ t('absence', 'Type') }}</dt>
					<dd><LeaveTypeChip :typeId="detail.typeId" /></dd>
					<dt>{{ t('absence', 'Dates') }}</dt>
					<dd>{{ rangeLabel }}</dd>
					<dt>{{ t('absence', 'Working days') }}</dt>
					<dd class="facts__balance">
						<span>{{ detail.workingDays }}</span>
						<span v-if="yearSplit" class="facts__muted">
							{{ t('absence', '{kept} from {year} · {moved} from {next}', { kept: fmtDays(yearSplit.kept), year: yearSplit.year, moved: fmtDays(yearSplit.moved), next: yearSplit.year + 1 }) }}
						</span>
						<span v-if="countedDays !== null" class="facts__warning">
							<AlertOutline :size="16" />
							{{ n('absence', 'The dates add up to {days} working day', 'The dates add up to {days} working days', countedDays, { days: countedDays }) }}
						</span>
					</dd>
					<!-- What this absence leaves them with, so nobody has to go to the
					     Balances report to find out. Absent for leave that counts against
					     nothing, where "available" has no answer. -->
					<template v-if="detail.disability">
						<dt>{{ t('absence', 'Disability') }}</dt>
						<dd>
							<Wheelchair :size="16" class="sidebar__inline-icon" />
							{{ t('absence', 'Disability-related, visible to HR only') }}
						</dd>
					</template>
					<template v-if="detail.balance?.following">
						<dt>{{ t('absence', 'Balance') }}</dt>
						<dd class="facts__years">
							<template v-for="balance in [detail.balance, detail.balance.following]" :key="balance.year">
								<span class="facts__year">{{ balance.year }}</span>
								<span class="facts__balance">
									<strong>{{ t('absence', '{days} left', { days: fmtDays(balance.available) }) }}</strong>
									<span class="facts__muted">
										{{ t('absence', 'Taken: {days}', { days: fmtDays(balance.used) }) }}
									</span>
									<span v-if="balance.pending > 0" class="facts__muted">
										{{ t('absence', 'Pending: {days}', { days: fmtDays(balance.pending) }) }}
									</span>
								</span>
							</template>
						</dd>
					</template>
					<template v-else-if="detail.balance">
						<dt>{{ t('absence', 'Balance {year}', { year: detail.balance.year }) }}</dt>
						<dd class="facts__balance">
							<strong>{{ t('absence', 'Available: {days}', { days: fmtDays(detail.balance.available) }) }}</strong>
							<span class="facts__muted">
								{{ t('absence', 'Taken: {days}', { days: fmtDays(detail.balance.used) }) }}
							</span>
							<span v-if="detail.balance.pending > 0" class="facts__muted">
								{{ t('absence', 'Pending: {days}', { days: fmtDays(detail.balance.pending) }) }}
							</span>
						</dd>
					</template>
					<template v-if="detail.replacements.length > 1">
						<dt>{{ t('absence', 'Replacements') }}</dt>
						<dd class="facts__covering">
							<span v-for="replacement in detail.replacements" :key="replacement.uid">
								<span class="facts__decided">
									<NcAvatar :user="replacement.uid" :size="24" hideStatus />
									{{ replacement.displayName }}
								</span>
								<span class="facts__muted">{{ formatRange(replacement.firstDay, replacement.lastDay) }}</span>
							</span>
						</dd>
					</template>
					<template v-else-if="detail.replacementUid">
						<dt>{{ t('absence', 'Replacement') }}</dt>
						<dd class="facts__decided">
							<NcAvatar :user="detail.replacementUid" :size="24" hideStatus />
							{{ detail.replacementName || detail.replacementUid }}
						</dd>
					</template>
					<template v-if="detail.reason">
						<dt>{{ t('absence', 'Reason') }}</dt>
						<dd>{{ detail.reason }}</dd>
					</template>
					<template v-if="detail.decidedBy">
						<dt v-if="detail.status === 'REJECTED'">
							{{ t('absence', 'Declined by') }}
						</dt>
						<dt v-else>
							{{ t('absence', 'Approved by') }}
						</dt>
						<dd class="facts__decided">
							<NcAvatar
								:user="detail.decidedBy"
								:displayName="detail.decidedByName || detail.decidedBy"
								:size="24"
								hideStatus />
							{{ detail.decidedByName || detail.decidedBy }}<span v-if="decidedAtLabel" class="facts__muted"> · {{ decidedAtLabel }}</span>
						</dd>
					</template>
					<template v-if="detail.noteProvided !== null">
						<dt>{{ t('absence', 'Doctor\'s note') }}</dt>
						<dd>{{ detail.noteProvided ? t('absence', 'Provided to HR') : t('absence', 'Not yet provided to HR') }}</dd>
					</template>
					<template v-if="detail.decisionComment">
						<dt>{{ t('absence', 'Note') }}</dt>
						<dd>{{ detail.decisionComment }}</dd>
					</template>
				</dl>

				<RequestAttachments
					v-if="detail.canAttach || (detail.attachments && detail.attachments.length)"
					:requestId="detail.id"
					:attachments="detail.attachments"
					:canAttach="detail.canAttach"
					:reload="load" />

				<SickFollowUp :request="detail" @changed="onSickFollowUp" />

				<div class="actions">
					<template v-if="detail.canDecide && decidable">
						<NcButton variant="primary" :disabled="busy" @click="approve">
							<template #icon>
								<Check :size="20" />
							</template>
							{{ decideLabelApprove }}
						</NcButton>
						<NcButton
							ref="declineButton"
							variant="secondary"
							:disabled="busy"
							:aria-expanded="rejecting ? 'true' : 'false'"
							@click="startReject">
							<template #icon>
								<Close :size="20" />
							</template>
							{{ decideLabelReject }}
						</NcButton>
					</template>
					<template v-if="detail.canModify && modifiable">
						<NcButton
							v-if="canEdit"
							variant="secondary"
							:disabled="busy"
							@click="$emit('edit', detail)">
							<template #icon>
								<PencilOutline :size="20" />
							</template>
							{{ t('absence', 'Edit') }}
						</NcButton>
						<NcButton
							v-if="canCancel(detail.status, hrOverride)"
							variant="tertiary"
							:disabled="busy"
							@click="startCancel">
							<template #icon>
								<CancelIcon :size="20" />
							</template>
							{{ cancelText }}
						</NcButton>
					</template>
				</div>
				<p v-if="takenLeave" class="taken-note">
					{{ t('absence', 'This leave is over. Ask HR if it needs a change.') }}
				</p>

				<p v-if="cancelDone" class="outcome" role="status">
					{{ cancelDone }}
				</p>

				<div v-if="rejecting" class="reject">
					<NcTextArea
						ref="rejectField"
						v-model="rejectComment"
						:label="t('absence', 'Reason for declining')"
						rows="2" />
					<div class="reject__actions">
						<NcButton variant="tertiary" @click="stopReject">
							{{ t('absence', 'Back') }}
						</NcButton>
						<NcButton variant="error" :disabled="rejectComment.trim() === '' || busy" @click="reject">
							{{ t('absence', 'Decline request') }}
						</NcButton>
					</div>
				</div>
			</div>
		</NcAppSidebarTab>

		<NcAppSidebarTab
			v-if="detail.coverage"
			id="coverage"
			:name="t('absence', 'Coverage')"
			:order="2">
			<template #icon>
				<AccountGroupOutline :size="20" />
			</template>
			<CoveragePanel :coverage="detail.coverage" />
		</NcAppSidebarTab>

		<NcAppSidebarTab id="comments" :name="t('absence', 'Comments')" :order="3">
			<template #icon>
				<CommentOutline :size="20" />
			</template>
			<div class="section">
				<RequestComments
					v-model="newComment"
					:comments="detail.comments"
					:withheld="withheld"
					:busy="busy"
					@post="postComment" />
			</div>
		</NcAppSidebarTab>

		<NcAppSidebarTab id="history" :name="t('absence', 'History')" :order="4">
			<template #icon>
				<History :size="20" />
			</template>
			<div class="section">
				<RequestHistory :history="detail.history" />
			</div>
		</NcAppSidebarTab>
	</NcAppSidebar>
	<NcAppSidebar
		v-else
		:name="t('absence', 'Loading…')"
		loading
		@close="$emit('close')" />
</template>

<script setup lang="ts">
import type { LeaveRequestDetail } from '../types/index.ts'

import { isAxiosError } from '@nextcloud/axios'
import { showConfirmation, showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcAppSidebarTab from '@nextcloud/vue/components/NcAppSidebarTab'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcStepper from '@nextcloud/vue/components/NcStepper'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import CancelIcon from 'vue-material-design-icons/Cancel.vue'
import Check from 'vue-material-design-icons/Check.vue'
import Close from 'vue-material-design-icons/Close.vue'
import CommentOutline from 'vue-material-design-icons/CommentOutline.vue'
import History from 'vue-material-design-icons/History.vue'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import Wheelchair from 'vue-material-design-icons/Wheelchair.vue'
import CoveragePanel from './CoveragePanel.vue'
import EmployeeName from './EmployeeName.vue'
import LeaveTypeChip from './LeaveTypeChip.vue'
import RequestAttachments from './RequestAttachments.vue'
import RequestComments from './RequestComments.vue'
import RequestHistory from './RequestHistory.vue'
import SickFollowUp from './SickFollowUp.vue'
import StatusChip from './StatusChip.vue'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useRequestsStore } from '../stores/requests.ts'
import { useSessionStore } from '../stores/session.ts'
import { canOpenProfileOf } from '../utils/access.ts'
import { formatDate, formatDateTime, formatRange, toIso } from '../utils/dates.ts'
import { serverMessage } from '../utils/errors.ts'
import { canCancel, cancelLabel, cancelOutcome, cancelQuestion, canEditStatus, isDecidable, isHrOverride, isModifiable, isTakenLeaveOfOwn } from '../utils/requestActions.ts'
import { requestSteps } from '../utils/requestSteps.ts'

const emit = defineEmits<{
	close: []
	edit: [request: LeaveRequestDetail]
	changed: []
	updated: []
	decided: [id: number]
}>()
const leaveTypesStore = useLeaveTypesStore()
const sessionStore = useSessionStore()
const requestsStore = useRequestsStore()

const detail = ref<LeaveRequestDetail | null>(null)
const busy = ref(false)
const rejecting = ref(false)
/** What the last cancel did, shown until the sidebar closes */
const cancelDone = ref('')
const rejectComment = ref('')
const newComment = ref('')

const sidebar = useTemplateRef<InstanceType<typeof NcAppSidebar>>('sidebar')
const declineButton = useTemplateRef<InstanceType<typeof NcButton>>('declineButton')
const rejectField = useTemplateRef<InstanceType<typeof NcTextArea>>('rejectField')

// The reason box opens below the buttons, out of the way of the eye: the focus
// goes into it, whether Decline was pressed here or in a notification.
watch(rejecting, async (open) => {
	if (open) {
		await nextTick()
		rejectField.value?.focus()
	}
})

const type = computed(() => leaveTypesStore.leaveType(detail.value?.typeId))

const rangeLabel = computed(() => detail.value ? formatRange(detail.value.startDate, detail.value.endDate) : '')

/** Older payloads carry no name; the uid is a poor label but better than blank. */
const employeeName = computed(() => detail.value?.employeeName || detail.value?.employeeUid || '')
const canOpenProfile = computed(() => !!detail.value && canOpenProfileOf(sessionStore.session, detail.value.employeeUid, detail.value.managerUid))

/**
 * Whose absence this is, shown under the title — but only for other people's
 * leave. On your own there is nobody to disambiguate, and naming you back at
 * yourself just crowds out the dates.
 */
const subLabel = computed(() => {
	if (!detail.value || detail.value.employeeUid === sessionStore.session.uid) {
		return rangeLabel.value
	}
	return `${employeeName.value} · ${rangeLabel.value}`
})

const decidedAtLabel = computed(() => detail.value && detail.value.decidedAt ? formatDateTime(detail.value.decidedAt) : '')

/**
 * The short-notice warning, phrased to match the one in the notification and
 * the email (NoticeService::sentence) so the same request never reads two
 * different ways. Absent unless the server sent one, which it only does for
 * someone who may decide and while a decision is still outstanding.
 */
const shortNoticeLabel = computed(() => {
	const notice = detail.value?.shortNotice
	if (!notice) {
		return ''
	}
	if (notice.days > 0) {
		return n('absence', 'The leave starts in %n day, less than the {period} days of notice expected.', 'The leave starts in %n days, less than the {period} days of notice expected.', notice.days, { period: notice.noticePeriod })
	}
	if (notice.days === 0) {
		return t('absence', 'The leave starts today, with none of the {period} days of notice expected.', { period: notice.noticePeriod })
	}
	return t('absence', 'The leave has already started, though {period} days of notice are expected.', { period: notice.noticePeriod })
})

/** A confidential absence seen by someone outside HR: no category, no thread. */
const withheld = computed(() => detail.value?.typeId === null)

/** Leave HR booked without an approval: there are no steps to show */
const recorded = computed(() => detail.value !== null && leaveTypesStore.displayStatus(detail.value) === 'RECORDED')
// Leave HR recorded never went through a review: no progress to show
const progress = computed(() => (detail.value && !recorded.value ? requestSteps(detail.value.status) : null))

const decidable = computed(() => detail.value !== null && isDecidable(detail.value.status))

const modifiable = computed(() => detail.value !== null && isModifiable(detail.value.status))

const canEdit = computed(() => detail.value !== null && canEditStatus(detail.value.status))

/** Own leave that is over: the edit and cancel buttons are gone, so say why */
const takenLeave = computed(() => detail.value !== null && !detail.value.canModify
	&& isTakenLeaveOfOwn(detail.value, sessionStore.session.uid, toIso(new Date())))

const isWithdrawal = computed(() => detail.value?.status === 'WITHDRAWAL_PENDING')

const decideLabelApprove = computed(() => isWithdrawal.value ? t('absence', 'Approve withdrawal') : t('absence', 'Approve'))

const decideLabelReject = computed(() => isWithdrawal.value ? t('absence', 'Keep leave') : t('absence', 'Decline'))

/** HR cancelling outright, with no withdrawal-approval step (§5.6) */
const hrOverride = computed(() => detail.value !== null
	&& isHrOverride(sessionStore.session, detail.value.employeeUid, leaveTypesStore.isHrRecorded(detail.value)))

const cancelText = computed(() => detail.value ? cancelLabel(detail.value.status, hrOverride.value) : '')

onMounted(() => {
	// App.vue remounts this component (via :key="requestsStore.selectedId") whenever the
	// selection changes, so loading once on mount always reflects the current id.
	load()
})

/**
 * Loads the selected request and resets the decline and cancel forms.
 */
/**
 * Sick leave moved on: the sidebar and every open list show it
 */
async function onSickFollowUp() {
	await load()
	emit('changed')
}

/**
 *
 */
async function load() {
	if (!requestsStore.selectedId) {
		detail.value = null
		return
	}
	try {
		detail.value = await api.getRequest(requestsStore.selectedId)
		requestsStore.shows(detail.value.employeeUid)
	} catch {
		showError(t('absence', 'Could not load the request'))
		emit('close')
		return
	}
	rejecting.value = false
	rejectComment.value = ''
	if (requestsStore.focusSidebar) {
		// Opened as the next request of a queue: its heading takes the focus the
		// decided one had, so the keyboard stays in the sidebar
		requestsStore.focusSidebar = false
		await nextTick()
		sidebar.value?.focus()
	}
}

/**
 * A 409 means the request is no longer what is on screen: show what it is now,
 * so the next click decides on that.
 *
 * @param error the failed call
 */
async function reloadIfChanged(error: unknown) {
	if (isAxiosError(error) && error.response?.status === 409) {
		await load()
	}
}

/**
 * Approves the request, or its withdrawal.
 */
async function approve() {
	if (!detail.value) {
		return
	}
	const id = detail.value.id
	busy.value = true
	try {
		await requestsStore.approveRequest(id, undefined, detail.value.updatedAt)
		emit('decided', id)
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not approve'))
		await reloadIfChanged(e)
	} finally {
		busy.value = false
	}
}

/** What the dates add up to, while it differs from the days entered */
const countedDays = computed(() => {
	const counted = detail.value?.countedDays ?? null
	return counted !== null && counted !== detail.value?.workingDays ? counted : null
})

/** How a leave over New Year shares its days between the two years */
const yearSplit = computed(() => {
	const balance = detail.value?.balance
	if (!detail.value || !balance || detail.value.endDate.slice(0, 4) === detail.value.startDate.slice(0, 4)) {
		return null
	}
	return { year: balance.year, kept: detail.value.workingDays - balance.nextYear, moved: balance.nextYear }
})

/**
 * A day count without a trailing `.0`, so "22 days" not "22.0 days".
 *
 * @param value day count
 */
function fmtDays(value: number): string {
	const days = Math.round(value * 10) / 10
	return n('absence', '%n day', '%n days', days)
}

/**
 * Opens the box for the reason of a decline.
 */
function startReject() {
	rejecting.value = true
}

/**
 * Closes the box for the reason again, back to the button that opened it.
 */
async function stopReject() {
	rejecting.value = false
	await nextTick()
	declineButton.value?.$el.focus()
}

/**
 * Declines the request, or its withdrawal, with the reason typed.
 */
async function reject() {
	if (!detail.value) {
		return
	}
	const id = detail.value.id
	busy.value = true
	try {
		await requestsStore.rejectRequest(id, rejectComment.value, detail.value.updatedAt)
		emit('decided', id)
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not decline'))
		await reloadIfChanged(e)
	} finally {
		busy.value = false
	}
}

/**
 * Asks before cancelling: it cannot be taken back. A cancelled request has to
 * be sent again, a withdrawal waits for approval, and HR's cancel is final.
 */
async function startCancel() {
	if (!detail.value) {
		return
	}
	rejecting.value = false
	// Closing the dialog without an answer is a no as well
	const confirmed = await showConfirmation({
		name: cancelText.value,
		text: cancelQuestion(detail.value.status, hrOverride.value, employeeName.value),
		labelConfirm: cancelText.value,
		labelReject: t('absence', 'Back'),
		severity: hrOverride.value ? 'warning' : 'info',
	}).catch(() => false)
	if (confirmed) {
		await cancel()
	}
}

/**
 * Cancels the request, or asks for its withdrawal once it is approved. The
 * sidebar stays on the request: its new status and a line saying what happened
 * are the feedback, and the lists behind it reload.
 */
async function cancel() {
	if (!detail.value) {
		return
	}
	busy.value = true
	try {
		const result = await requestsStore.cancelRequest(detail.value.id)
		const outcome = cancelOutcome(result.status, hrOverride.value, employeeName.value)
		await load()
		cancelDone.value = outcome
		emit('updated')
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not cancel'))
	} finally {
		busy.value = false
	}
}

/**
 * Posts the comment typed and reloads the request.
 */
async function postComment() {
	if (!detail.value) {
		return
	}
	busy.value = true
	try {
		await api.addComment(detail.value.id, newComment.value)
		newComment.value = ''
		await load()
	} catch {
		showError(t('absence', 'Could not add comment'))
	} finally {
		busy.value = false
	}
}
</script>

<style scoped lang="scss">
.section {
	padding: calc(var(--default-grid-baseline, 4px) * 3);
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline, 4px) * 3);
}

.facts {
	display: grid;
	grid-template-columns: auto 1fr;
	gap: 6px 14px;
	margin: 0;

	dt {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	dd {
		margin: 0;
		font-weight: 400;
	}

	&__decided {
		display: flex;
		align-items: center;
		gap: 6px;
	}

	&__covering {
		display: flex;
		flex-direction: column;
		gap: 8px;

		.facts__muted {
			display: block;
			padding-inline-start: 26px;
		}
	}

	&__muted {
		color: var(--color-text-maxcontrast);
		font-weight: 400;
	}

	&__warning {
		color: var(--color-warning-text);

		.material-design-icon {
			display: inline-flex;
			vertical-align: -3px;
			margin-inline-end: 4px;
		}
	}

	// The balance is three facts, not one sentence: stack them so the headline
	// number stays the thing the eye lands on.
	&__balance {
		display: flex;
		flex-direction: column;
		gap: 1px;
	}

	// Leave over New Year: one balance per year, the year beside its numbers
	&__years {
		display: grid;
		grid-template-columns: auto 1fr;
		gap: 6px 12px;
	}

	&__year {
		color: var(--color-text-maxcontrast);
		font-variant-numeric: tabular-nums;
	}
}

.actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.taken-note {
	margin-block: 0 calc(var(--default-grid-baseline) * 3);
	color: var(--color-text-maxcontrast);
}

.outcome {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.reject {
	display: flex;
	flex-direction: column;
	gap: 8px;

	&__actions {
		display: flex;
		justify-content: flex-end;
		gap: 8px;
	}
}

.sidebar__inline-icon {
	display: inline-flex;
	vertical-align: middle;
}
</style>
