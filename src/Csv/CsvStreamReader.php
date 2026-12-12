<?php

declare(strict_types=1);

namespace SfDupeScan\Csv;

use Generator;
use NoDiscard;
use RuntimeException;

/**
 * Memory-safe streaming CSV reader built on fgetcsv().
 * Properly strips UTF-8 BOMs, handles RFC 4180 quoted multiline fields,
 * and avoids PHP 8.4/8.5 escape parameter deprecation warnings.
 */
final readonly class CsvStreamReader
{
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    public function __construct(
        private string $delimiter = ',',
        private string $enclosure = '"',
    ) {
    }

    /**
     * Read only the header row (and optional sample rows) without loading the full file.
     *
     * @return array{headers: list<string>, sample_rows: list<array<string, string>>}
     */
    #[NoDiscard]
    public function inspect(string $filePath, int $sampleLimit = 5): array
    {
        $handle = $this->openHandle($filePath);
        try {
            $headers = $this->readHeaders($handle);
            $samples = [];

            while (count($samples) < $sampleLimit && ($rawRow = $this->readRawRow($handle)) !== null) {
                if ($this->isBlankRow($rawRow)) {
                    continue;
                }
                $samples[] = $this->combineRow($headers, $rawRow);
            }

            return [
                'headers' => $headers,
                'sample_rows' => $samples,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Stream headers + rows lazily via a Generator so large files are never buffered in full.
     *
     * @param list<string> $headersOut
     * @param-out list<string> $headersOut
     * @return Generator<int, CsvRow, void, void>
     */
    public function stream(string $filePath, array &$headersOut = []): Generator
    {
        $handle = $this->openHandle($filePath);
        try {
            $headers = $this->readHeaders($handle);
            $headersOut = $headers;

            $rowNumber = 1; // Header is row 1; first data row is row 2
            while (($rawRow = $this->readRawRow($handle)) !== null) {
                $rowNumber++;
                if ($this->isBlankRow($rawRow)) {
                    continue;
                }

                yield new CsvRow(
                    rowNumber: $rowNumber,
                    values: $this->combineRow($headers, $rawRow),
                );
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return resource
     */
    private function openHandle(string $filePath)
    {
        if (!is_file($filePath)) {
            throw new RuntimeException(sprintf('CSV file does not exist: %s', $filePath));
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Failed to open CSV file: %s', $filePath));
        }

        return $handle;
    }

    /**
     * @param resource $handle
     * @return list<string>
     */
    private function readHeaders($handle): array
    {
        $rawHeaders = $this->readRawRow($handle);
        if ($rawHeaders === null || $rawHeaders === []) {
            throw new RuntimeException('CSV file is empty or missing a header row.');
        }

        // Strip UTF-8 BOM from first header cell if present
        $rawHeaders[0] = str_starts_with($rawHeaders[0], self::UTF8_BOM)
            ? substr($rawHeaders[0], strlen(self::UTF8_BOM))
            : $rawHeaders[0];

        $headers = [];
        $seen = [];

        foreach ($rawHeaders as $index => $col) {
            $clean = trim($col);
            if ($clean === '') {
                $clean = 'Column_' . ($index + 1);
            }

            // Disambiguate duplicate CSV headers deterministically
            if (isset($seen[$clean])) {
                $seen[$clean]++;
                $clean = $clean . '_' . $seen[$clean];
            } else {
                $seen[$clean] = 1;
            }

            $headers[] = $clean;
        }

        return $headers;
    }

    /**
     * @param resource $handle
     * @return list<string>|null
     */
    private function readRawRow($handle): ?array
    {
        $row = fgetcsv($handle, 0, $this->delimiter, $this->enclosure, '');
        if ($row === false) {
            return null;
        }

        return array_map(
            static fn (?string $cell): string => $cell ?? '',
            $row,
        );
    }

    /**
     * @param list<string> $row
     */
    private function isBlankRow(array $row): bool
    {
        if ($row === [] || ($row === [''])) {
            return true;
        }

        foreach ($row as $cell) {
            if (trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $headers
     * @param list<string> $rawRow
     * @return array<string, string>
     */
    private function combineRow(array $headers, array $rawRow): array
    {
        $assoc = [];
        $headerCount = count($headers);
        $rowCount = count($rawRow);

        for ($i = 0; $i < $headerCount; $i++) {
            $assoc[$headers[$i]] = $i < $rowCount ? $rawRow[$i] : '';
        }

        return $assoc;
    }
}
