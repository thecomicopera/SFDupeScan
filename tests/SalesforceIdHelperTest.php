<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Normalization\SalesforceIdHelper;

final class SalesforceIdHelperTest extends TestCase
{
    public function testConverts15CharToCanonical18CharAndValidatesChecksum(): void
    {
        $id15 = '00Q5f00000A1b2C';
        $id18 = SalesforceIdHelper::toCanonical18($id15);

        self::assertSame('00Q5f00000A1b2CEAR', $id18);
        self::assertTrue(SalesforceIdHelper::isValid($id15));
        self::assertTrue(SalesforceIdHelper::isValid('00Q5f00000A1b2CEAR'));
        // Case-insensitive checksum suffix still canonicalizes cleanly
        self::assertSame('00Q5f00000A1b2CEAR', SalesforceIdHelper::toCanonical18('00Q5f00000A1b2Cear'));
    }

    public function testRejectsInvalidChecksumsAndLengths(): void
    {
        self::assertNull(SalesforceIdHelper::toCanonical18('00Q5f00000A1b2CXXX'));
        self::assertFalse(SalesforceIdHelper::isValid('00Q5f00000A1b2CXXX'));
        self::assertFalse(SalesforceIdHelper::isValid('12345'));
        self::assertFalse(SalesforceIdHelper::isValid('00Q5f00000A1b2!'));
    }

    public function testDetectsObjectPrefixesAndStaleIds(): void
    {
        self::assertSame(SalesforceObjectType::Lead, SalesforceIdHelper::detectObjectType('00Q5f00000A1b2CEAR'));
        self::assertSame(SalesforceObjectType::Contact, SalesforceIdHelper::detectObjectType('0035f00000B2c3DAAR'));
        self::assertSame(SalesforceObjectType::Account, SalesforceIdHelper::detectObjectType('0015f00000C3d4EAAR'));

        self::assertTrue(SalesforceIdHelper::looksStaleOrPlaceholder('00Q000000000000AAA'));
        self::assertTrue(SalesforceIdHelper::looksStaleOrPlaceholder('003TEST00000000001'));
        self::assertFalse(SalesforceIdHelper::looksStaleOrPlaceholder('00Q5f00000A1b2CEAR'));
    }
}
