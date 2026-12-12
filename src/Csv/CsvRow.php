<?php

declare(strict_types=1);

namespace SfDupeScan\Csv;

final readonly class CsvRow
{
    /**
     * @param array<string, string> $values Associative map of header => raw cell value
     */
    public function __construct(
        public int $rowNumber,
        public array $values,
    ) {
    }

    public function get(string $header): string
    {
        return $this->values[$header] ?? '';
    }
}
