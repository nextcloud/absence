<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Before new default vacation days are saved: only new employees get them, or
  - everyone's days follow them from this year or the next, for their contract (§6.1).
-->
<template>
	<NcDialog
		:name="t('absence', 'Change the default vacation days')"
		:open="true"
		size="normal"
		@update:open="(open) => !open && $emit('close')">
		<div class="default-change">
			<div class="default-change__figures">
				<span class="default-change__days default-change__days--old">{{ formatNumber(change.from) }}</span>
				<ArrowRight class="absence-directional" :size="24" />
				<span class="default-change__days">{{ formatNumber(change.to) }}</span>
				<span class="default-change__muted">{{ t('absence', 'days per year, full time') }}</span>
			</div>

			<div>
				<h3 class="default-change__heading">
					{{ t('absence', 'Who gets the new default') }}
				</h3>
				<RadioTiles v-model="choice" name="default-change-who" :options="choices" />
			</div>

			<NcNoteCard v-if="choice === 'new'" type="info">
				{{ t('absence', 'Nobody\'s days change. People who join without days get {days} from the daily job.', { days: formatNumber(change.to) }) }}
			</NcNoteCard>

			<template v-else>
				<div>
					<NcRadioGroup v-model="yearChoice" :label="t('absence', 'From')">
						<NcRadioGroupButton :value="String(thisYear)" :label="t('absence', '{year}, this year', { year: thisYear })" />
						<NcRadioGroupButton :value="String(thisYear + 1)" :label="String(thisYear + 1)" />
					</NcRadioGroup>
					<p class="default-change__muted">
						{{ year === thisYear
							? t('absence', 'Balances for {year} change right away.', { year })
							: t('absence', '{year} stays as it is. The new days count from 1 January {next}.', { year: thisYear, next: year }) }}
					</p>
				</div>

				<SkeletonList v-if="!preview" :rows="3" />
				<p v-else-if="preview.rows.length === 0" class="default-change__empty">
					{{ t('absence', 'Nobody\'s days change with this default.') }}
				</p>
				<div v-else class="people">
					<div class="people__header">
						<span class="people__count people__count--change">
							{{ n('absence', '{count} changes', '{count} change', tickedCount, { count: tickedCount }) }}
						</span>
						<span class="people__count">
							{{ n('absence', '{count} keeps their days', '{count} keep their days', keepCount, { count: keepCount }) }}
						</span>
						<NcButton class="people__toggle" variant="tertiary" @click="tickAll(!allTicked)">
							{{ allTicked ? t('absence', 'Untick all') : t('absence', 'Tick all') }}
						</NcButton>
					</div>
					<template v-for="group in groups" :key="group.key">
						<p v-if="group.byHand" class="people__caption">
							{{ t('absence', 'Set by hand, unticked: tick to give them the new default anyway') }}
						</p>
						<ul class="people__list">
							<li v-for="row in group.rows" :key="row.uid" class="person">
								<NcCheckboxRadioSwitch :modelValue="ticked.has(row.uid)" @update:modelValue="tick(row.uid, $event)">
									<span class="hidden-visually">{{ row.displayName }}</span>
								</NcCheckboxRadioSwitch>
								<NcAvatar
									:user="row.uid"
									:displayName="row.displayName"
									:size="32"
									hideStatus
									disableMenu />
								<span class="person__who">
									<span class="person__name">{{ row.displayName }}</span>
									<span class="default-change__muted">{{ describeContract(row, year) }}</span>
								</span>
								<NcChip
									v-if="row.setByHand"
									variant="warning"
									:text="t('absence', 'Set by hand')"
									noClose />
								<span class="person__days">
									<span class="person__old">{{ formatNumber(row.current) }}</span>
									<ArrowRight class="absence-directional" :size="16" />
									<span class="person__new">{{ formatNumber(row.proposed) }}</span>
									<!-- The months outside the contract stay in this year, the base goes on -->
									<span v-if="row.adjustment" class="person__adjustment">
										{{ t('absence', '{days} pro rata', { days: signedDays(row.adjustment) }) }}
									</span>
								</span>
							</li>
						</ul>
					</template>
				</div>

				<p v-if="preview?.ownSkipped" class="default-change__muted">
					{{ t('absence', 'Your own days are left out: somebody else from HR changes those.') }}
				</p>
				<NcNoteCard v-if="preview?.rows.length" type="info">
					{{ t('absence', 'Each change goes to the person\'s entitlement history.') }}
				</NcNoteCard>
			</template>
		</div>

		<template #actions>
			<NcButton :disabled="saving" @click="$emit('close')">
				{{ t('absence', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="saving || (choice === 'everyone' && !preview)" @click="confirm">
				{{ tickedCount > 0
					? n('absence', 'Save and update {count} person', 'Save and update {count} people', tickedCount, { count: tickedCount })
					: t('absence', 'Save the default') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { DefaultEntitlementChange, DefaultEntitlementChoice, DefaultPreview, DefaultPreviewRow } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import ArrowRight from 'vue-material-design-icons/ArrowRight.vue'
import SproutOutline from 'vue-material-design-icons/SproutOutline.vue'
import RadioTiles from './RadioTiles.vue'
import SkeletonList from './SkeletonList.vue'
import api from '../services/api.ts'
import { describeContract, splitByHand } from '../utils/defaultChange.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatNumber } from '../utils/locale.ts'

const props = withDefaults(defineProps<{
	change: DefaultEntitlementChange
	/** The parent is saving the default and the days */
	saving?: boolean
}>(), {
	saving: false,
})

const emit = defineEmits<{
	close: []
	confirm: [choice: DefaultEntitlementChoice]
}>()

const thisYear = new Date().getFullYear()

const choice = ref<'new' | 'everyone'>('new')
const yearChoice = ref(String(thisYear + 1))
const preview = ref<DefaultPreview | null>(null)
const ticked = ref(new Set<string>())
// Only the answer to the latest request counts when the year is switched quickly
let loads = 0

const year = computed(() => Number(yearChoice.value))

const choices = computed(() => [
	{
		value: 'new' as const,
		icon: SproutOutline,
		label: t('absence', 'New employees only'),
		hint: t('absence', 'Everyone keeps the days they have. People who join from now on start with {days}.', { days: formatNumber(props.change.to) }),
	},
	{
		value: 'everyone' as const,
		icon: AccountGroupOutline,
		label: t('absence', 'Everyone, adjusted to their contract'),
		hint: t('absence', 'Days follow the new default for each person\'s working days. Months outside their contract this year go in as an adjustment.'),
	},
])

const groups = computed(() => {
	const { onDefault, byHand } = splitByHand(preview.value?.rows ?? [])
	return [
		{ key: 'default', byHand: false, rows: onDefault },
		{ key: 'byHand', byHand: true, rows: byHand },
	].filter((group) => group.rows.length > 0)
})

const tickedRows = computed<DefaultPreviewRow[]>(() => choice.value === 'everyone'
	? (preview.value?.rows ?? []).filter((row) => ticked.value.has(row.uid))
	: [])

const tickedCount = computed(() => tickedRows.value.length)
// Unticked rows keep their days as much as the unchanged ones
const keepCount = computed(() => (preview.value?.unchanged ?? 0) + (preview.value?.rows.length ?? 0) - tickedCount.value)

const allTicked = computed(() => preview.value !== null && tickedCount.value === preview.value.rows.length)

watch([choice, year], load)

/**
 * Loads whose days the new default changes from the chosen year, unless that
 * list is already there.
 */
async function load(): Promise<void> {
	if (choice.value !== 'everyone' || preview.value?.year === year.value) {
		return
	}
	const current = ++loads
	preview.value = null
	try {
		const answer = await api.previewDefaultEntitlement(props.change.from, props.change.to, year.value)
		if (current === loads) {
			preview.value = answer
			ticked.value = new Set(splitByHand(answer.rows).onDefault.map((row) => row.uid))
		}
	} catch (e) {
		if (current === loads) {
			showError(serverMessage(e) || t('absence', 'Could not check whose days change'))
			choice.value = 'new'
		}
	}
}

/**
 * A day count with its sign, like "−15".
 *
 * @param days the days
 */
function signedDays(days: number): string {
	return (days > 0 ? '+' : '−') + formatNumber(Math.abs(days))
}

/**
 * Ticks or unticks one person.
 *
 * @param uid the person
 * @param on whether they get the new default
 */
function tick(uid: string, on: boolean): void {
	const next = new Set(ticked.value)
	if (on) {
		next.add(uid)
	} else {
		next.delete(uid)
	}
	ticked.value = next
}

/**
 * Ticks or unticks everyone listed.
 *
 * @param on whether they get the new default
 */
function tickAll(on: boolean): void {
	ticked.value = new Set(on ? (preview.value?.rows ?? []).map((row) => row.uid) : [])
}

/**
 * Hands the choice to the parent, which saves the default and then the days.
 */
function confirm(): void {
	emit('confirm', choice.value === 'everyone'
		? { year: year.value, uids: tickedRows.value.map((row) => row.uid) }
		: null)
}
</script>

<style scoped lang="scss">
.default-change {
	display: flex;
	flex-direction: column;
	gap: 16px;

	p {
		margin: 0;
	}

	&__figures {
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 8px;
		padding: 12px 16px;
		border-radius: var(--border-radius-element);
		background: var(--color-background-hover);
	}

	&__days {
		font-size: var(--absence-font-size-figure);
		font-weight: 600;

		&--old {
			color: var(--color-text-maxcontrast);
			text-decoration: line-through;
		}
	}

	&__heading {
		margin: 0 0 4px;
		font-size: var(--default-font-size);
		font-weight: 600;
	}

	&__muted,
	&__empty {
		color: var(--color-text-maxcontrast);
	}

	&__empty {
		padding: 16px;
		text-align: center;
	}
}

.people {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);

	&__header {
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 8px;
		padding-block: 8px;
		padding-inline: 16px 8px;
		border-bottom: 1px solid var(--color-border);
	}

	&__count {
		padding: 2px 10px;
		border-radius: var(--border-radius-pill);
		background: var(--color-background-dark);
		font-weight: 600;

		&--change {
			background: var(--color-primary-element-light);
			color: var(--color-primary-element-light-text);
		}
	}

	&__toggle {
		margin-inline-start: auto;
	}

	&__caption {
		padding-block: 12px 4px;
		padding-inline: 16px;
		border-top: 1px solid var(--color-border);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__list {
		margin: 0;
		padding: 0;
		list-style: none;
	}
}

.person {
	display: flex;
	align-items: center;
	gap: 8px;
	padding-block: 6px;
	padding-inline: 8px 16px;

	& + & {
		border-top: 1px solid var(--color-border);
	}

	&__who {
		display: flex;
		flex-direction: column;
		flex: 1;
		min-width: 0;
	}

	&__name {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__days {
		display: flex;
		align-items: center;
		gap: 4px;
		white-space: nowrap;
	}

	&__old {
		color: var(--color-text-maxcontrast);
		text-decoration: line-through;
	}

	&__new {
		color: var(--color-success-text);
		font-weight: 600;
	}

	&__adjustment {
		margin-inline-start: 4px;
		color: var(--color-text-maxcontrast);
	}
}
</style>
