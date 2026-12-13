<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul v-if="comments.length" class="comments">
		<li v-for="c in comments" :key="c.id" class="comments__item">
			<div class="comments__head">
				<NcAvatar
					:user="c.authorUid"
					:displayName="c.authorName || c.authorUid"
					:size="24"
					hideStatus />
				<strong>{{ c.authorName || c.authorUid }}</strong>
				<NcDateTime
					v-if="c.createdAt"
					class="comments__time"
					:timestamp="new Date(c.createdAt)"
					ignoreSeconds />
			</div>
			<p>{{ c.body }}</p>
		</li>
	</ul>
	<NcEmptyContent v-else :name="t('absence', 'No comments yet')" :description="withheld ? undefined : t('absence', 'Start the conversation below.')">
		<template #icon>
			<CommentOutline :size="20" />
		</template>
	</NcEmptyContent>
	<div v-if="!withheld" class="comment-add">
		<NcTextArea v-model="draft" :label="t('absence', 'Write a comment')" rows="2" />
		<NcButton variant="secondary" :disabled="draft.trim() === '' || busy" @click="$emit('post')">
			{{ t('absence', 'Send') }}
		</NcButton>
	</div>
</template>

<script setup lang="ts">
import type { RequestComment } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import CommentOutline from 'vue-material-design-icons/CommentOutline.vue'

/** The comment being typed */
const draft = defineModel<string>({ required: true })

defineProps<{
	comments: RequestComment[]
	/** A confidential absence seen by someone outside HR: no thread */
	withheld: boolean
	/** While a change to the request is under way */
	busy: boolean
}>()

defineEmits<{
	/** Send the comment typed */
	post: []
}>()

</script>

<style scoped lang="scss">
.comments {
	list-style: none;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);

	&__item {
		background: var(--color-background-hover);
		border-radius: var(--border-radius-large, 12px);
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);

		p {
			margin: var(--default-grid-baseline) 0 0;
		}
	}

	&__head {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		font-size: var(--font-size-small);
	}

	&__time {
		margin-inline-start: auto;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}
}

.comment-add {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: flex-end;
}
</style>
