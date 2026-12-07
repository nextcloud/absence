<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - The buttons of sick leave in the request sidebar (§5.6): back, still sick,
  - and for the manager and HR, still going on.
-->
<template>
	<div v-if="actions.back || actions.extend || actions.confirm" class="sick-follow-up">
		<p v-if="request.openEnded" class="sick-follow-up__note">
			{{ t('absence', 'No end date yet: it runs on until somebody says they are back.') }}
		</p>
		<div class="sick-follow-up__buttons">
			<NcButton
				v-if="actions.back"
				variant="primary"
				:disabled="busy"
				@click="dialog = 'back'">
				<template #icon>
					<Walk :size="20" />
				</template>
				{{ own ? t('absence', 'I\'m back') : t('absence', 'They are back') }}
			</NcButton>
			<NcButton
				v-if="actions.confirm"
				variant="secondary"
				:disabled="busy"
				@click="confirm">
				{{ t('absence', 'Still on sick leave') }}
			</NcButton>
			<NcButton
				v-if="actions.extend"
				variant="tertiary"
				:disabled="busy"
				@click="dialog = 'extend'">
				{{ t('absence', 'Still sick: change the end') }}
			</NcButton>
		</div>
		<SickFollowUpDialog
			v-if="dialog"
			:request="request"
			:mode="dialog"
			@close="dialog = null"
			@done="$emit('changed')" />
	</div>
</template>

<script setup lang="ts">
import type { LeaveRequest } from '../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import Walk from 'vue-material-design-icons/Walk.vue'
import SickFollowUpDialog from './SickFollowUpDialog.vue'
import api from '../services/api.ts'
import { useLeaveTypesStore } from '../stores/leaveTypes.ts'
import { useSessionStore } from '../stores/session.ts'
import { serverMessage } from '../utils/errors.ts'
import { sickFollowUps } from '../utils/sickFollowUp.ts'

const props = defineProps<{
	request: LeaveRequest
}>()
const emit = defineEmits<{
	changed: []
}>()

const session = useSessionStore().session
const leaveTypesStore = useLeaveTypesStore()
const route = useRoute()
const router = useRouter()

const dialog = ref<'back' | 'extend' | null>(null)
const busy = ref(false)

const own = computed(() => props.request.employeeUid === session.uid)
const actions = computed(() => sickFollowUps(
	props.request,
	props.request.typeId === null ? null : leaveTypesStore.leaveType(props.request.typeId),
	session,
))

// "I'm back" and "Extend" in a notification land here with ?sick=back or ?sick=extend
onMounted(() => {
	const intent = route.query.sick
	if (intent !== 'back' && intent !== 'extend') {
		return
	}
	router.replace({ path: route.path })
	if (actions.value[intent]) {
		dialog.value = intent
	}
})

/**
 * Says open-ended sick leave still goes on.
 */
async function confirm(): Promise<void> {
	busy.value = true
	try {
		await api.sickConfirm(props.request.id)
		showSuccess(t('absence', 'Confirmed. You will be asked again in a few days.'))
		emit('changed')
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not confirm the sick leave'))
	} finally {
		busy.value = false
	}
}
</script>

<style scoped lang="scss">
.sick-follow-up {
	display: flex;
	flex-direction: column;
	gap: 8px;

	&__note {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__buttons {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
	}
}
</style>
