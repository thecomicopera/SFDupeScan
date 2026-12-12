<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Config\ConfidenceThresholds;
use SfDupeScan\Config\CustomFieldRule;
use SfDupeScan\Config\CustomMatchMode;
use SfDupeScan\Config\RuleEffect;
use SfDupeScan\Config\ScanConfig;
use SfDupeScan\Domain\Address;
use SfDupeScan\Domain\ConfidenceLevel;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Engine\DuplicateScorer;
use SfDupeScan\Normalization\ValueNormalizer;

final class DuplicateScorerTest extends TestCase
{
    public function testScoresHighConfidenceDuplicateAndAppliesCustomPenalty(): void
    {
        $norm = new ValueNormalizer();
        $scorer = new DuplicateScorer();

        $left = new IndexedRecord(
            rowNumber: 2,
            rawId: '00Q5f00000A1b2EEAR',
            canonicalId18: '00Q5f00000A1b2EEAR',
            rawFullName: 'Marcus Vance',
            normalizedFullName: 'marcus vance',
            normalizedFirstName: 'marcus',
            normalizedLastName: 'vance',
            rawCompany: 'Northstar Logistics Corp.',
            normalizedCompany: 'northstar logistics',
            rawEmail: 'm.vance@northstarlog.com',
            normalizedEmail: $norm->normalizeEmail('m.vance@northstarlog.com'),
            rawWebsite: 'https://northstarlog.com',
            websiteDomain: 'northstarlog.com',
            rawPhone: '(312) 555-0144',
            normalizedPhone: '3125550144',
            rawMobilePhone: '',
            normalizedMobilePhone: '',
            rawAddress: new Address('230 N Michigan Ave', 'Chicago', 'IL', '60601', 'USA'),
            normalizedAddress: new Address('230 north michigan avenue', 'chicago', 'il', '60601', 'usa'),
            customFields: ['Do_Not_Merge_Tag__c' => 'HOLD-REGIONAL'],
            displayFields: [],
            blockingKeys: ['email:m.vance@northstarlog.com'],
            nonEmptyFieldCount: 10,
        );

        $right = new IndexedRecord(
            rowNumber: 3,
            rawId: '00Q5f00000A1b2FEAR',
            canonicalId18: '00Q5f00000A1b2FEAR',
            rawFullName: 'Marcus Vance',
            normalizedFullName: 'marcus vance',
            normalizedFirstName: 'marcus',
            normalizedLastName: 'vance',
            rawCompany: 'Northstar Logistics Co.',
            normalizedCompany: 'northstar logistics',
            rawEmail: 'm.vance@northstarlog.com',
            normalizedEmail: $norm->normalizeEmail('m.vance@northstarlog.com'),
            rawWebsite: 'http://www.northstarlog.com',
            websiteDomain: 'northstarlog.com',
            rawPhone: '312-555-0144',
            normalizedPhone: '3125550144',
            rawMobilePhone: '',
            normalizedMobilePhone: '',
            rawAddress: new Address('230 North Michigan Avenue', 'Chicago', 'IL', '60601', 'USA'),
            normalizedAddress: new Address('230 north michigan avenue', 'chicago', 'il', '60601', 'usa'),
            customFields: ['Do_Not_Merge_Tag__c' => 'hold-regional'],
            displayFields: [],
            blockingKeys: ['email:m.vance@northstarlog.com'],
            nonEmptyFieldCount: 10,
        );

        $baseConfig = new ScanConfig(
            thresholds: new ConfidenceThresholds(high: 80.0, medium: 55.0, low: 35.0),
        );
        $basePair = $scorer->score($left, $right, $baseConfig, SalesforceObjectType::Lead);
        self::assertSame(100.0, $basePair->score);
        self::assertSame(ConfidenceLevel::High, $basePair->confidence);

        // Apply custom penalty rule (-35 points -> score drops from 100 to 65 => Medium)
        $penalizedConfig = new ScanConfig(
            thresholds: new ConfidenceThresholds(high: 80.0, medium: 55.0, low: 35.0),
            customRules: [
                new CustomFieldRule('Do_Not_Merge_Tag__c', CustomMatchMode::NormalizedExact, 35.0, RuleEffect::Penalize),
            ],
        );
        $penalizedPair = $scorer->score($left, $right, $penalizedConfig, SalesforceObjectType::Lead);
        self::assertSame(65.0, $penalizedPair->score);
        self::assertSame(ConfidenceLevel::Medium, $penalizedPair->confidence);
    }

    public function testHandlesSwappedNamesAndClampsScoreWithinZeroToHundred(): void
    {
        $scorer = new DuplicateScorer();
        $norm = new ValueNormalizer();

        $left = new IndexedRecord(
            rowNumber: 2,
            rawId: '0035f00000B2c3FAAR',
            canonicalId18: '0035f00000B2c3FAAR',
            rawFullName: 'Tomas Novak',
            normalizedFullName: 'tomas novak',
            normalizedFirstName: 'tomas',
            normalizedLastName: 'novak',
            rawCompany: 'Helios Energy',
            normalizedCompany: 'helios energy',
            rawEmail: 'tnovak@heliosenergy.eu',
            normalizedEmail: $norm->normalizeEmail('tnovak@heliosenergy.eu'),
            rawWebsite: '',
            websiteDomain: '',
            rawPhone: '+1 (713) 555-0158',
            normalizedPhone: '7135550158',
            rawMobilePhone: '',
            normalizedMobilePhone: '',
            rawAddress: new Address(),
            normalizedAddress: new Address(),
            customFields: ['CRM_Legacy_Key__c' => 'LEG-20411'],
            displayFields: [],
            blockingKeys: ['phone7:5550158'],
            nonEmptyFieldCount: 6,
        );

        $right = new IndexedRecord(
            rowNumber: 3,
            rawId: '0035f00000B2c3GAAR',
            canonicalId18: '0035f00000B2c3GAAR',
            rawFullName: 'Novak Tomas',
            normalizedFullName: 'novak tomas',
            normalizedFirstName: 'novak',
            normalizedLastName: 'tomas',
            rawCompany: 'Helios Energy',
            normalizedCompany: 'helios energy',
            rawEmail: 't.novak@heliosenergy.eu',
            normalizedEmail: $norm->normalizeEmail('t.novak@heliosenergy.eu'),
            rawWebsite: '',
            websiteDomain: '',
            rawPhone: '713-555-0158',
            normalizedPhone: '7135550158',
            rawMobilePhone: '',
            normalizedMobilePhone: '',
            rawAddress: new Address(),
            normalizedAddress: new Address(),
            customFields: ['CRM_Legacy_Key__c' => 'LEG-20411'],
            displayFields: [],
            blockingKeys: ['phone7:5550158'],
            nonEmptyFieldCount: 6,
        );

        $config = new ScanConfig(
            customRules: [
                new CustomFieldRule('CRM_Legacy_Key__c', CustomMatchMode::Exact, 40.0, RuleEffect::Boost),
            ],
        );

        $pair = $scorer->score($left, $right, $config, SalesforceObjectType::Contact);
        self::assertLessThanOrEqual(100.0, $pair->score);
        self::assertSame(ConfidenceLevel::High, $pair->confidence);
    }
}
