<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Config\ProfileRepository;
use SfDupeScan\Config\ScanConfig;
use SfDupeScan\Domain\ConfidenceLevel;
use SfDupeScan\Domain\IssueCode;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Engine\ScannerEngine;
use SfDupeScan\Export\CsvReportExporter;
use SfDupeScan\Export\JsonReportExporter;

final class ScannerEngineIntegrationTest extends TestCase
{
    public function testScansLeadsFixtureWithBomMultilineQuotesCustomRulesAndQualityIssues(): void
    {
        $root = dirname(__DIR__);
        $profiles = new ProfileRepository($root . '/profiles');
        $config = $profiles->loadBySlug('default-leads');

        $result = (new ScannerEngine())->scanFile($root . '/fixtures/leads_sample.csv', $config);

        self::assertSame(SalesforceObjectType::Lead, $result->detectedObjectType);
        self::assertSame(12, $result->stats->totalRows);
        self::assertGreaterThanOrEqual(4, $result->stats->flaggedPairs);
        self::assertGreaterThanOrEqual(2, $result->stats->clusterCount);

        // Sarah Chen rows (2, 3, 4) should form a 3-record cluster
        $threeNodeClusters = array_filter($result->clusters, static fn ($c): bool => count($c->records) === 3);
        self::assertNotEmpty($threeNodeClusters);

        // Verify key data quality issues were flagged
        $issueCodes = array_map(static fn ($i): IssueCode => $i->code, $result->qualityIssues);
        self::assertContains(IssueCode::DuplicateSalesforceId, $issueCodes);
        self::assertContains(IssueCode::InvalidSalesforceId, $issueCodes);
        self::assertContains(IssueCode::StaleSalesforceId, $issueCodes);
        self::assertContains(IssueCode::MismatchedIdPrefix, $issueCodes);
        self::assertContains(IssueCode::MissingRequiredField, $issueCodes);
        self::assertContains(IssueCode::MalformedEmail, $issueCodes);
        self::assertContains(IssueCode::MalformedPhone, $issueCodes);
        self::assertContains(IssueCode::InvalidWebsiteUrl, $issueCodes);
        self::assertContains(IssueCode::WhitespaceAnomaly, $issueCodes);

        // Verify streaming CSV & JSON export
        $mem = fopen('php://memory', 'w+b');
        self::assertNotFalse($mem);
        (new CsvReportExporter())->writeToStream($result, $mem, 'all');
        rewind($mem);
        $csvOut = stream_get_contents($mem);
        fclose($mem);

        self::assertIsString($csvOut);
        self::assertStringContainsString('DUPLICATE_PAIR', $csvOut);
        self::assertStringContainsString('QUALITY_ISSUE', $csvOut);

        $jsonOut = (new JsonReportExporter())->encode($result, false);
        $decoded = json_decode($jsonOut, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(12, $decoded['result']['stats']['total_rows']);
    }

    public function testScansAccountsFixtureWithCompanySuffixesAndNumericProximity(): void
    {
        $root = dirname(__DIR__);
        $profiles = new ProfileRepository($root . '/profiles');
        $config = $profiles->loadBySlug('accounts-b2b');

        $result = (new ScannerEngine())->scanFile($root . '/fixtures/accounts_sample.csv', $config);

        self::assertSame(SalesforceObjectType::Account, $result->detectedObjectType);
        self::assertSame(7, $result->stats->totalRows);
        self::assertGreaterThanOrEqual(2, $result->stats->highConfidencePairs);

        // Globex pair should include Annual_ARR__c numeric proximity custom rule
        $globexPair = $result->pairs[0];
        self::assertSame(ConfidenceLevel::High, $globexPair->confidence);
        $criteria = array_map(static fn ($b): string => $b->criterion, $globexPair->breakdown);
        self::assertContains('custom:Annual_ARR__c', $criteria);
    }

    public function testBlockingAvoidsQuadraticBlowupOnLargerDataset(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'sfdupe_scale_');
        self::assertNotFalse($tmpFile);

        $handle = fopen($tmpFile, 'wb');
        self::assertNotFalse($handle);
        fputcsv($handle, ['Id', 'FirstName', 'LastName', 'Company', 'Email', 'Phone', 'PostalCode'], ',', '"', '');

        // Generate 300 realistically varied records + 1 intentional duplicate (301 rows => 45,150 possible pairs)
        $firsts = ['Alice', 'Brian', 'Clara', 'Derek', 'Elena', 'Frank', 'Grace', 'Henry', 'Iris', 'Jacob', 'Kira', 'Liam', 'Maya', 'Noah', 'Olga', 'Paul', 'Quinn', 'Rosa', 'Sam', 'Tara', 'Uma', 'Victor', 'Wendy', 'Xavier', 'Yara', 'Zane'];
        $lasts = ['Adams', 'Baker', 'Clark', 'Diaz', 'Evans', 'Foster', 'Grant', 'Hayes', 'Irwin', 'Jones', 'Klein', 'Lopez', 'Moore', 'Nolan', 'Ortiz', 'Price', 'Reed', 'Shaw', 'Tate', 'Vega', 'Walsh', 'Young'];
        $orgs = ['Apex', 'Beacon', 'Cobalt', 'Delta', 'Ember', 'Falcon', 'Granite', 'Harbor', 'Indigo', 'Juniper', 'Kestrel', 'Lumen', 'Matrix', 'Nimbus', 'Onyx', 'Pinnacle', 'Quartz', 'Redwood', 'Summit', 'Trident', 'Vector', 'Zenith'];

        for ($i = 1; $i <= 300; $i++) {
            $f = $firsts[$i % count($firsts)] . ($i % 9);
            $l = $lasts[(int) ($i / 3) % count($lasts)] . ($i % 7);
            $o = $orgs[(int) ($i * 7) % count($orgs)] . ' ' . base_convert((string) (100 + $i), 10, 36);
            $area = 200 + (($i * 37) % 780);
            $exch = 200 + (($i * 53) % 780);
            $sub = 1000 + (($i * 97) % 8999);
            fputcsv($handle, [
                sprintf('00Q5f00000%05d', $i),
                $f,
                $l,
                $o . ' Corp',
                sprintf('u%d@domain%d.example', $i, $i),
                sprintf('%03d%03d%04d', $area, $exch, $sub),
                sprintf('%05d', 10000 + ($i * 271) % 89000),
            ], ',', '"', '');
        }
        // Duplicate of row 10
        $dupArea = 200 + ((10 * 37) % 780);
        $dupExch = 200 + ((10 * 53) % 780);
        $dupSub = 1000 + ((10 * 97) % 8999);
        fputcsv($handle, [
            '00Q5f0000099901',
            $firsts[10 % count($firsts)] . '1',
            $lasts[(int) (10 / 3) % count($lasts)] . '3',
            $orgs[70 % count($orgs)] . ' ' . base_convert('110', 10, 36) . ' LLC',
            'u10+dup@domain10.example',
            sprintf('%03d-%03d-%04d', $dupArea, $dupExch, $dupSub),
            sprintf('%05d', 10000 + (10 * 271) % 89000),
        ], ',', '"', '');
        fclose($handle);

        try {
            $result = (new ScannerEngine())->scanFile($tmpFile, new ScanConfig());
            self::assertSame(301, $result->stats->totalRows);
            self::assertSame(45150, $result->stats->totalPossiblePairs);
            // Blocking should eliminate the vast majority of brute-force O(N^2) pairs
            self::assertGreaterThan(85.0, $result->stats->blockingReductionPercent());
            self::assertGreaterThanOrEqual(1, $result->stats->highConfidencePairs);
        } finally {
            @unlink($tmpFile);
        }
    }
}
