<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="attachments">
		<h4 class="attachments__title">
			{{ t('absence', 'Attachments') }}
			<span class="attachments__hint">{{ t('absence', 'visible to HR and the employee') }}</span>
		</h4>
		<ul v-if="attachments.length" class="attachments__list">
			<li v-for="a in attachments" :key="a.id" class="attachments__row">
				<a
					:href="api.attachmentUrl(a.id)"
					class="attachments__link"
					target="_blank"
					rel="noreferrer noopener">
					<Paperclip :size="16" />
					{{ a.name }}
				</a>
				<span class="attachments__meta">{{ formatSize(a.size) }}</span>
				<NcButton
					v-if="canRemoveAttachment(a)"
					variant="tertiary"
					:ariaLabel="t('absence', 'Remove attachment')"
					@click="removing = a">
					<template #icon>
						<Close :size="20" />
					</template>
				</NcButton>
			</li>
		</ul>
		<template v-if="canAttach">
			<input
				ref="attachmentInput"
				type="file"
				:accept="ATTACHMENT_ACCEPT"
				class="attachments__input"
				@change="onAttachmentPicked">
			<div class="attachments__add">
				<NcButton variant="tertiary" :disabled="uploading" @click="pickAttachment">
					<template #icon>
						<Paperclip :size="20" />
					</template>
					{{ uploading ? t('absence', 'Uploading…') : t('absence', 'Attach a file') }}
				</NcButton>
				<span class="attachments__meta">{{ acceptedHint }}</span>
			</div>
		</template>

		<NcDialog
			v-if="removing"
			:name="t('absence', 'Remove {name}?', { name: removing.name }, undefined, { escape: false, sanitize: false })"
			:open="true"
			size="small"
			@update:open="(open) => !open && !removingBusy && (removing = null)">
			<p>{{ t('absence', 'The file is deleted and cannot be restored.') }}</p>
			<template #actions>
				<NcButton :disabled="removingBusy" @click="removing = null">
					{{ t('absence', 'Cancel') }}
				</NcButton>
				<NcButton variant="error" :disabled="removingBusy" @click="removeAttachment">
					{{ t('absence', 'Remove') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script setup lang="ts">
import type { Attachment } from '../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref, useTemplateRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import Close from 'vue-material-design-icons/Close.vue'
import Paperclip from 'vue-material-design-icons/Paperclip.vue'
import api from '../services/api.ts'
import { useSessionStore } from '../stores/session.ts'
import { ATTACHMENT_ACCEPT } from '../utils/attachments.ts'
import { serverMessage } from '../utils/errors.ts'

const props = defineProps<{
	requestId: number
	attachments: Attachment[]
	/** Whether the viewer may add a file */
	canAttach: boolean
	/** Loads the request again once its attachments changed */
	reload: () => Promise<void>
}>()

const sessionStore = useSessionStore()

const attachmentInputElement = useTemplateRef<HTMLInputElement>('attachmentInput')

const uploading = ref(false)
// The attachment whose removal is being confirmed
const removing = ref<Attachment | null>(null)
const removingBusy = ref(false)

// The types and size the server takes, next to the attach button
const acceptedHint = computed(() => {
	const limit = sessionStore.session.maxAttachmentBytes
	return limit
		? t('absence', 'PDF, JPEG, PNG, HEIC or WebP, up to {size} MB', { size: limit / 1024 / 1024 })
		: t('absence', 'PDF, JPEG, PNG, HEIC or WebP')
})

/**
 * Whether the viewer may remove an attachment: HR, or whoever uploaded it.
 *
 * @param a the attachment
 */
function canRemoveAttachment(a: Attachment): boolean {
	return sessionStore.session.isHr || a.uploaderUid === sessionStore.session.uid
}

/**
 * A file size in B, KB or MB.
 *
 * @param bytes the size in bytes
 */
function formatSize(bytes: number): string {
	if (bytes < 1024) {
		return bytes + ' B'
	}
	if (bytes < 1024 * 1024) {
		return Math.round(bytes / 1024) + ' KB'
	}
	return (bytes / 1024 / 1024).toFixed(1) + ' MB'
}

/**
 * Opens the file picker of the hidden input.
 */
function pickAttachment() {
	attachmentInputElement.value?.click()
}

/**
 * Uploads the picked file and reloads the request.
 *
 * @param event the change event of the file input
 */
async function onAttachmentPicked(event: Event) {
	const input = event.target
	if (!(input instanceof HTMLInputElement)) {
		return
	}
	const file = input.files?.[0]
	input.value = ''
	if (!file) {
		return
	}
	const limit = sessionStore.session.maxAttachmentBytes
	if (limit && file.size > limit) {
		showError(t('absence', 'Attachments can be up to {size} MB.', { size: limit / 1024 / 1024 }))
		return
	}
	uploading.value = true
	try {
		await api.uploadAttachment(props.requestId, file)
		await props.reload()
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not upload the file'))
	} finally {
		uploading.value = false
	}
}

/**
 * Deletes the attachment whose removal was confirmed and reloads the request.
 */
async function removeAttachment() {
	if (!removing.value) {
		return
	}
	removingBusy.value = true
	try {
		await api.deleteAttachment(removing.value.id)
		removing.value = null
		await props.reload()
	} catch (e) {
		showError(serverMessage(e) || t('absence', 'Could not remove the attachment'))
	} finally {
		removingBusy.value = false
	}
}
</script>

<style scoped lang="scss">
// hidden native input; the visible control is the NcButton
.attachments {
	margin-top: 16px;

	&__title {
		margin: 0 0 6px;
		font-size: var(--default-font-size);
	}

	&__hint {
		font-weight: 400;
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
		margin-inline-start: 6px;
	}

	&__list {
		list-style: none;
		margin: 0 0 8px;
		padding: 0;
	}

	&__row {
		display: flex;
		align-items: center;
		gap: 8px;
	}

	&__link {
		text-decoration: none;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;

		&:hover {
			text-decoration: underline;
		}
	}

	&__add {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		column-gap: 8px;
	}

	&__meta {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		flex-shrink: 0;
	}

	&__input {
		display: none;
	}
}
</style>
