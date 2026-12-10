<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Absence\Tests\Unit;

use OCA\Absence\ConfigLexicon;
use OCA\Absence\Service\ConfigService;
use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\Preset;
use OCP\Config\ValueType;
use PHPUnit\Framework\TestCase;

class ConfigLexiconTest extends TestCase {
	private ConfigLexicon $lexicon;

	protected function setUp(): void {
		parent::setUp();
		$this->lexicon = new ConfigLexicon();
	}

	/** @return array<string,Entry> */
	private function entriesByKey(array $entries): array {
		$byKey = [];
		foreach ($entries as $entry) {
			$byKey[$entry->getKey()] = $entry;
		}
		return $byKey;
	}

	public function testDeclaresAllAdminAndInternalKeys(): void {
		$keys = array_keys($this->entriesByKey($this->lexicon->getAppConfigs()));
		sort($keys);
		$expected = [
			ConfigLexicon::KEY_CALDAV_PERSONAL,
			ConfigLexicon::KEY_CALDAV_SHARED,
			ConfigLexicon::KEY_CARRYOVER_CAP,
			ConfigLexicon::KEY_CARRYOVER_EXPIRY,
			ConfigLexicon::KEY_CARRYOVER_POLICY,
			ConfigLexicon::KEY_CARRYOVER_REMINDER_YEAR,
			ConfigLexicon::KEY_DEFAULT_ENTITLEMENT,
			ConfigLexicon::KEY_EMPLOYEES_GROUP,
			ConfigLexicon::KEY_ESCALATION_WINDOW,
			ConfigLexicon::KEY_FORMER_EMPLOYEE_RETENTION,
			ConfigLexicon::KEY_HANDBOOK_URL,
			ConfigLexicon::KEY_HOLIDAYS_EVERYONE,
			ConfigLexicon::KEY_HR_GROUP,
			ConfigLexicon::KEY_HR_HANDBOOK_URL,
			ConfigLexicon::KEY_LAST_ROLLOVER_YEAR,
			ConfigLexicon::KEY_MAIL_QUOTE_TEXT,
			ConfigLexicon::KEY_LEAVE_RETENTION,
			ConfigLexicon::KEY_MAX_CONCURRENT,
			ConfigLexicon::KEY_NOTICE_PERIOD,
			ConfigLexicon::KEY_REMINDER_CUTOFF,
			ConfigLexicon::KEY_WITHDRAWAL_CUTOFF,
			ConfigLexicon::KEY_ESCALATION_DIGEST_DAY,
			ConfigLexicon::KEY_REMINDER_LEAD,
			ConfigLexicon::KEY_COLLEAGUES_SEE_SICK,
			ConfigLexicon::KEY_SICK_SELF_REPORT,
			ConfigLexicon::KEY_SICK_REPORT_DAYS_BACK,
			ConfigLexicon::KEY_SICK_CONFIRM_DAYS,
			ConfigLexicon::KEY_SICK_ALERT_WEEKS,
			ConfigLexicon::KEY_SICK_FOLLOWUP_DAY,
			ConfigLexicon::KEY_SICK_NOTE_CUTOFF,
			ConfigLexicon::KEY_WORKING_TIME_APPS,
			ConfigLexicon::KEY_PRESENCE_SYNC,
		];
		sort($expected);
		$this->assertSame($expected, $keys);
	}

	public function testDeclaresAllUserKeys(): void {
		$keys = array_keys($this->entriesByKey($this->lexicon->getUserConfigs()));
		sort($keys);
		$this->assertSame([
			ConfigLexicon::KEY_CARRYOVER_REMINDED_YEAR,
			ConfigLexicon::KEY_HOLIDAY_COUNTRY,
			ConfigLexicon::KEY_HOLIDAY_REGION,
			ConfigLexicon::KEY_HOLIDAY_REGION_PROPOSED,
			ConfigLexicon::KEY_REGION_REMINDED_AT,
			ConfigLexicon::KEY_SICK_ALERTED_ON,
			ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE,
		], $keys);
	}

	public function testDefaultsAndTypesMatchTheDocumentedBehaviour(): void {
		$entries = $this->entriesByKey($this->lexicon->getAppConfigs());

		$this->assertSame(ValueType::STRING, $entries[ConfigLexicon::KEY_HR_GROUP]->getValueType());
		$this->assertSame('', $entries[ConfigLexicon::KEY_HR_GROUP]->getDefault(Preset::NONE));

		$this->assertSame(ValueType::FLOAT, $entries[ConfigLexicon::KEY_DEFAULT_ENTITLEMENT]->getValueType());
		$this->assertSame('28', $entries[ConfigLexicon::KEY_DEFAULT_ENTITLEMENT]->getDefault(Preset::NONE));

		$this->assertSame(ValueType::FLOAT, $entries[ConfigLexicon::KEY_CARRYOVER_CAP]->getValueType());
		$this->assertSame(ValueType::INT, $entries[ConfigLexicon::KEY_ESCALATION_WINDOW]->getValueType());
		$this->assertSame('3', $entries[ConfigLexicon::KEY_ESCALATION_WINDOW]->getDefault(Preset::NONE));

		$this->assertSame(ConfigService::CARRYOVER_CAPPED, $entries[ConfigLexicon::KEY_CARRYOVER_POLICY]->getDefault(Preset::NONE));
		// Colleagues see sick leave as "Sick" on a new install, unless the person hides theirs
		$this->assertSame(ValueType::BOOL, $entries[ConfigLexicon::KEY_COLLEAGUES_SEE_SICK]->getValueType());
		$this->assertSame('1', $entries[ConfigLexicon::KEY_COLLEAGUES_SEE_SICK]->getDefault(Preset::NONE));

		// Two weeks, the notice period the app documents as its default.
		$this->assertSame(ValueType::INT, $entries[ConfigLexicon::KEY_NOTICE_PERIOD]->getValueType());
		$this->assertSame('14', $entries[ConfigLexicon::KEY_NOTICE_PERIOD]->getDefault(Preset::NONE));

		$this->assertSame(ValueType::BOOL, $entries[ConfigLexicon::KEY_CALDAV_PERSONAL]->getValueType());
		$this->assertSame('1', $entries[ConfigLexicon::KEY_CALDAV_PERSONAL]->getDefault(Preset::NONE));

		// E-mails keep quoting what people wrote until an admin turns it off.
		$this->assertSame(ValueType::BOOL, $entries[ConfigLexicon::KEY_MAIL_QUOTE_TEXT]->getValueType());
		$this->assertSame('1', $entries[ConfigLexicon::KEY_MAIL_QUOTE_TEXT]->getDefault(Preset::NONE));

		// Leave shows in the status until an admin turns it off; sick shows as sick until the person chooses otherwise.
		$this->assertSame(ValueType::BOOL, $entries[ConfigLexicon::KEY_PRESENCE_SYNC]->getValueType());
		$this->assertSame('1', $entries[ConfigLexicon::KEY_PRESENCE_SYNC]->getDefault(Preset::NONE));
		$sickAsOutOfOffice = $this->entriesByKey($this->lexicon->getUserConfigs())[ConfigLexicon::KEY_SICK_AS_OUT_OF_OFFICE];
		$this->assertSame(ValueType::BOOL, $sickAsOutOfOffice->getValueType());
		$this->assertSame('0', $sickAsOutOfOffice->getDefault(Preset::NONE));

		// Nothing is deleted until somebody chooses a retention period.
		foreach ([ConfigLexicon::KEY_LEAVE_RETENTION, ConfigLexicon::KEY_FORMER_EMPLOYEE_RETENTION] as $key) {
			$this->assertSame(ValueType::INT, $entries[$key]->getValueType());
			$this->assertSame('0', $entries[$key]->getDefault(Preset::NONE));
		}
	}
}
