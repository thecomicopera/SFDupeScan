<?php

declare(strict_types=1);

namespace SfDupeScan\Engine;

use NoDiscard;
use SfDupeScan\Config\ColumnMapping;
use SfDupeScan\Csv\CsvRow;
use SfDupeScan\Domain\FieldRole;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Domain\IssueCode;
use SfDupeScan\Domain\IssueSeverity;
use SfDupeScan\Domain\QualityIssue;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Normalization\SalesforceIdHelper;
use SfDupeScan\Normalization\ValueNormalizer;

/**
 * Flags data quality issues per streamed row (missing required fields,
 * malformed emails/phones/websites, invalid/stale/duplicate Salesforce IDs,
 * whitespace anomalies, and case anomalies).
 */
final class DataQualityAnalyzer
{
    /**
     * Tracks canonical 18-char Salesforce ID => first row number seen.
     *
     * @var array<string, int>
     */
    private array $seenCanonicalIds = [];

    public function __construct(
        private readonly ValueNormalizer $normalizer = new ValueNormalizer(),
    ) {
    }

    public function reset(): void
    {
        $this->seenCanonicalIds = [];
    }

    /**
     * @return list<QualityIssue>
     */
    #[NoDiscard]
    public function analyzeRecord(
        CsvRow $rawRow,
        IndexedRecord $record,
        ColumnMapping $mapping,
        SalesforceObjectType $objectType,
    ): array {
        $issues = [];
        $rowNum = $record->rowNumber;
        $recordId = $record->rawId !== '' ? $record->rawId : 'Row #' . $rowNum;

        // 1. Required fields per Salesforce object type
        $issues = [...$issues, ...$this->checkRequiredFields($record, $objectType, $recordId)];

        // 2. Salesforce ID validity, prefix consistency, staleness, and duplicates
        if ($record->rawId !== '') {
            $issues = [...$issues, ...$this->checkSalesforceId($record, $objectType, $recordId)];
        }

        // 3. Email syntax
        if ($record->normalizedEmail !== null && !$record->normalizedEmail->isValidSyntax) {
            $issues[] = new QualityIssue(
                rowNumber: $rowNum,
                recordId: $recordId,
                code: IssueCode::MalformedEmail,
                severity: IssueSeverity::Error,
                field: $mapping->headerFor(FieldRole::Email) ?? 'Email',
                value: $record->rawEmail,
                message: sprintf('Malformed email address "%s".', $record->rawEmail),
            );
        }

        // 4. Phone & Mobile Phone validation
        foreach ([
            [$record->rawPhone, $record->normalizedPhone, $mapping->headerFor(FieldRole::Phone) ?? 'Phone'],
            [$record->rawMobilePhone, $record->normalizedMobilePhone, $mapping->headerFor(FieldRole::MobilePhone) ?? 'MobilePhone'],
        ] as [$rawPhone, $normPhone, $phoneHeader]) {
            if ($rawPhone === '') {
                continue;
            }
            $phoneIssue = $this->checkPhone($rowNum, $recordId, $phoneHeader, $rawPhone, $normPhone);
            if ($phoneIssue !== null) {
                $issues[] = $phoneIssue;
            }
        }

        // 5. Website URL syntax (powered by PHP 8.5 URI extension)
        if ($record->rawWebsite !== '' && !$this->normalizer->isValidWebsiteUrl($record->rawWebsite)) {
            $issues[] = new QualityIssue(
                rowNumber: $rowNum,
                recordId: $recordId,
                code: IssueCode::InvalidWebsiteUrl,
                severity: IssueSeverity::Warning,
                field: $mapping->headerFor(FieldRole::Website) ?? 'Website',
                value: $record->rawWebsite,
                message: sprintf('Website "%s" is not a valid URL or domain.', $record->rawWebsite),
            );
        }

        // 6. Whitespace anomalies across single-line mapped columns
        $singleLineRoles = [
            FieldRole::Id,
            FieldRole::FirstName,
            FieldRole::LastName,
            FieldRole::FullName,
            FieldRole::Company,
            FieldRole::Email,
            FieldRole::Phone,
            FieldRole::MobilePhone,
            FieldRole::Website,
            FieldRole::PostalCode,
        ];
        foreach ($singleLineRoles as $role) {
            $header = $mapping->headerFor($role);
            if ($header === null) {
                continue;
            }
            $rawVal = $rawRow->get($header);
            if ($rawVal === '') {
                continue;
            }

            if ($this->hasWhitespaceAnomaly($rawVal)) {
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::WhitespaceAnomaly,
                    severity: IssueSeverity::Warning,
                    field: $header,
                    value: $rawVal,
                    message: sprintf('Field "%s" has leading/trailing spaces, repeated whitespace, or embedded newlines.', $header),
                );
            }
        }

        // 7. Case anomalies (ALL CAPS or all lowercase names/companies)
        foreach ([
            [$record->rawFullName, $mapping->headerFor(FieldRole::FullName) ?? $mapping->headerFor(FieldRole::LastName) ?? 'Name'],
            [$record->rawCompany, $mapping->headerFor(FieldRole::Company) ?? 'Company'],
        ] as [$rawText, $fieldLabel]) {
            $trimmed = trim($rawText);
            if (strlen($trimmed) >= 5 && preg_match('/[A-Za-z]{4,}/', $trimmed) === 1) {
                if ($trimmed === strtoupper($trimmed) && preg_match('/^[A-Z0-9\s.,&\-\']+$/', $trimmed) === 1) {
                    $issues[] = new QualityIssue(
                        rowNumber: $rowNum,
                        recordId: $recordId,
                        code: IssueCode::CaseAnomaly,
                        severity: IssueSeverity::Info,
                        field: $fieldLabel,
                        value: $trimmed,
                        message: sprintf('Value "%s" is formatted in ALL CAPS.', $trimmed),
                    );
                } elseif ($trimmed === strtolower($trimmed) && str_contains($trimmed, ' ')) {
                    $issues[] = new QualityIssue(
                        rowNumber: $rowNum,
                        recordId: $recordId,
                        code: IssueCode::CaseAnomaly,
                        severity: IssueSeverity::Info,
                        field: $fieldLabel,
                        value: $trimmed,
                        message: sprintf('Value "%s" is formatted in all lowercase.', $trimmed),
                    );
                }
            }
        }

        return $issues;
    }

    /**
     * @return list<QualityIssue>
     */
    private function checkRequiredFields(
        IndexedRecord $record,
        SalesforceObjectType $objectType,
        string $recordId,
    ): array {
        $issues = [];
        $rowNum = $record->rowNumber;

        if ($objectType === SalesforceObjectType::Lead) {
            if ($record->rawFullName === '') {
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::MissingRequiredField,
                    severity: IssueSeverity::Error,
                    field: 'LastName / Name',
                    value: '',
                    message: 'Lead record is missing a required Name / LastName.',
                );
            }
            if ($record->rawCompany === '') {
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::MissingRequiredField,
                    severity: IssueSeverity::Error,
                    field: 'Company',
                    value: '',
                    message: 'Lead record is missing a required Company name.',
                );
            }
        } elseif ($objectType === SalesforceObjectType::Contact) {
            if ($record->rawFullName === '') {
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::MissingRequiredField,
                    severity: IssueSeverity::Error,
                    field: 'LastName / Name',
                    value: '',
                    message: 'Contact record is missing a required Name / LastName.',
                );
            }
            if ($record->rawEmail === '' && $record->rawPhone === '' && $record->rawMobilePhone === '') {
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::MissingRequiredField,
                    severity: IssueSeverity::Warning,
                    field: 'Email / Phone',
                    value: '',
                    message: 'Contact record has neither Email nor Phone populated.',
                );
            }
        } elseif ($objectType === SalesforceObjectType::Account) {
            if ($record->rawCompany === '' && $record->rawFullName === '') {
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::MissingRequiredField,
                    severity: IssueSeverity::Error,
                    field: 'Account Name',
                    value: '',
                    message: 'Account record is missing a required Account Name.',
                );
            }
        }

        return $issues;
    }

    /**
     * @return list<QualityIssue>
     */
    private function checkSalesforceId(
        IndexedRecord $record,
        SalesforceObjectType $objectType,
        string $recordId,
    ): array {
        $issues = [];
        $rowNum = $record->rowNumber;
        $rawId = trim($record->rawId);

        if ($record->canonicalId18 === null) {
            $issues[] = new QualityIssue(
                rowNumber: $rowNum,
                recordId: $recordId,
                code: IssueCode::InvalidSalesforceId,
                severity: IssueSeverity::Error,
                field: 'Id',
                value: $rawId,
                message: sprintf('Invalid Salesforce ID "%s" (must be a valid 15-char or checksum-valid 18-char ID).', $rawId),
            );
        } else {
            // Check duplicate canonical ID across rows (catches 15-char vs 18-char duplicates too)
            if (isset($this->seenCanonicalIds[$record->canonicalId18])) {
                $firstRow = $this->seenCanonicalIds[$record->canonicalId18];
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::DuplicateSalesforceId,
                    severity: IssueSeverity::Error,
                    field: 'Id',
                    value: $rawId,
                    message: sprintf('Duplicate canonical Salesforce ID %s (first seen on row %d).', $record->canonicalId18, $firstRow),
                );
            } else {
                $this->seenCanonicalIds[$record->canonicalId18] = $rowNum;
            }

            // Check object key prefix mismatch
            $expectedPrefix = $objectType->expectedIdPrefix();
            if ($expectedPrefix !== null && !str_starts_with($record->canonicalId18, $expectedPrefix)) {
                $actualType = SalesforceIdHelper::describePrefix($record->canonicalId18) ?? substr($record->canonicalId18, 0, 3);
                $issues[] = new QualityIssue(
                    rowNumber: $rowNum,
                    recordId: $recordId,
                    code: IssueCode::MismatchedIdPrefix,
                    severity: IssueSeverity::Warning,
                    field: 'Id',
                    value: $rawId,
                    message: sprintf(
                        'ID prefix "%s" (%s) does not match %s prefix "%s".',
                        substr($record->canonicalId18, 0, 3),
                        $actualType,
                        $objectType->label(),
                        $expectedPrefix,
                    ),
                );
            }
        }

        if (SalesforceIdHelper::looksStaleOrPlaceholder($rawId)) {
            $issues[] = new QualityIssue(
                rowNumber: $rowNum,
                recordId: $recordId,
                code: IssueCode::StaleSalesforceId,
                severity: IssueSeverity::Warning,
                field: 'Id',
                value: $rawId,
                message: sprintf('Salesforce ID "%s" looks like a stale, test, or placeholder identifier.', $rawId),
            );
        }

        return $issues;
    }

    private function checkPhone(
        int $rowNum,
        string $recordId,
        string $field,
        string $rawPhone,
        string $normPhone,
    ): ?QualityIssue {
        $len = strlen($normPhone);
        if ($len < 7 || $len > 15) {
            return new QualityIssue(
                rowNumber: $rowNum,
                recordId: $recordId,
                code: IssueCode::MalformedPhone,
                severity: IssueSeverity::Warning,
                field: $field,
                value: $rawPhone,
                message: sprintf('Phone "%s" has %d digits (expected 7–15 digits).', $rawPhone, $len),
            );
        }

        // Detect obvious dummy phone numbers (all same digit or 1234567890)
        if (preg_match('/^(\d)\1{6,}$/', $normPhone) === 1 || $normPhone === '1234567890' || $normPhone === '0123456789') {
            return new QualityIssue(
                rowNumber: $rowNum,
                recordId: $recordId,
                code: IssueCode::MalformedPhone,
                severity: IssueSeverity::Warning,
                field: $field,
                value: $rawPhone,
                message: sprintf('Phone "%s" appears to be a placeholder/dummy number.', $rawPhone),
            );
        }

        return null;
    }

    private function hasWhitespaceAnomaly(string $raw): bool
    {
        if ($raw !== trim($raw)) {
            return true;
        }
        if (preg_match('/[\r\n\t]/', $raw) === 1) {
            return true;
        }
        if (preg_match('/ {2,}/', $raw) === 1) {
            return true;
        }

        return false;
    }
}
