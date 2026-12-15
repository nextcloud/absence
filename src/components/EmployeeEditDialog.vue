<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - HR's editor for one employee, the same from the Employees list and from the
  - profile: public holiday region, contract, leave days and carry-over rule.
  - Each part saves on its own, like it did in its own place before.
-->
<template>
	<NcAppSettingsDialog
		:open="true"
		:name="t('absence', 'Edit {name}', { name: displayName }, undefined, { escape: false, sanitize: false })"
		showNavigation
		noVersion
		@update:open="(open) => !open && emit('close')">
		<NcAppSettingsSection id="absence-edit-region" :name="t('absence', 'Public holidays')">
			<RegionCodeField
				v-if="profile"
				:uid="uid"
				:savedCode="profile.regionCode"
				:suggestion="profile.suggestedRegion"
				:proposedCode="profile.proposedRegion"
				@saved="changed" />
		</NcAppSettingsSection>

		<NcAppSettingsSection id="absence-edit-contract" :name="t('absence', 'Contract')">
			<p v-if="!canEditEntitlement" class="employee-edit__note">
				{{ t('absence', 'Somebody else from HR changes your own contract.') }}
			</p>
			<ContractEditor
				v-else-if="profile"
				:key="contractKey"
				:uid="uid"
				:contract="profile.contract"
				@saved="onContractSaved" />
		</NcAppSettingsSection>

		<NcAppSettingsSection id="absence-edit-days" :name="t('absence', 'Leave days {year}', { year })">
			<p v-if="!canEditEntitlement" class="employee-edit__note">
				{{ t('absence', 'Somebody else from HR changes your own days.') }}
			</p>
			<template v-else>
				<div v-for="row in balances" :key="row.typeId" class="employee-edit__type">
					<h4 class="employee-edit__type-name">
						<span aria-hidden="true">{{ row.typeIcon }}</span> {{ row.typeLabel }}
						<span class="employee-edit__note">{{ n('absence', '{days} day · {available} left', '{days} days · {available} left', row.entitlement ?? 0, { days: fmt(row.entitlement), available: fmt(row.available) }) }}</span>
					</h4>
					<EntitlementEditor
						:key="`${row.typeId}-${daysKey}`"
						:uid="uid"
						:row="row"
						:year="year"
						@cancel="daysKey++"
						@saved="onDaysSaved" />
				</div>
			</template>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="absence-edit-carry-over" :name="t('absence', 'Carry-over')">
			<p v-if="!canEditEntitlement" class="employee-edit__note">
				{{ t('absence', 'Somebody else from HR changes your own carry-over rule.') }}
			</p>
			<CarryOverEditor
				v-else-if="profile"
				:key="carryOverKey"
				:uid="uid"
				:carryOver="profile.carryOver"
				@saved="changed" />
		</NcAppSettingsSection>
	</NcAppSettingsDialog>
</template>

<script setup lang="ts">
import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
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

// Bumped to start an editor again from what is saved
const contractKey = ref(0)
const carryOverKey = ref(0)
const daysKey = ref(0)

// HR never changes their own days, nor the contract and carry-over rule behind them (§5.5)
const canEditEntitlement = computed(() => canEditEntitlementOf(sessionStore.session, props.uid))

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
 * A part was saved: this dialog and its opener load the person again.
 */
function changed(): void {
	emit('changed')
	reload()
}

/**
 * The editor starts again from the saved contract, and the leave days below
 * show the pro rata figure it now gives.
 */
function onContractSaved(): void {
	contractKey.value++
	daysKey.value++
	changed()
}

/**
 * The days were saved: the editors start again from them.
 */
function onDaysSaved(): void {
	daysKey.value++
	changed()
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
