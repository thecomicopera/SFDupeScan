<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Csv\CsvStreamReader;

final class CsvStreamReaderTest extends TestCase
{
    public function testStreamsUtf8BomMultilineQuotesBlankRowsAndDuplicateHeaders(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'sfdupe_csv_');
        self::assertNotFalse($tmpFile);

        $csv = "\xEF\xBB\xBF"
            . "Id,Name,Notes,Notes\r\n"
            . "00Q5f00000A1b2C,\"Jane \"\"JJ\"\" Doe\",\"Line one\r\nLine two\",Extra\r\n"
            . ",,,\r\n"
            . "00Q5f00000A1b2D,John Smith,Single line\r\n";

        file_put_contents($tmpFile, $csv);

        try {
            $reader = new CsvStreamReader();
            $headers = [];
            $rows = iterator_to_array($reader->stream($tmpFile, $headers), false);

            self::assertSame(['Id', 'Name', 'Notes', 'Notes_2'], $headers);
            self::assertCount(2, $rows);

            self::assertSame(2, $rows[0]->rowNumber);
            self::assertSame('00Q5f00000A1b2C', $rows[0]->get('Id'));
            self::assertSame('Jane "JJ" Doe', $rows[0]->get('Name'));
            self::assertSame("Line one\r\nLine two", $rows[0]->get('Notes'));
            self::assertSame('Extra', $rows[0]->get('Notes_2'));

            // Blank row skipped; row 4 is the second data row
            self::assertSame(4, $rows[1]->rowNumber);
            self::assertSame('John Smith', $rows[1]->get('Name'));
            // Missing trailing column padded safely to empty string
            self::assertSame('', $rows[1]->get('Notes_2'));
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testInspectReadsOnlySampleRows(): void
    {
        $reader = new CsvStreamReader();
        $info = $reader->inspect(dirname(__DIR__) . '/fixtures/leads_sample.csv', 3);

        self::assertSame('Id', $info['headers'][0]); // BOM stripped!
        self::assertCount(3, $info['sample_rows']);
    }
}
