/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { InjectionKey } from 'vue'
import type { UserRef } from '../types/index.ts'

// Provided by App.vue, which owns the request form.

/** Opens the form for a new request */
export const openNewKey: InjectionKey<() => void> = Symbol('absence:openNew')

/** Opens the form HR records an absence with */
// With a person, the form opens with them picked: their profile records for them
export const openRecordKey: InjectionKey<(employee?: UserRef) => void> = Symbol('absence:openRecord')
