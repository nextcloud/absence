<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  - Someone's name, linking to their profile where the viewer may open it.
-->
<template>
	<router-link
		v-if="link"
		class="employee-name"
		:to="uid === sessionStore.session.uid ? { name: 'profile' } : { name: 'profile-of', params: { uid } }"
		@click.stop>
		{{ name }}
	</router-link>
	<span v-else>{{ name }}</span>
</template>

<script setup lang="ts">
import { useSessionStore } from '../stores/session.ts'

defineProps<{
	uid: string
	name: string
	/** Whether the viewer may open the profile, see canOpenProfileOf() */
	link: boolean
}>()

const sessionStore = useSessionStore()
</script>

<style scoped lang="scss">
.employee-name {
	color: inherit;

	&:hover,
	&:focus-visible {
		text-decoration: underline;
	}
}
</style>
