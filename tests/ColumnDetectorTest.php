<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Config\ColumnMapping;
use SfDupeScan\Csv\ColumnDetector;
use SfDupeScan\Domain\FieldRole;
use SfDupeScan\Domain\SalesforceObjectType;

final class ColumnDetectorTest extends TestCase
{
    public function testDetectsObjectTypesAndMapsColumns(): void
    {
        $detector = new ColumnDetector();

        $leadHeaders = ['Id', 'FirstName', 'LastName', 'Company', 'Email', 'LeadSource'];
        self::assertSame(SalesforceObjectType::Lead, $detector->detectObjectType($leadHeaders));

        $accountHeaders = ['Id', 'Name', 'Website', 'Phone', 'BillingStreet', 'BillingCity', 'BillingPostalCode'];
        self::assertSame(SalesforceObjectType::Account, $detector->detectObjectType($accountHeaders));

        $accountMapping = $detector->detectMapping($accountHeaders, SalesforceObjectType::Account);
        // For Accounts, "Name" automatically maps to Company role
        self::assertSame('Name', $accountMapping->headerFor(FieldRole::Company));
        self::assertNull($accountMapping->headerFor(FieldRole::FullName));
        self::assertSame('BillingStreet', $accountMapping->headerFor(FieldRole::Street));
    }

    public function testAppliesManualOverridesAndExplicitUnmapping(): void
    {
        $detector = new ColumnDetector();
        $headers = ['Record_Key', 'Work_Email__c', 'Email', 'Org_Title'];

        $override = ColumnMapping::fromArray([
            'id' => 'Record_Key',
            'email' => 'Work_Email__c',
            'company' => 'Org_Title',
        ]);

        $resolved = $detector->detectMapping($headers, SalesforceObjectType::Generic, $override);
        self::assertSame('Record_Key', $resolved->headerFor(FieldRole::Id));
        self::assertSame('Work_Email__c', $resolved->headerFor(FieldRole::Email));
        self::assertSame('Org_Title', $resolved->headerFor(FieldRole::Company));

        $unmapped = $resolved->withOverrides(ColumnMapping::fromArray(['email' => '']), $headers);
        self::assertNull($unmapped->headerFor(FieldRole::Email));
    }
}
