<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ol v-if="history.length" class="timeline">
		<li v-for="ev in history" :key="ev.id" class="timeline__item">
			<span class="timeline__marker" aria-hidden="true">{{ eventMeta(ev.eventType).icon }}</span>
			<div class="timeline__body">
				<div class="timeline__head">
					<strong>{{ eventMeta(ev.eventType).label }}</strong>
					<span class="timeline__time">{{ formatDateTime(ev.createdAt) }}</span>
				</div>
				<div class="timeline__who">
					<template v-if="ev.actorUid === 'system'">
						{{ t('absence', 'Automatically') }}
					</template>
					<template v-else-if="ev.actorUid">
						<NcAvatar
							:user="ev.actorUid"
							:displayName="ev.actorName || ev.actorUid"
							:size="24"
							hideStatus />
						{{ ev.actorName || ev.actorUid }}
					</template>
					<template v-else>
						{{ ev.actorName || t('absence', 'An administrator') }}
					</template>
				</div>
				<p v-if="ev.detail" class="timeline__detail">
					{{ localizeDays(ev.detail) }}
				</p>
			</div>
		</li>
	</ol>
	<NcEmptyContent v-else :name="t('absence', 'No history yet')">
		<template #icon>
			<History :size="20" />
		</template>
	</NcEmptyContent>
</template>

<script setup lang="ts">
import type { RequestEvent, RequestEventType } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import History from 'vue-material-design-icons/History.vue'
import { formatDateTime, localizeDays } from '../utils/dates.ts'

defineProps<{
	/** The entries of a request's history, oldest first */
	history: RequestEvent[]
}>()

/** How a history entry shows */
interface EventMeta {
	label: string
	icon: string
}

/**
 * The label and icon of a history entry.
 *
 * @param type the event type, as the server names it
 */
function eventMeta(type: RequestEventType): EventMeta {
	const map: Record<string, EventMeta> = {
		request_created: { label: t('absence', 'Requested'), icon: '📝' },
		request_imported: { label: t('absence', 'Imported'), icon: '📥' },
		request_updated: { label: t('absence', 'Edited'), icon: '✏️' },
		request_edited_superseding: { label: t('absence', 'Edited (needs re-approval)'), icon: '✏️' },
		request_hr_edited: { label: t('absence', 'Adjusted by HR'), icon: '🛠️' },
		request_sick_rescheduled: { label: t('absence', 'End of the sick leave moved'), icon: '🤒' },
		disability_changed: { label: t('absence', 'Disability flag changed'), icon: '♿' },
		withdrawal_requested: { label: t('absence', 'Withdrawal requested'), icon: '↩️' },
		request_cancelled: { label: t('absence', 'Cancelled'), icon: '🚫' },
		request_restored: { label: t('absence', 'Vacation again'), icon: '🌴' },
		withdrawal_approved: { label: t('absence', 'Withdrawal approved'), icon: '↩️' },
		request_approved: { label: t('absence', 'Approved'), icon: '✅' },
		request_rejected: { label: t('absence', 'Declined'), icon: '✋' },
		withdrawal_rejected: { label: t('absence', 'Withdrawal declined'), icon: '✋' },
		request_escalated: { label: t('absence', 'With HR'), icon: '⏫' },
		comment_added: { label: t('absence', 'Comment'), icon: '💬' },
	} satisfies Record<RequestEventType, EventMeta>
	return map[type] || { label: type, icon: '•' }
}
</script>

<style scoped lang="scss">
.timeline {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 0;

	&__item {
		display: flex;
		gap: 12px;
		padding-bottom: 16px;
		position: relative;

		// connecting line between markers
		&:not(:last-child)::before {
			content: '';
			position: absolute;
			inset-inline-start: 13px;
			top: 26px;
			bottom: 0;
			width: 2px;
			background: var(--color-border);
		}
	}

	&__marker {
		flex: 0 0 auto;
		width: 28px;
		height: 28px;
		border-radius: 50%;
		display: flex;
		align-items: center;
		justify-content: center;
		font-size: 0.95rem;
		background: var(--color-background-hover);
		z-index: 1;
	}

	&__body {
		flex: 1;
		min-width: 0;
	}

	&__head {
		display: flex;
		align-items: baseline;
		justify-content: space-between;
		gap: 8px;
	}

	&__time {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
		white-space: nowrap;
	}

	&__who {
		display: flex;
		align-items: center;
		gap: 6px;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
		margin-top: 2px;
	}

	&__detail {
		margin: 6px 0 0;
		padding: 6px 10px;
		background: var(--color-background-hover);
		border-radius: var(--border-radius-small);
		font-size: var(--font-size-small);
		white-space: pre-wrap;
		overflow-wrap: anywhere;
	}
}
</style>
