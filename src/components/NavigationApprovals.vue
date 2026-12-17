<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - The Approvals entry, shown in the manager section or in the HR one.
-->
<template>
	<NcAppNavigationItem :name="t('absence', 'Approvals')" :to="{ name: 'approvals' }">
		<template #icon="{ active }">
			<ClipboardCheck v-if="active" :size="20" />
			<ClipboardCheckOutline v-else :size="20" />
		</template>
		<template v-if="count > 0" #counter>
			<NcCounterBubble :count="count" type="highlighted" />
		</template>
	</NcAppNavigationItem>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import ClipboardCheck from 'vue-material-design-icons/ClipboardCheck.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'

defineProps<{
	/** Requests waiting for a decision */
	count: number
}>()
</script>
