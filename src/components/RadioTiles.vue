<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - A choice between a few options shown as big square tiles. Native radios
  - underneath, so the keyboard, `required` and form validation work as usual.
-->
<template>
	<div class="radio-tiles">
		<label
			v-for="option in options"
			:key="option.value"
			class="radio-tiles__tile"
			:class="{ 'radio-tiles__tile--checked': modelValue === option.value }">
			<input
				class="hidden-visually"
				type="radio"
				:name="name"
				:value="option.value"
				:checked="modelValue === option.value"
				:required="required"
				@change="emit('update:modelValue', option.value)">
			<span class="radio-tiles__emoji" aria-hidden="true">{{ option.emoji }}</span>
			<span class="radio-tiles__label">{{ option.label }}</span>
			<span v-if="option.hint" class="radio-tiles__hint">{{ option.hint }}</span>
			<span v-if="modelValue === option.value" class="radio-tiles__check" aria-hidden="true">✓</span>
		</label>
	</div>
</template>

<script setup lang="ts" generic="T extends string">
defineProps<{
	modelValue: T | null
	/** The radios' name, one per group on the page */
	name: string
	options: { value: T, label: string, emoji: string, hint?: string }[]
	required?: boolean
}>()

const emit = defineEmits<{
	'update:modelValue': [value: T]
}>()
</script>

<style scoped lang="scss">
.radio-tiles {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(150px, 180px));
	justify-content: center;
	gap: 32px;
	margin-block: 8px;

	&__tile {
		position: relative;
		display: flex;
		flex-direction: column;
		align-items: center;
		justify-content: center;
		gap: 4px;
		aspect-ratio: 1;
		padding: 16px;
		border: 2px solid var(--color-border-maxcontrast);
		border-radius: var(--border-radius-container-large, var(--border-radius-large));
		text-align: center;
		cursor: pointer;

		&:hover {
			background-color: var(--color-background-hover);
		}

		&:has(input:focus-visible) {
			outline: 2px solid var(--color-main-text);
			outline-offset: 2px;
		}

		&--checked {
			border-color: var(--color-primary-element);
			background-color: var(--color-primary-element-light);
			color: var(--color-primary-element-light-text);

			&:hover {
				background-color: var(--color-primary-element-light-hover);
			}
		}
	}

	&__emoji {
		font-size: 44px;
		line-height: 1.2;
		margin-bottom: 4px;
	}

	&__label {
		font-weight: bold;
	}

	&__hint {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__tile--checked &__hint {
		color: inherit;
	}

	&__check {
		position: absolute;
		top: 8px;
		inset-inline-end: 8px;
		display: flex;
		align-items: center;
		justify-content: center;
		width: 24px;
		height: 24px;
		border-radius: 50%;
		background-color: var(--color-primary-element);
		color: var(--color-primary-element-text);
		font-weight: bold;
	}
}
</style>
