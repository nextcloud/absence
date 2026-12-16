<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		// SPA entry (hash-based routing on the client, so a single entry suffices)
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
	],
	'ocs' => [
		['name' => 'config#session', 'url' => '/api/v1/session', 'verb' => 'GET'],
		['name' => 'config#personal', 'url' => '/api/v1/personal/config', 'verb' => 'GET'],
		['name' => 'config#updatePersonal', 'url' => '/api/v1/personal/config', 'verb' => 'PUT'],

		// Requests
		['name' => 'request#index', 'url' => '/api/v1/requests', 'verb' => 'GET'],
		['name' => 'request#show', 'url' => '/api/v1/requests/{id}', 'verb' => 'GET'],
		['name' => 'request#create', 'url' => '/api/v1/requests', 'verb' => 'POST'],
		['name' => 'request#update', 'url' => '/api/v1/requests/{id}', 'verb' => 'PUT'],
		['name' => 'request#cancel', 'url' => '/api/v1/requests/{id}/cancel', 'verb' => 'POST'],
		['name' => 'request#approve', 'url' => '/api/v1/requests/{id}/approve', 'verb' => 'POST'],
		['name' => 'request#reject', 'url' => '/api/v1/requests/{id}/reject', 'verb' => 'POST'],
		['name' => 'request#addComment', 'url' => '/api/v1/requests/{id}/comments', 'verb' => 'POST'],

		// Sick leave after it is reported (§5.6)
		['name' => 'sick#back', 'url' => '/api/v1/requests/{id}/back', 'verb' => 'POST'],
		['name' => 'sick#extend', 'url' => '/api/v1/requests/{id}/extend', 'verb' => 'POST'],
		['name' => 'sick#confirm', 'url' => '/api/v1/requests/{id}/confirm', 'verb' => 'POST'],
		['name' => 'sick#today', 'url' => '/api/v1/sick/today', 'verb' => 'GET'],

		// Attachments (doctor's notes etc., §3.8): HR and the employee only
		['name' => 'attachment#index', 'url' => '/api/v1/requests/{id}/attachments', 'verb' => 'GET'],
		['name' => 'attachment#create', 'url' => '/api/v1/requests/{id}/attachments', 'verb' => 'POST'],
		['name' => 'attachment#download', 'url' => '/api/v1/attachments/{id}', 'verb' => 'GET'],
		['name' => 'attachment#destroy', 'url' => '/api/v1/attachments/{id}', 'verb' => 'DELETE'],

		// People: HR's employees list, and the autocomplete for the employee / replacement pickers
		['name' => 'employee#remind', 'url' => '/api/v1/employees/remind', 'verb' => 'POST'],
		['name' => 'employee#index', 'url' => '/api/v1/employees', 'verb' => 'GET'],
		['name' => 'employee#missing', 'url' => '/api/v1/employees/missing', 'verb' => 'GET'],
		['name' => 'employee#search', 'url' => '/api/v1/employees/search', 'verb' => 'GET'],
		['name' => 'employee#teammates', 'url' => '/api/v1/employees/teammates', 'verb' => 'GET'],
		['name' => 'employee#away', 'url' => '/api/v1/employees/{uid}/away', 'verb' => 'GET'],
		['name' => 'employee#covering', 'url' => '/api/v1/employees/{uid}/covering', 'verb' => 'GET'],
		['name' => 'employee#exportJson', 'url' => '/api/v1/employees/json', 'verb' => 'GET'],
		['name' => 'employee#importJson', 'url' => '/api/v1/employees/json', 'verb' => 'POST'],
		['name' => 'employee#match', 'url' => '/api/v1/employees/match', 'verb' => 'POST'],
		['name' => 'employee#batch', 'url' => '/api/v1/employees/batch', 'verb' => 'POST'],
		['name' => 'employee#groups', 'url' => '/api/v1/groups', 'verb' => 'GET'],

		// Balances & entitlements
		['name' => 'balance#mine', 'url' => '/api/v1/balance', 'verb' => 'GET'],
		['name' => 'balance#team', 'url' => '/api/v1/team/balances', 'verb' => 'GET'],
		['name' => 'balance#forEmployee', 'url' => '/api/v1/employees/{uid}/balance', 'verb' => 'GET'],
		['name' => 'balance#history', 'url' => '/api/v1/employees/{uid}/vacation-history', 'verb' => 'GET'],
		['name' => 'entitlement#index', 'url' => '/api/v1/entitlements', 'verb' => 'GET'],
		['name' => 'entitlement#create', 'url' => '/api/v1/entitlements', 'verb' => 'POST'],
		['name' => 'entitlement#update', 'url' => '/api/v1/entitlements/{id}', 'verb' => 'PUT'],
		['name' => 'entitlement#bulk', 'url' => '/api/v1/entitlements/bulk', 'verb' => 'POST'],
		['name' => 'entitlement#defaultPreview', 'url' => '/api/v1/entitlements/default-preview', 'verb' => 'GET'],
		['name' => 'entitlement#applyDefault', 'url' => '/api/v1/entitlements/apply-default', 'verb' => 'POST'],
		['name' => 'entitlement#proRata', 'url' => '/api/v1/entitlements/pro-rata', 'verb' => 'GET'],
		['name' => 'entitlement#history', 'url' => '/api/v1/entitlements/{id}/history', 'verb' => 'GET'],

		// Profiles (§6.4): the person, their manager and HR read, HR edits the contract and the carry-over rule (§6.2)
		['name' => 'profile#show', 'url' => '/api/v1/profiles/{uid}', 'verb' => 'GET'],
		['name' => 'profile#updateContract', 'url' => '/api/v1/profiles/{uid}/contract', 'verb' => 'PUT'],
		['name' => 'profile#updateCarryOver', 'url' => '/api/v1/profiles/{uid}/carryover', 'verb' => 'PUT'],
		['name' => 'profile#updateRegion', 'url' => '/api/v1/profiles/{uid}/region', 'verb' => 'PUT'],
		['name' => 'profile#approveRegion', 'url' => '/api/v1/profiles/{uid}/region/approve', 'verb' => 'POST'],
		['name' => 'profile#rejectRegion', 'url' => '/api/v1/profiles/{uid}/region/reject', 'verb' => 'POST'],

		// Reference data: leave types
		['name' => 'leaveType#index', 'url' => '/api/v1/leave-types', 'verb' => 'GET'],
		['name' => 'leaveType#create', 'url' => '/api/v1/leave-types', 'verb' => 'POST'],
		['name' => 'leaveType#update', 'url' => '/api/v1/leave-types/{id}', 'verb' => 'PUT'],
		['name' => 'leaveType#destroy', 'url' => '/api/v1/leave-types/{id}', 'verb' => 'DELETE'],

		// Public holidays (§7.2): everyone reads, HR maintains
		['name' => 'holiday#index', 'url' => '/api/v1/holidays', 'verb' => 'GET'],
		['name' => 'holiday#applying', 'url' => '/api/v1/holidays/applying', 'verb' => 'GET'],
		['name' => 'holiday#regions', 'url' => '/api/v1/holidays/regions', 'verb' => 'GET'],
		['name' => 'holiday#create', 'url' => '/api/v1/holidays', 'verb' => 'POST'],
		['name' => 'holiday#import', 'url' => '/api/v1/holidays/import', 'verb' => 'POST'],
		['name' => 'holiday#history', 'url' => '/api/v1/holidays/history', 'verb' => 'GET'],
		['name' => 'holiday#update', 'url' => '/api/v1/holidays/{id}', 'verb' => 'PUT'],
		['name' => 'holiday#destroy', 'url' => '/api/v1/holidays/{id}', 'verb' => 'DELETE'],

		// App settings page (§12), HR and admins
		['name' => 'settings#show', 'url' => '/api/v1/settings', 'verb' => 'GET'],
		['name' => 'settings#update', 'url' => '/api/v1/settings', 'verb' => 'PUT'],
		['name' => 'settings#employeesPreview', 'url' => '/api/v1/settings/employees-preview', 'verb' => 'GET'],
		['name' => 'settings#createGroup', 'url' => '/api/v1/settings/groups/{kind}', 'verb' => 'POST'],

		// Past leave (§6.5)
		['name' => 'import#leave', 'url' => '/api/v1/import/leave', 'verb' => 'POST'],

		// Coverage & calendar
		['name' => 'coverage#index', 'url' => '/api/v1/coverage', 'verb' => 'GET'],
		['name' => 'calendar#index', 'url' => '/api/v1/calendar', 'verb' => 'GET'],

		// HR reporting & export
		['name' => 'report#balances', 'url' => '/api/v1/reports/balances', 'verb' => 'GET'],
		['name' => 'report#trends', 'url' => '/api/v1/reports/trends', 'verb' => 'GET'],
		['name' => 'report#sickLeave', 'url' => '/api/v1/reports/sick-leave', 'verb' => 'GET'],
		['name' => 'report#insights', 'url' => '/api/v1/reports/insights', 'verb' => 'GET'],
		['name' => 'export#requests', 'url' => '/api/v1/export/requests', 'verb' => 'GET'],
		['name' => 'export#balances', 'url' => '/api/v1/export/balances', 'verb' => 'GET'],
	],
];
