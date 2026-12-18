<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR's editor for one employee, the same from the Employees list and from the
  - profile: public holiday region, contract, leave days and carry-over rule.
  - One Save stores every part that changed, and the leave days follow the
  - contract while it is edited.
-->
<template>
	<NcAppSettingsDialog
		:open="true"
		:name="t('absence', 'Edit {name}', { name: displayName }, undefined, { escape: false, sanitize: false })"
		showNavigation
		noVersion
		@update:open="(open) => !open && close()">
		<NcAppSettingsSection id="absence-edit-region" :name="t('absence', 'Public holidays')">
			<RegionCodeField
				v-if="profile"
				:key="`region-${version}`"
				ref="region"
				:uid="uid"
				:savedCode="profile.regionCode"
				:suggestion="profile.suggestedRegion"
				:proposedCode="profile.proposedRegion"
				deferred
				@saved="changed" />
		</NcAppSettingsSection>

		<NcAppSettingsSection id="absence-edit-contract" :name="t('absence', 'Contract')">
			<ContractEditor
				v-if="profile"
				:key="`contract-${version}`"
				ref="contract"
				:uid="uid"
				:contract="profile.contract"
				@update:draft="(draft) => contractDraft = draft" />
		</NcAppSettingsSection>

		<NcAppSettingsSection id="absence-edit-days" :name="t('absence', 'Leave days {year}', { year })">
			<p v-if="!canEditDays" class="employee-edit__note">
				{{ t('absence', 'Somebody else from HR changes your own days.') }}
			</p>
			<template v-else>
				<div v-for="row in balances" :key="row.typeId" class="employee-edit__type">
					<h4 class="employee-edit__type-name">
						<span aria-hidden="true">{{ row.typeIcon }}</span> {{ row.typeLabel }}
						<span class="employee-edit__note">{{ n('absence', '{days} day · {available} left', '{days} days · {available} left', row.entitlement ?? 0, { days: fmt(row.entitlement), available: fmt(row.available) }) }}</span>
					</h4>
					<EntitlementEditor
						:key="`${row.typeId}-${version}`"
						ref="days"
						:uid="uid"
						:row="row"
						:year="year"
						:contract="contractEditor?.dirty ? contractDraft : null" />
				</div>
			</template>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="absence-edit-carry-over" :name="t('absence', 'Carry-over')">
			<CarryOverEditor
				v-if="profile"
				:key="`carry-over-${version}`"
				ref="carryOver"
				:uid="uid"
				:carryOver="profile.carryOver" />
		</NcAppSettingsSection>

		<div class="employee-edit__save">
			<span v-if="contractEditor?.problem" class="employee-edit__problem">{{ contractEditor.problem }}</span>
			<NcButton
				variant="primary"
				size="large"
				:disabled="!dirty || saving || Boolean(contractEditor?.problem)"
				@click="save">
				<template #icon>
					<NcLoadingIcon v-if="saving" :size="20" />
					<ContentSave v-else :size="20" />
				</template>
				{{ t('absence', 'Save') }}
			</NcButton>
		</div>

		<NcDialog
			:open="confirmingClose"
			:name="t('absence', 'Discard your changes?')"
			:message="t('absence', 'The changes to {name} are not saved yet.', { name: displayName }, undefined, { escape: false, sanitize: false })"
			:buttons="closeButtons"
			@update:open="confirmingClose = false" />
	</NcAppSettingsDialog>
</template>

<script setup lang="ts">
import type { Contract } from '../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref, useTemplateRef } from 'vue'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import ContentSave from 'vue-material-design-icons/ContentSave.vue'
import CarryOverEditor from './CarryOverEditor.vue'
import ContractEditor from './ContractEditor.vue'
import EntitlementEditor from './EntitlementEditor.vue'
import RegionCodeField from './RegionCodeField.vue'
import { useEmployeeEdit } from '../composables/useEmployeeEdit.ts'
import { useSessionStore } from '../stores/session.ts'
import { canEditEntitlementOf } from '../utils/access.ts'
import { serverMessage } from '../utils/errors.ts'
import { formatNumber } from '../utils/locale.ts'

const props = defineProps<{
	uid: string
	displayName: string
	year: number
}>()

const emit = defineEmits<{
	close: []
	/** Something was saved: whoever shows this person loads them again */
	changed: []
}>()

const sessionStore = useSessionStore()
const { profile, balances, load } = useEmployeeEdit(props.uid, props.year)

const regionField = useTemplateRef<InstanceType<typeof RegionCodeField>>('region')
const contractEditor = useTemplateRef<InstanceType<typeof ContractEditor>>('contract')
const daysEditors = useTemplateRef<InstanceType<typeof EntitlementEditor>[]>('days')
const carryOverEditor = useTemplateRef<InstanceType<typeof CarryOverEditor>>('carryOver')

// Bumped to start every editor again from what is saved
const version = ref(0)
// The contract as edited, for the pro rata of the leave days
const contractDraft = ref<Contract | null>(null)
const saving = ref(false)
const confirmingClose = ref(false)

// HR never changes their own days (§6)
const canEditDays = computed(() => canEditEntitlementOf(sessionStore.session, props.uid))

const dirty = computed(() => Boolean(regionField.value?.dirty
	|| contractEditor.value?.dirty
	|| daysEditors.value?.some((editor) => editor.dirty)
	|| carryOverEditor.value?.dirty))

const closeButtons = computed(() => [
	{ label: t('absence', 'Keep editing'), callback: () => {} },
	{ label: t('absence', 'Discard'), variant: 'error' as const, callback: () => emit('close') },
])

onMounted(() => reload())

/**
 * Loads the person again, keeping the dialog open.
 */
async function reload(): Promise<void> {
	try {
		await load()
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not load this employee'))
	}
}

/**
 * The region was approved or declined, which is saved at once: this dialog
 * and its opener load the person again.
 */
function changed(): void {
	emit('changed')
	reload()
}

/**
 * Saves every part that changed, the contract before the leave days so that
 * their figures follow it. Stops at the first part that fails, which says why;
 * the parts saved before it stay saved.
 */
async function save(): Promise<void> {
	const parts = [regionField.value, contractEditor.value, ...(daysEditors.value ?? []), carryOverEditor.value]
	// The browser points at a missing or wrong field before anything is saved
	for (const part of parts) {
		if (part?.dirty && 'valid' in part && !part.valid()) {
			return
		}
	}
	saving.value = true
	let saved = false
	let failed = false
	try {
		for (const part of parts) {
			if (part?.dirty) {
				await part.save()
				saved = true
			}
		}
		showSuccess(t('absence', 'Changes saved'))
	} catch {
		// The part that failed said why, and keeps what was typed in it
		failed = true
	} finally {
		saving.value = false
	}
	if (saved) {
		emit('changed')
		await reload()
	}
	if (!failed) {
		// Every editor starts again from what is now saved
		contractDraft.value = null
		version.value++
	}
}

/**
 * Closes the dialog, after asking when changes are not saved yet.
 */
function close(): void {
	if (dirty.value) {
		confirmingClose.value = true
		return
	}
	emit('close')
}

/**
 * @param v a day count, null for none
 */
function fmt(v: number | null): string {
	return v === null ? '–' : formatNumber(v)
}
</script>

<style scoped lang="scss">
.employee-edit {
	&__note {
		color: var(--color-text-maxcontrast);
		font-weight: normal;
	}

	&__save {
		position: sticky;
		bottom: 0;
		display: flex;
		align-items: center;
		justify-content: flex-end;
		gap: calc(var(--default-grid-baseline) * 3);
		margin-top: calc(var(--default-grid-baseline) * 4);
		padding: calc(var(--default-grid-baseline) * 3) 0;
		background: var(--color-main-background);
		border-top: 1px solid var(--color-border);
	}

	&__problem {
		color: var(--color-text-error, var(--color-error));
	}

	&__type + &__type {
		margin-top: 16px;
	}

	&__type-name {
		margin: 0 0 8px;
		font-size: var(--default-font-size);
		display: flex;
		align-items: baseline;
		gap: 8px;
	}
}
</style>
