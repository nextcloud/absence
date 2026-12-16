/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { RouteLocationNormalized, RouteLocationRaw, RouteRecordRaw } from 'vue-router'

import { createRouter, createWebHashHistory } from 'vue-router'
import AbsencesView from './views/AbsencesView.vue'
import ApprovalsView from './views/ApprovalsView.vue'
import HolidaysView from './views/HolidaysView.vue'
import HrBatchChanges from './views/hr/HrBatchChanges.vue'
import HrEmployees from './views/hr/HrEmployees.vue'
import HrExports from './views/hr/HrExports.vue'
import HrInsights from './views/hr/HrInsights.vue'
import HrSettings from './views/hr/HrSettings.vue'
import HrSickLeave from './views/hr/HrSickLeave.vue'
import HrStatistics from './views/hr/HrStatistics.vue'
import HrWhosOff from './views/hr/HrWhosOff.vue'
import MyLeave from './views/MyLeave.vue'
import ProfileView from './views/ProfileView.vue'
import TeamView from './views/TeamView.vue'
import api from './services/api.ts'
import { useRequestsStore } from './stores/requests.ts'
import { useSessionStore } from './stores/session.ts'
import { canOpenRoute } from './utils/access.ts'
import { requestRoute } from './utils/decision.ts'

/**
 * Select the linked request and show the profile of the person it is for. A
 * request that cannot be read opens over My leave, where the sidebar says why.
 *
 * @param to the link followed
 */
async function openRequest(to: RouteLocationNormalized): Promise<RouteLocationRaw> {
	const id = Number(to.params.id)
	const session = useSessionStore().session
	let page: RouteLocationRaw = { name: 'my' }
	try {
		page = requestRoute(await api.getRequest(id), session)
	} catch {
		// The sidebar loads the request again and shows the error
	}
	useRequestsStore().select(id)
	// The query carries what the link asks of the page, like ?sick=back
	return { ...page, query: to.query, replace: true }
}

const routes: RouteRecordRaw[] = [
	{ path: '/', redirect: '/my' },
	{ path: '/my', name: 'my', component: MyLeave },
	{ path: '/approvals', name: 'approvals', component: ApprovalsView },
	{ path: '/team', name: 'team', component: TeamView },
	{ path: '/team/absences', name: 'team-absences', component: AbsencesView, props: { scope: 'reports' }, meta: { manager: true } },
	{ path: '/hr/absences', name: 'hr-absences', component: AbsencesView, props: { scope: 'hr' }, meta: { hr: true } },
	{ path: '/hr/employees', name: 'hr-employees', component: HrEmployees, meta: { hr: true } },
	{ path: '/hr/batch', name: 'hr-batch', component: HrBatchChanges, meta: { hr: true } },
	{ path: '/hr/balances', redirect: '/hr/employees' },
	{ path: '/hr/statistics', name: 'hr-statistics', component: HrStatistics, meta: { hr: true } },
	{ path: '/hr/insights', name: 'hr-insights', component: HrInsights, meta: { hr: true } },
	{ path: '/hr/sick-leave', name: 'hr-sick-leave', component: HrSickLeave, meta: { hr: true } },
	{ path: '/hr/whos-off', name: 'hr-whos-off', component: HrWhosOff, meta: { hr: true } },
	{ path: '/hr/exports', name: 'hr-exports', component: HrExports, meta: { hr: true } },
	{ path: '/hr/settings', name: 'hr-settings', component: HrSettings, meta: { hr: true, admin: true } },
	{ path: '/holidays', name: 'holidays', component: HolidaysView },
	{ path: '/profile', name: 'profile', component: ProfileView },
	{ path: '/profile/:uid', name: 'profile-of', component: ProfileView, props: true },
	// Deep link from notifications, activity and the dashboard: the request opens in
	// the sidebar over the profile of the person it is for.
	{ path: '/requests/:id', name: 'request', component: MyLeave, beforeEnter: openRequest },
	{ path: '/:pathMatch(.*)*', redirect: '/my' },
]

const router = createRouter({
	history: createWebHashHistory(),
	routes,
})

// The session store needs the app's Pinia, which main.ts installs before this router.
router.beforeEach((to) => canOpenRoute(to.meta, useSessionStore().session) || { name: 'my' })

export default router
