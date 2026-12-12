<?php

declare(strict_types=1);

namespace SfDupeScan\Export;

use NoDiscard;
use RuntimeException;
use SfDupeScan\Domain\ScanResult;

/**
 * Streams scan findings to CSV via fputcsv() without building huge strings in memory.
 * Neutralizes spreadsheet formula injection on cell values.
 */
final readonly class CsvReportExporter
{
    /**
     * Stream duplicate pairs (and optionally quality issues) directly to a writable stream handle.
     *
     * @param resource $stream
     */
    public function writeToStream(ScanResult $result, $stream, string $section = 'all'): void
    {
        if (!is_resource($stream)) {
            throw new RuntimeException('Expected a valid writable stream resource.');
        }

        // Write UTF-8 BOM for clean Excel opening
        fwrite($stream, "\xEF\xBB\xBF");

        if ($section === 'quality') {
            $this->writeQualityIssues($result, $stream);

            return;
        }

        if ($section === 'pairs') {
            $this->writeDuplicatePairs($result, $stream);

            return;
        }

        // Combined report format with FindingType discriminator column
        fputcsv($stream, [
            'FindingType',
            'SeverityOrConfidence',
            'Score',
            'ClusterId',
            'LeftRow',
            'LeftId',
            'LeftSummary',
            'RightRow',
            'RightId',
            'RightSummary',
            'FieldOrBlockingKeys',
            'Details',
        ], ',', '"', '');

        $rowToCluster = [];
        foreach ($result->clusters as $cluster) {
            foreach ($cluster->records as $record) {
                $rowToCluster[$record->rowNumber] = $cluster->clusterId;
            }
        }

        foreach ($result->pairs as $pair) {
            $breakdownSummary = implode(' | ', array_map(
                static fn ($b): string => sprintf(
                    '%s: %s%.1f (%s)',
                    $b->label,
                    $b->points >= 0 ? '+' : '',
                    $b->points,
                    $b->reason,
                ),
                $pair->breakdown,
            ));

            fputcsv($stream, array_map(self::neutralizeCell(...), [
                'DUPLICATE_PAIR',
                strtoupper($pair->confidence->value),
                number_format($pair->score, 2, '.', ''),
                (string) ($rowToCluster[$pair->left->rowNumber] ?? ''),
                (string) $pair->left->rowNumber,
                $pair->left->rawId,
                $pair->left->displayLabel(),
                (string) $pair->right->rowNumber,
                $pair->right->rawId,
                $pair->right->displayLabel(),
                implode('; ', $pair->matchedBlockingKeys),
                $breakdownSummary,
            ]), ',', '"', '');
        }

        foreach ($result->qualityIssues as $issue) {
            fputcsv($stream, array_map(self::neutralizeCell(...), [
                'QUALITY_ISSUE',
                strtoupper($issue->severity->value),
                '',
                '',
                (string) $issue->rowNumber,
                $issue->recordId,
                $issue->code->label(),
                '',
                '',
                '',
                $issue->field,
                $issue->message,
            ]), ',', '"', '');
        }
    }

    public function writeToFile(ScanResult $result, string $filePath, string $section = 'all'): void
    {
        $handle = fopen($filePath, 'wb');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Unable to open export file for writing: %s', $filePath));
        }

        try {
            $this->writeToStream($result, $handle, $section);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Stream a previously JSON-decoded ScanResult array to CSV (used for safe cached web downloads
     * without PHP object unserialization).
     *
     * @param array<string, mixed> $resultArray
     * @param resource             $stream
     */
    public function writeArrayToStream(array $resultArray, $stream, string $section = 'all'): void
    {
        if (!is_resource($stream)) {
            throw new RuntimeException('Expected a valid writable stream resource.');
        }

        fwrite($stream, "\xEF\xBB\xBF");

        /** @var list<array<string, mixed>> $pairs */
        $pairs = is_array($resultArray['pairs'] ?? null) ? $resultArray['pairs'] : [];
        /** @var list<array<string, mixed>> $clusters */
        $clusters = is_array($resultArray['clusters'] ?? null) ? $resultArray['clusters'] : [];
        /** @var list<array<string, mixed>> $issues */
        $issues = is_array($resultArray['quality_issues'] ?? null) ? $resultArray['quality_issues'] : [];

        if ($section === 'quality') {
            fputcsv($stream, ['RowNumber', 'RecordId', 'Severity', 'IssueCode', 'Field', 'Value', 'Message'], ',', '"', '');
            foreach ($issues as $issue) {
                fputcsv($stream, array_map(self::neutralizeCell(...), [
                    (string) ($issue['row_number'] ?? ''),
                    (string) ($issue['record_id'] ?? ''),
                    strtoupper((string) ($issue['severity'] ?? '')),
                    (string) ($issue['code'] ?? ''),
                    (string) ($issue['field'] ?? ''),
                    (string) ($issue['value'] ?? ''),
                    (string) ($issue['message'] ?? ''),
                ]), ',', '"', '');
            }

            return;
        }

        if ($section === 'pairs') {
            fputcsv($stream, [
                'Confidence', 'Score', 'LeftRow', 'LeftId', 'LeftName', 'LeftCompany', 'LeftEmail',
                'RightRow', 'RightId', 'RightName', 'RightCompany', 'RightEmail', 'BlockingKeys', 'ScoreBreakdown',
            ], ',', '"', '');

            foreach ($pairs as $pair) {
                $left = is_array($pair['left'] ?? null) ? $pair['left'] : [];
                $right = is_array($pair['right'] ?? null) ? $pair['right'] : [];
                $keys = is_array($pair['matched_blocking_keys'] ?? null) ? $pair['matched_blocking_keys'] : [];
                $breakdown = is_array($pair['breakdown'] ?? null) ? $pair['breakdown'] : [];
                $breakdownText = implode(' | ', array_map(static function (array $b): string {
                    $pts = (float) ($b['points'] ?? 0);

                    return sprintf('%s (%s%.1f)', (string) ($b['label'] ?? ''), $pts >= 0 ? '+' : '', $pts);
                }, $breakdown));

                fputcsv($stream, array_map(self::neutralizeCell(...), [
                    (string) ($pair['confidence_label'] ?? ''),
                    number_format((float) ($pair['score'] ?? 0), 2, '.', ''),
                    (string) ($left['row_number'] ?? ''),
                    (string) ($left['id'] ?? ''),
                    (string) ($left['full_name'] ?? ''),
                    (string) ($left['company'] ?? ''),
                    (string) ($left['email'] ?? ''),
                    (string) ($right['row_number'] ?? ''),
                    (string) ($right['id'] ?? ''),
                    (string) ($right['full_name'] ?? ''),
                    (string) ($right['company'] ?? ''),
                    (string) ($right['email'] ?? ''),
                    implode('; ', array_map(static fn (mixed $k): string => (string) $k, $keys)),
                    $breakdownText,
                ]), ',', '"', '');
            }

            return;
        }

        fputcsv($stream, [
            'FindingType', 'SeverityOrConfidence', 'Score', 'ClusterId',
            'LeftRow', 'LeftId', 'LeftSummary', 'RightRow', 'RightId', 'RightSummary',
            'FieldOrBlockingKeys', 'Details',
        ], ',', '"', '');

        $rowToCluster = [];
        foreach ($clusters as $cluster) {
            $cid = (string) ($cluster['cluster_id'] ?? '');
            $records = is_array($cluster['records'] ?? null) ? $cluster['records'] : [];
            foreach ($records as $rec) {
                if (is_array($rec) && isset($rec['row_number'])) {
                    $rowToCluster[(int) $rec['row_number']] = $cid;
                }
            }
        }

        foreach ($pairs as $pair) {
            $left = is_array($pair['left'] ?? null) ? $pair['left'] : [];
            $right = is_array($pair['right'] ?? null) ? $pair['right'] : [];
            $keys = is_array($pair['matched_blocking_keys'] ?? null) ? $pair['matched_blocking_keys'] : [];
            $breakdown = is_array($pair['breakdown'] ?? null) ? $pair['breakdown'] : [];
            $details = implode(' | ', array_map(static function (array $b): string {
                $pts = (float) ($b['points'] ?? 0);

                return sprintf('%s: %s%.1f (%s)', (string) ($b['label'] ?? ''), $pts >= 0 ? '+' : '', $pts, (string) ($b['reason'] ?? ''));
            }, $breakdown));
            $leftRow = (int) ($left['row_number'] ?? 0);

            fputcsv($stream, array_map(self::neutralizeCell(...), [
                'DUPLICATE_PAIR',
                strtoupper((string) ($pair['confidence'] ?? '')),
                number_format((float) ($pair['score'] ?? 0), 2, '.', ''),
                $rowToCluster[$leftRow] ?? '',
                (string) $leftRow,
                (string) ($left['id'] ?? ''),
                (string) ($left['display_label'] ?? ''),
                (string) ($right['row_number'] ?? ''),
                (string) ($right['id'] ?? ''),
                (string) ($right['display_label'] ?? ''),
                implode('; ', array_map(static fn (mixed $k): string => (string) $k, $keys)),
                $details,
            ]), ',', '"', '');
        }

        foreach ($issues as $issue) {
            fputcsv($stream, array_map(self::neutralizeCell(...), [
                'QUALITY_ISSUE',
                strtoupper((string) ($issue['severity'] ?? '')),
                '',
                '',
                (string) ($issue['row_number'] ?? ''),
                (string) ($issue['record_id'] ?? ''),
                (string) ($issue['code_label'] ?? ''),
                '',
                '',
                '',
                (string) ($issue['field'] ?? ''),
                (string) ($issue['message'] ?? ''),
            ]), ',', '"', '');
        }
    }

    /**
     * @param resource $stream
     */
    private function writeDuplicatePairs(ScanResult $result, $stream): void
    {
        fputcsv($stream, [
            'Confidence',
            'Score',
            'LeftRow',
            'LeftId',
            'LeftName',
            'LeftCompany',
            'LeftEmail',
            'RightRow',
            'RightId',
            'RightName',
            'RightCompany',
            'RightEmail',
            'BlockingKeys',
            'ScoreBreakdown',
        ], ',', '"', '');

        foreach ($result->pairs as $pair) {
            $breakdownText = implode(' | ', array_map(
                static fn ($b): string => sprintf('%s (%s%.1f)', $b->label, $b->points >= 0 ? '+' : '', $b->points),
                $pair->breakdown,
            ));

            fputcsv($stream, array_map(self::neutralizeCell(...), [
                $pair->confidence->label(),
                number_format($pair->score, 2, '.', ''),
                (string) $pair->left->rowNumber,
                $pair->left->rawId,
                $pair->left->rawFullName,
                $pair->left->rawCompany,
                $pair->left->rawEmail,
                (string) $pair->right->rowNumber,
                $pair->right->rawId,
                $pair->right->rawFullName,
                $pair->right->rawCompany,
                $pair->right->rawEmail,
                implode('; ', $pair->matchedBlockingKeys),
                $breakdownText,
            ]), ',', '"', '');
        }
    }

    /**
     * @param resource $stream
     */
    private function writeQualityIssues(ScanResult $result, $stream): void
    {
        fputcsv($stream, [
            'RowNumber',
            'RecordId',
            'Severity',
            'IssueCode',
            'Field',
            'Value',
            'Message',
        ], ',', '"', '');

        foreach ($result->qualityIssues as $issue) {
            fputcsv($stream, array_map(self::neutralizeCell(...), [
                (string) $issue->rowNumber,
                $issue->recordId,
                $issue->severity->label(),
                $issue->code->value,
                $issue->field,
                $issue->value,
                $issue->message,
            ]), ',', '"', '');
        }
    }

    /**
     * Prevent Excel/Sheets/Calc CSV formula injection when exporting untrusted CSV values.
     * Neutralizes direct formula triggers (=, +, -, @, |), leading control characters (\t, \r, \n),
     * and leading ASCII/Unicode whitespace followed by a formula trigger.
     */
    #[NoDiscard]
    public static function neutralizeCell(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (
            in_array($value[0], ['=', '+', '-', '@', '|', "\t", "\r", "\n"], true)
            || preg_match('/^[\x00-\x20]*[=+\-@|]/', $value) === 1
            || preg_match('/^\s*[=+\-@|]/u', $value) === 1
        ) {
            return "'" . $value;
        }

        return $value;
    }
}
