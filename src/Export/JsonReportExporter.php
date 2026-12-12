<?php

declare(strict_types=1);

namespace SfDupeScan\Export;

use JsonException;
use NoDiscard;
use RuntimeException;
use SfDupeScan\Domain\ScanResult;

final readonly class JsonReportExporter
{
    #[NoDiscard]
    public function encode(ScanResult $result, bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        try {
            return json_encode([
                'generated_at' => gmdate('c'),
                'scanner' => 'SFDupeScan PHP 8.5',
                'result' => $result->toArray(),
            ], $flags);
        } catch (JsonException $e) {
            throw new RuntimeException('Failed to encode JSON report: ' . $e->getMessage(), 0, $e);
        }
    }

    public function writeToFile(ScanResult $result, string $filePath, bool $pretty = true): void
    {
        $json = $this->encode($result, $pretty);
        if (file_put_contents($filePath, $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException(sprintf('Unable to write JSON report to: %s', $filePath));
        }
    }
}
