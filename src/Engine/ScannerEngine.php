<?php

declare(strict_types=1);

namespace SfDupeScan\Engine;

use NoDiscard;
use SfDupeScan\Config\ColumnMapping;
use SfDupeScan\Config\ScanConfig;
use SfDupeScan\Csv\ColumnDetector;
use SfDupeScan\Csv\CsvRow;
use SfDupeScan\Csv\CsvStreamReader;
use SfDupeScan\Domain\Address;
use SfDupeScan\Domain\ConfidenceLevel;
use SfDupeScan\Domain\DuplicatePair;
use SfDupeScan\Domain\FieldRole;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Domain\IssueSeverity;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Domain\ScanResult;
use SfDupeScan\Domain\ScanStats;
use SfDupeScan\Normalization\SalesforceIdHelper;
use SfDupeScan\Normalization\ValueNormalizer;

/**
 * Streaming Salesforce CSV duplicate & data-quality scanning orchestrator.
 * Streams rows lazily via CsvStreamReader, indexes records using blocking keys
 * to avoid O(N^2) comparisons, evaluates standard + custom scoring rules,
 * flags data quality anomalies, and groups duplicate pairs into clusters.
 */
final readonly class ScannerEngine
{
    public function __construct(
        private CsvStreamReader $csvReader = new CsvStreamReader(),
        private ColumnDetector $columnDetector = new ColumnDetector(),
        private ValueNormalizer $normalizer = new ValueNormalizer(),
        private BlockingKeyGenerator $blockingGenerator = new BlockingKeyGenerator(),
        private DuplicateScorer $duplicateScorer = new DuplicateScorer(),
        private ClusterBuilder $clusterBuilder = new ClusterBuilder(),
        private DataQualityAnalyzer $qualityAnalyzer = new DataQualityAnalyzer(),
    ) {
    }

    #[NoDiscard]
    public function scanFile(
        string $filePath,
        ScanConfig $config = new ScanConfig(),
        ?string $sourceName = null,
    ): ScanResult {
        $startTime = hrtime(true);

        // 1. Lightweight header & sample inspection (reads at most 10 rows)
        $inspection = $this->csvReader->inspect($filePath, 10);
        $headers = $inspection['headers'];

        $objectType = $config->objectType === SalesforceObjectType::Auto
            ? $this->columnDetector->detectObjectType($headers, $inspection['sample_rows'])
            : $config->objectType;

        $resolvedMapping = $this->columnDetector->detectMapping($headers, $objectType, $config->columnMapping);

        // 2. Single-pass streaming ingestion: normalize, run per-row quality checks, build blocking index
        $this->qualityAnalyzer->reset();

        /** @var list<IndexedRecord> $records */
        $records = [];
        /** @var array<string, list<int>> $blocks */
        $blocks = [];
        $qualityIssues = [];
        $streamedHeaders = [];

        foreach ($this->csvReader->stream($filePath, $streamedHeaders) as $csvRow) {
            $indexed = $this->indexRow($csvRow, $resolvedMapping, $config);
            $idx = count($records);
            $records[] = $indexed;

            foreach ($indexed->blockingKeys as $key) {
                $blocks[$key][] = $idx;
            }

            foreach ($this->qualityAnalyzer->analyzeRecord($csvRow, $indexed, $resolvedMapping, $objectType) as $issue) {
                $qualityIssues[] = $issue;
            }
        }

        // 3. Generate unique candidate pairs from blocking buckets (avoiding O(N^2))
        /** @var array<string, list<string>> $candidatePairsMap "i:j" => list<blockingKey> */
        $candidatePairsMap = [];
        $skippedSuperBlocks = 0;

        foreach ($blocks as $blockKey => $bucket) {
            $bucketSize = count($bucket);
            if ($bucketSize < 2) {
                continue;
            }
            // Guard against super-blocks degrading to O(N^2), except exact Salesforce ID / exact email blocks
            $isExactBlock = str_starts_with($blockKey, 'sfid15:')
                || str_starts_with($blockKey, 'email:')
                || str_starts_with($blockKey, 'cf_exact:');
            if (!$isExactBlock && $bucketSize > $config->maxBlockSize) {
                $skippedSuperBlocks++;
                continue;
            }

            for ($a = 0; $a < $bucketSize - 1; $a++) {
                $leftIdx = $bucket[$a];
                for ($b = $a + 1; $b < $bucketSize; $b++) {
                    $rightIdx = $bucket[$b];
                    $pairId = $leftIdx < $rightIdx
                        ? $leftIdx . ':' . $rightIdx
                        : $rightIdx . ':' . $leftIdx;
                    $candidatePairsMap[$pairId][] = $blockKey;
                }
            }
        }

        // 4. Score unique candidate pairs
        /** @var list<DuplicatePair> $flaggedPairs */
        $flaggedPairs = [];
        $highCount = 0;
        $mediumCount = 0;
        $lowCount = 0;

        foreach ($candidatePairsMap as $pairId => $matchedKeys) {
            [$leftStr, $rightStr] = explode(':', $pairId, 2);
            $leftRecord = $records[(int) $leftStr];
            $rightRecord = $records[(int) $rightStr];

            $pair = $this->duplicateScorer->score(
                left: $leftRecord,
                right: $rightRecord,
                config: $config,
                objectType: $objectType,
                matchedBlockingKeys: array_values(array_unique($matchedKeys)),
            );

            if ($pair->confidence === ConfidenceLevel::None) {
                continue;
            }

            $flaggedPairs[] = $pair;
            match ($pair->confidence) {
                ConfidenceLevel::High => $highCount++,
                ConfidenceLevel::Medium => $mediumCount++,
                ConfidenceLevel::Low => $lowCount++,
            };
        }

        // Sort flagged pairs by score descending, then row number ascending
        usort($flaggedPairs, static function (DuplicatePair $a, DuplicatePair $b): int {
            $cmp = $b->score <=> $a->score;
            if ($cmp !== 0) {
                return $cmp;
            }

            return $a->left->rowNumber <=> $b->left->rowNumber;
        });

        // 5. Build duplicate clusters
        $clusters = $this->clusterBuilder->build($flaggedPairs);

        // 6. Compute statistics
        $totalRows = count($records);
        $totalPossiblePairs = $totalRows > 1 ? intdiv($totalRows * ($totalRows - 1), 2) : 0;

        $errorCount = 0;
        $warningCount = 0;
        $infoCount = 0;
        foreach ($qualityIssues as $issue) {
            match ($issue->severity) {
                IssueSeverity::Error => $errorCount++,
                IssueSeverity::Warning => $warningCount++,
                IssueSeverity::Info => $infoCount++,
            };
        }

        $durationMs = (hrtime(true) - $startTime) / 1_000_000.0;

        $stats = new ScanStats(
            totalRows: $totalRows,
            totalPossiblePairs: $totalPossiblePairs,
            candidatePairsEvaluated: count($candidatePairsMap),
            skippedSuperBlocks: $skippedSuperBlocks,
            flaggedPairs: count($flaggedPairs),
            highConfidencePairs: $highCount,
            mediumConfidencePairs: $mediumCount,
            lowConfidencePairs: $lowCount,
            clusterCount: count($clusters),
            qualityIssueCount: count($qualityIssues),
            errorIssueCount: $errorCount,
            warningIssueCount: $warningCount,
            infoIssueCount: $infoCount,
            durationMs: $durationMs,
            peakMemoryBytes: memory_get_peak_usage(true),
        );

        return new ScanResult(
            sourceName: $sourceName ?? basename($filePath),
            detectedObjectType: $objectType,
            headers: $headers,
            resolvedMapping: $resolvedMapping,
            config: $config,
            pairs: $flaggedPairs,
            clusters: $clusters,
            qualityIssues: $qualityIssues,
            stats: $stats,
        );
    }

    private function indexRow(CsvRow $row, ColumnMapping $mapping, ScanConfig $config): IndexedRecord
    {
        $getRole = static function (FieldRole $role) use ($row, $mapping): string {
            $header = $mapping->headerFor($role);

            return $header !== null ? $row->get($header) : '';
        };

        $rawId = trim($getRole(FieldRole::Id));
        $canonicalId18 = $rawId !== '' ? SalesforceIdHelper::toCanonical18($rawId) : null;

        $rawFirst = $this->normalizer->normalizeWhitespace($getRole(FieldRole::FirstName));
        $rawLast = $this->normalizer->normalizeWhitespace($getRole(FieldRole::LastName));
        $rawFull = $this->normalizer->normalizeWhitespace($getRole(FieldRole::FullName));

        if ($rawFull === '' && ($rawFirst !== '' || $rawLast !== '')) {
            $rawFull = trim($rawFirst . ' ' . $rawLast);
        } elseif ($rawFull !== '' && $rawLast === '' && str_contains($rawFull, ' ')) {
            $nameParts = explode(' ', $rawFull);
            $rawLast = array_last($nameParts);
            $rawFirst = $rawFirst !== '' ? $rawFirst : array_first($nameParts);
        }

        $normalizedFullName = $this->normalizer->normalizeName($rawFull);
        $normalizedFirstName = $this->normalizer->normalizeName($rawFirst);
        $normalizedLastName = $this->normalizer->normalizeName($rawLast);

        $rawCompany = $this->normalizer->normalizeWhitespace($getRole(FieldRole::Company));
        $normalizedCompany = $this->normalizer->normalizeCompany($rawCompany);

        $rawEmail = trim($getRole(FieldRole::Email));
        $normalizedEmail = $this->normalizer->normalizeEmail($rawEmail, $config->stripEmailPlusTag);

        $rawWebsite = trim($getRole(FieldRole::Website));
        $websiteDomain = $this->normalizer->extractDomain($rawWebsite);

        $rawPhone = $this->normalizer->normalizeWhitespace($getRole(FieldRole::Phone));
        $normalizedPhone = $this->normalizer->normalizePhone($rawPhone);

        $rawMobile = $this->normalizer->normalizeWhitespace($getRole(FieldRole::MobilePhone));
        $normalizedMobile = $this->normalizer->normalizePhone($rawMobile);

        $rawAddress = new Address(
            street: $this->normalizer->normalizeWhitespace($getRole(FieldRole::Street)),
            city: $this->normalizer->normalizeWhitespace($getRole(FieldRole::City)),
            state: $this->normalizer->normalizeWhitespace($getRole(FieldRole::State)),
            postalCode: $this->normalizer->normalizeWhitespace($getRole(FieldRole::PostalCode)),
            country: $this->normalizer->normalizeWhitespace($getRole(FieldRole::Country)),
        );
        $normalizedAddress = $this->normalizer->normalizeAddress($rawAddress);

        // Extract custom field values referenced by configured rules
        $customFields = [];
        foreach ($config->customRules as $rule) {
            $customFields[$rule->field] = $row->get($rule->field);
        }

        // Preserve concise display fields for side-by-side comparison modal (up to 18 columns)
        $displayFields = [];
        $nonEmptyCount = 0;
        foreach ($row->values as $header => $val) {
            $trimmed = trim($val);
            if ($trimmed !== '') {
                $nonEmptyCount++;
            }
            if (count($displayFields) < 18) {
                $displayFields[$header] = $trimmed;
            }
        }

        $blockingKeys = $this->blockingGenerator->generate(
            canonicalId18: $canonicalId18,
            normalizedFullName: $normalizedFullName,
            normalizedLastName: $normalizedLastName,
            normalizedCompany: $normalizedCompany,
            normalizedEmail: $normalizedEmail,
            websiteDomain: $websiteDomain,
            normalizedPhone: $normalizedPhone,
            normalizedMobilePhone: $normalizedMobile,
            normalizedAddress: $normalizedAddress,
            customFields: $customFields,
            customRules: $config->customRules,
        );

        return new IndexedRecord(
            rowNumber: $row->rowNumber,
            rawId: $rawId,
            canonicalId18: $canonicalId18,
            rawFullName: $rawFull,
            normalizedFullName: $normalizedFullName,
            normalizedFirstName: $normalizedFirstName,
            normalizedLastName: $normalizedLastName,
            rawCompany: $rawCompany,
            normalizedCompany: $normalizedCompany,
            rawEmail: $rawEmail,
            normalizedEmail: $normalizedEmail,
            rawWebsite: $rawWebsite,
            websiteDomain: $websiteDomain,
            rawPhone: $rawPhone,
            normalizedPhone: $normalizedPhone,
            rawMobilePhone: $rawMobile,
            normalizedMobilePhone: $normalizedMobile,
            rawAddress: $rawAddress,
            normalizedAddress: $normalizedAddress,
            customFields: $customFields,
            displayFields: $displayFields,
            blockingKeys: $blockingKeys,
            nonEmptyFieldCount: $nonEmptyCount,
        );
    }
}
