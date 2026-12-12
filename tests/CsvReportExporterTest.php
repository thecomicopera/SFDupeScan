<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Export\CsvReportExporter;

final class CsvReportExporterTest extends TestCase
{
    public function testNeutralizesDirectWhitespaceAndControlPrefixedFormulaPayloads(): void
    {
        $dangerous = [
            '=1+1',
            '+cmd|\' /C calc\'!A0',
            '-2+3',
            '@SUM(1+1)',
            '|calc',
            "\t=1+1",
            "\r=1+1",
            "\n=1+1",
            '  =CMD|\'/C calc\'!A0',
            " \t\n +SUM(A1:A2)",
            "\u{00A0}=HYPERLINK(\"https://example.com\")",
        ];

        foreach ($dangerous as $payload) {
            $safe = CsvReportExporter::neutralizeCell($payload);
            self::assertSame("'" . $payload, $safe, sprintf('Failed to neutralize payload: %s', json_encode($payload)));
        }
    }

    public function testLeavesBenignValuesUntouched(): void
    {
        $benign = [
            '',
            'Acme Cloud, Inc.',
            'sarah.chen@acmecloud.io',
            '00Q5f00000A1b2CEAR',
            '95.50',
            '100 Market St, Ste 400',
            '  normal text with leading spaces',
        ];

        foreach ($benign as $value) {
            self::assertSame($value, CsvReportExporter::neutralizeCell($value));
        }
    }

    public function testWriteArrayToStreamNeutralizesPayloadsInExportedCsv(): void
    {
        $exporter = new CsvReportExporter();
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);

        $exporter->writeArrayToStream([
            'pairs' => [],
            'clusters' => [],
            'quality_issues' => [
                [
                    'row_number' => 2,
                    'record_id' => '00Q5f00000A1b2CEAR',
                    'severity' => 'error',
                    'code' => 'malformed_email',
                    'code_label' => 'Malformed Email',
                    'field' => 'Email',
                    'value' => "  =HYPERLINK(\"https://evil.example\",\"click\")",
                    'message' => "\n=1+1",
                ],
            ],
        ], $stream, 'quality');

        rewind($stream);
        // Skip UTF-8 BOM
        self::assertSame("\xEF\xBB\xBF", fread($stream, 3));

        $header = fgetcsv($stream, 0, ',', '"', '');
        $row = fgetcsv($stream, 0, ',', '"', '');
        fclose($stream);

        self::assertIsArray($header);
        self::assertIsArray($row);
        self::assertSame("'  =HYPERLINK(\"https://evil.example\",\"click\")", $row[5]);
        self::assertSame("'\n=1+1", $row[6]);
    }
}
