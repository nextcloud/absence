<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  - Narrows an HR list or export to a group, the reports of a manager, or a
  - country or region. Each is optional; together they narrow each other.
-->
<template>
	<div class="people-filters">
		<!-- No visible labels: the "All …" placeholders say what each one narrows -->
		<NcSelect
			:modelValue="groups.find((group) => group.id === modelValue.group) ?? null"
			class="people-filters__select"
			:options="groups"
			label="displayName"
			:placeholder="t('absence', 'All groups')"
			labelOutside
			:aria-label-combobox="t('absence', 'Group')"
			@update:modelValue="change({ group: $event?.id ?? null })" />
		<NcSelectUsers
			:modelValue="managers.find((manager) => manager.id === modelValue.manager)"
			class="people-filters__select"
			:options="managers"
			:placeholder="t('absence', 'All managers')"
			labelOutside
			:aria-label-combobox="t('absence', 'Manager')"
			@update:modelValue="change({ manager: pickedUser($event)?.uid ?? null })" />
		<NcSelect
			:modelValue="modelValue.region"
			class="people-filters__select"
			:options="regions"
			:getOptionLabel="(code: string) => `${regionFlag(code)} ${code}`"
			:placeholder="t('absence', 'All countries and regions')"
			labelOutside
			:aria-label-combobox="t('absence', 'Country or region')"
			@update:modelValue="change({ region: $event ?? null })" />
	</div>
</template>

<script setup lang="ts">
import type { NcSelectUsersModel } from '@nextcloud/vue/components/NcSelectUsers'
import type { Group, PeopleFilterValues } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import api from '../services/api.ts'
import { pickedUser, userOption } from '../utils/people.ts'
import { managerOptions, regionOptions } from '../utils/peopleFilter.ts'
import { regionFlag } from '../utils/regions.ts'

const props = defineProps<{
	modelValue: PeopleFilterValues
}>()

const emit = defineEmits<{
	'update:modelValue': [value: PeopleFilterValues]
}>()

const groups = ref<Group[]>([])
const managers = ref<NcSelectUsersModel[]>([])
const regions = ref<string[]>([])

onMounted(async () => {
	try {
		const [loadedGroups, employees] = await Promise.all([api.listGroups(), api.listEmployees(new Date().getFullYear())])
		groups.value = loadedGroups
		managers.value = managerOptions(employees.rows).map(userOption)
		regions.value = regionOptions(employees.rows)
	} catch {
		// Everybody stays in: the page works without the filters
		showError(t('absence', 'Could not load the groups, managers and regions to filter by'))
	}
})

/**
 * @param value the filter that changed
 */
function change(value: Partial<PeopleFilterValues>): void {
	emit('update:modelValue', { ...props.modelValue, ...value })
}
</script>

<style scoped lang="scss">
.people-filters {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;

	&__select {
		min-width: 200px;
		flex: 1 1 200px;
	}
}
</style>
