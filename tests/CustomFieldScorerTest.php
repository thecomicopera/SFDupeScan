<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Config\CustomFieldRule;
use SfDupeScan\Config\CustomMatchMode;
use SfDupeScan\Config\RuleEffect;
use SfDupeScan\Domain\Address;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Engine\CustomFieldScorer;

final class CustomFieldScorerTest extends TestCase
{
    private CustomFieldScorer $scorer;

    protected function setUp(): void
    {
        $this->scorer = new CustomFieldScorer();
    }

    /**
     * @param array<string, string> $customFields
     */
    private function makeRecord(int $row, array $customFields): IndexedRecord
    {
        return new IndexedRecord(
            rowNumber: $row,
            rawId: '',
            canonicalId18: null,
            rawFullName: '',
            normalizedFullName: '',
            normalizedFirstName: '',
            normalizedLastName: '',
            rawCompany: '',
            normalizedCompany: '',
            rawEmail: '',
            normalizedEmail: null,
            rawWebsite: '',
            websiteDomain: '',
            rawPhone: '',
            normalizedPhone: '',
            rawMobilePhone: '',
            normalizedMobilePhone: '',
            rawAddress: new Address(),
            normalizedAddress: new Address(),
            customFields: $customFields,
            displayFields: $customFields,
            blockingKeys: [],
            nonEmptyFieldCount: count($customFields),
        );
    }

    public function testExactAndNormalizedExactModes(): void
    {
        $left = $this->makeRecord(2, ['External_ID__c' => 'EXT-9001']);
        $right = $this->makeRecord(3, ['External_ID__c' => 'ext-9001']);

        $exactRule = new CustomFieldRule('External_ID__c', CustomMatchMode::Exact, 25.0);
        self::assertNull($this->scorer->evaluate($exactRule, $left, $right));

        $normRule = new CustomFieldRule('External_ID__c', CustomMatchMode::NormalizedExact, 25.0);
        $item = $this->scorer->evaluate($normRule, $left, $right);
        self::assertNotNull($item);
        self::assertSame(25.0, $item->points);
        self::assertTrue($item->isCustom);
        self::assertFalse($item->isPenalty);
    }

    public function testFuzzyContainsNumericProximityAndPenaltyEffect(): void
    {
        $left = $this->makeRecord(2, [
            'Product_Line__c' => 'Enterprise Cloud Platform',
            'Annual_ARR__c' => '$125,000',
            'Segment_Note__c' => 'Strategic Enterprise Account',
            'Do_Not_Merge_Tag__c' => 'HOLD-REGIONAL',
        ]);
        $right = $this->makeRecord(3, [
            'Product_Line__c' => 'Enterprise Cloud Platfrm',
            'Annual_ARR__c' => '$127,500',
            'Segment_Note__c' => 'Enterprise Account',
            'Do_Not_Merge_Tag__c' => 'hold-regional',
        ]);

        // Fuzzy
        $fuzzyRule = new CustomFieldRule('Product_Line__c', CustomMatchMode::Fuzzy, 15.0, fuzzyThreshold: 0.80);
        $fuzzy = $this->scorer->evaluate($fuzzyRule, $left, $right);
        self::assertNotNull($fuzzy);
        self::assertGreaterThan(12.0, $fuzzy->points);

        // Numeric proximity (diff 2500 <= tolerance 5000)
        $numRule = new CustomFieldRule('Annual_ARR__c', CustomMatchMode::NumericProximity, 10.0, numericTolerance: 5000.0);
        $num = $this->scorer->evaluate($numRule, $left, $right);
        self::assertNotNull($num);
        self::assertEqualsWithDelta(7.5, $num->points, 0.01);

        // Numeric out of range (tolerance 1000)
        $strictNum = new CustomFieldRule('Annual_ARR__c', CustomMatchMode::NumericProximity, 10.0, numericTolerance: 1000.0);
        self::assertNull($this->scorer->evaluate($strictNum, $left, $right));

        // Contains
        $containsRule = new CustomFieldRule('Segment_Note__c', CustomMatchMode::Contains, 10.0);
        $contains = $this->scorer->evaluate($containsRule, $left, $right);
        self::assertNotNull($contains);
        self::assertGreaterThan(6.0, $contains->points);

        // Penalize effect
        $penaltyRule = new CustomFieldRule('Do_Not_Merge_Tag__c', CustomMatchMode::NormalizedExact, 30.0, RuleEffect::Penalize);
        $penalty = $this->scorer->evaluate($penaltyRule, $left, $right);
        self::assertNotNull($penalty);
        self::assertSame(-30.0, $penalty->points);
        self::assertTrue($penalty->isPenalty);
    }
}
