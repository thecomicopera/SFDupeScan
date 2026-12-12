<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

enum IssueCode: string
{
    case MissingRequiredField = 'missing_required_field';
    case MalformedEmail = 'malformed_email';
    case MalformedPhone = 'malformed_phone';
    case InvalidSalesforceId = 'invalid_salesforce_id';
    case StaleSalesforceId = 'stale_salesforce_id';
    case MismatchedIdPrefix = 'mismatched_id_prefix';
    case DuplicateSalesforceId = 'duplicate_salesforce_id';
    case InvalidWebsiteUrl = 'invalid_website_url';
    case WhitespaceAnomaly = 'whitespace_anomaly';
    case CaseAnomaly = 'case_anomaly';

    public function label(): string
    {
        return match ($this) {
            self::MissingRequiredField => 'Missing Required Field',
            self::MalformedEmail => 'Malformed Email',
            self::MalformedPhone => 'Malformed Phone',
            self::InvalidSalesforceId => 'Invalid Salesforce ID',
            self::StaleSalesforceId => 'Stale / Placeholder ID',
            self::MismatchedIdPrefix => 'Mismatched Object ID Prefix',
            self::DuplicateSalesforceId => 'Duplicate Salesforce ID',
            self::InvalidWebsiteUrl => 'Invalid Website URL',
            self::WhitespaceAnomaly => 'Whitespace Anomaly',
            self::CaseAnomaly => 'Case Anomaly',
        };
    }
}
