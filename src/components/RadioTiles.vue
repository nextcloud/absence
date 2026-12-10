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
			<component :is="option.icon" class="radio-tiles__icon" :size="40" />
			<span class="radio-tiles__label">{{ option.label }}</span>
		</label>
	</div>
</template>

<script setup lang="ts" generic="T extends string">
import type { Component } from 'vue'

defineProps<{
	modelValue: T | null
	/** The radios' name, one per group on the page */
	name: string
	options: { value: T, label: string, icon: Component }[]
	required?: boolean
}>()

const emit = defineEmits<{
	'update:modelValue': [value: T]
}>()
</script>

<style scoped lang="scss">
.radio-tiles {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(150px, 180px));
	gap: 12px;
	margin-block: 8px;

	&__tile {
		display: flex;
		flex-direction: column;
		align-items: center;
		justify-content: center;
		gap: 8px;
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

	&__label {
		font-weight: bold;
	}
}
</style>
