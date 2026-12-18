<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- NcChip renders a block-level flex box; keep the chip inline next to other indicators -->
	<span class="status-chip">
		<NcChip :variant="meta.variant" :text="meta.label" noClose>
			<template #icon>
				<span aria-hidden="true">{{ meta.icon }}</span>
			</template>
		</NcChip>
	</span>
</template>

<script setup lang="ts">
import type { ChipStatus } from '../types/index.ts'

import { computed } from 'vue'
import NcChip from '@nextcloud/vue/components/NcChip'
import { statusMeta } from '../utils/status.ts'

const props = defineProps<{
	status: ChipStatus
}>()

const meta = computed(() => statusMeta(props.status))
</script>

<style scoped lang="scss">
.status-chip {
	display: inline-flex;
	vertical-align: middle;
}

// The emoji fills its square: without room it touches the rounded start of the chip
.status-chip :deep(.nc-chip__icon) {
	margin-inline-start: calc(var(--default-grid-baseline) * 1.5);
}
</style>
