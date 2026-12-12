<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Config\ColumnMapping;
use SfDupeScan\Csv\CsvRow;
use SfDupeScan\Domain\Address;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Domain\IssueCode;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Engine\DataQualityAnalyzer;
use SfDupeScan\Normalization\ValueNormalizer;

final class DataQualityAnalyzerTest extends TestCase
{
    public function testFlagsMissingFieldsMalformedContactInfoInvalidIdAndWhitespace(): void
    {
        $norm = new ValueNormalizer();
        $analyzer = new DataQualityAnalyzer($norm);
        $mapping = ColumnMapping::fromArray([
            'id' => 'Id',
            'first_name' => 'FirstName',
            'last_name' => 'LastName',
            'company' => 'Company',
            'email' => 'Email',
            'website' => 'Website',
            'phone' => 'Phone',
        ]);

        $rawRow = new CsvRow(2, [
            'Id' => '00Q5f00000A1b2CXXX',
            'FirstName' => '  Alex  ',
            'LastName' => 'Morgan',
            'Company' => '',
            'Email' => 'alex@@bad',
            'Website' => 'not a valid url',
            'Phone' => '123-456-7890',
        ]);

        $record = new IndexedRecord(
            rowNumber: 2,
            rawId: '00Q5f00000A1b2CXXX',
            canonicalId18: null,
            rawFullName: 'Alex Morgan',
            normalizedFullName: 'alex morgan',
            normalizedFirstName: 'alex',
            normalizedLastName: 'morgan',
            rawCompany: '',
            normalizedCompany: '',
            rawEmail: 'alex@@bad',
            normalizedEmail: $norm->normalizeEmail('alex@@bad'),
            rawWebsite: 'not a valid url',
            websiteDomain: '',
            rawPhone: '123-456-7890',
            normalizedPhone: '1234567890',
            rawMobilePhone: '',
            normalizedMobilePhone: '',
            rawAddress: new Address(),
            normalizedAddress: new Address(),
            customFields: [],
            displayFields: [],
            blockingKeys: [],
            nonEmptyFieldCount: 5,
        );

        $issues = $analyzer->analyzeRecord($rawRow, $record, $mapping, SalesforceObjectType::Lead);
        $codes = array_map(static fn ($i): IssueCode => $i->code, $issues);

        self::assertContains(IssueCode::MissingRequiredField, $codes);
        self::assertContains(IssueCode::InvalidSalesforceId, $codes);
        self::assertContains(IssueCode::MalformedEmail, $codes);
        self::assertContains(IssueCode::MalformedPhone, $codes);
        self::assertContains(IssueCode::InvalidWebsiteUrl, $codes);
        self::assertContains(IssueCode::WhitespaceAnomaly, $codes);
    }

    public function testFlagsDuplicateCanonical15And18CharSalesforceIds(): void
    {
        $analyzer = new DataQualityAnalyzer();
        $mapping = ColumnMapping::fromArray(['id' => 'Id', 'company' => 'Company', 'last_name' => 'LastName']);

        $makeRec = static fn (int $row, string $rawId): IndexedRecord => new IndexedRecord(
            rowNumber: $row,
            rawId: $rawId,
            canonicalId18: '00Q5f00000A1b2CEAR',
            rawFullName: 'Jane Doe',
            normalizedFullName: 'jane doe',
            normalizedFirstName: 'jane',
            normalizedLastName: 'doe',
            rawCompany: 'Acme',
            normalizedCompany: 'acme',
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
            customFields: [],
            displayFields: [],
            blockingKeys: [],
            nonEmptyFieldCount: 3,
        );

        $firstIssues = $analyzer->analyzeRecord(new CsvRow(2, ['Id' => '00Q5f00000A1b2CEAR']), $makeRec(2, '00Q5f00000A1b2CEAR'), $mapping, SalesforceObjectType::Lead);
        self::assertSame([], $firstIssues);

        $secondIssues = $analyzer->analyzeRecord(new CsvRow(3, ['Id' => '00Q5f00000A1b2C']), $makeRec(3, '00Q5f00000A1b2C'), $mapping, SalesforceObjectType::Lead);
        $codes = array_map(static fn ($i): IssueCode => $i->code, $secondIssues);
        self::assertContains(IssueCode::DuplicateSalesforceId, $codes);
    }
}
