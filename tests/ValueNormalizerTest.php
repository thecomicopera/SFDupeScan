<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Domain\Address;
use SfDupeScan\Normalization\ValueNormalizer;

final class ValueNormalizerTest extends TestCase
{
    private ValueNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new ValueNormalizer();
    }

    public function testNormalizesWhitespaceAndPunctuation(): void
    {
        self::assertSame('hello world', $this->normalizer->normalizeWhitespace("  hello\t\n  world  "));
        self::assertSame('o connor smith', $this->normalizer->normalizeText("O'Connor-Smith!"));
    }

    public function testNormalizesCompanyNamesAndStripsLegalSuffixes(): void
    {
        self::assertSame('acme cloud', $this->normalizer->normalizeCompany('Acme Cloud, Inc.'));
        self::assertSame('acme cloud', $this->normalizer->normalizeCompany('Acme Cloud Incorporated'));
        self::assertSame('initech', $this->normalizer->normalizeCompany('Initech, L.L.C.'));
        self::assertSame('globex', $this->normalizer->normalizeCompany('The Globex Corp.'));
        self::assertSame('northstar logistics', $this->normalizer->normalizeCompany('Northstar Logistics Co.'));
        self::assertSame('smith and sons', $this->normalizer->normalizeCompany('Smith & Sons Ltd.'));
        // Never strips the only token in a company name
        self::assertSame('company', $this->normalizer->normalizeCompany('Company'));
    }

    public function testNormalizesPhoneNumbers(): void
    {
        self::assertSame('4155550192', $this->normalizer->normalizePhone('(415) 555-0192'));
        self::assertSame('4155550192', $this->normalizer->normalizePhone('+1-415-555-0192'));
        self::assertSame('4155550192', $this->normalizer->normalizePhone('415.555.0192 ext 44'));
        self::assertSame('442079460958', $this->normalizer->normalizePhone('+44 20 7946 0958'));
        self::assertSame('', $this->normalizer->normalizePhone('   '));
    }

    public function testNormalizesEmailsWithPlusTagAndFreeProviders(): void
    {
        $stripped = $this->normalizer->normalizeEmail('  Sarah.Chen+Webinar@AcmeCloud.IO  ', stripPlusTag: true);
        self::assertNotNull($stripped);
        self::assertTrue($stripped->isValidSyntax);
        self::assertFalse($stripped->isFreeProvider);
        self::assertSame('sarah.chen@acmecloud.io', $stripped->normalized);
        self::assertSame('acmecloud.io', $stripped->domain);

        $kept = $this->normalizer->normalizeEmail('Sarah.Chen+Webinar@AcmeCloud.IO', stripPlusTag: false);
        self::assertNotNull($kept);
        self::assertSame('sarah.chen+webinar@acmecloud.io', $kept->normalized);

        $gmail = $this->normalizer->normalizeEmail('J.Doe+promo@googlemail.com', stripPlusTag: true);
        self::assertNotNull($gmail);
        self::assertTrue($gmail->isFreeProvider);
        self::assertSame('jdoe@gmail.com', $gmail->normalized);

        $invalid = $this->normalizer->normalizeEmail('bad@@example');
        self::assertNotNull($invalid);
        self::assertFalse($invalid->isValidSyntax);
    }

    public function testExtractsAndValidatesWebsiteDomains(): void
    {
        self::assertSame('acmecloud.io', $this->normalizer->extractDomain('https://www.AcmeCloud.IO/pricing?ref=sf'));
        self::assertSame('globex.com', $this->normalizer->extractDomain('globex.com/enterprise'));
        self::assertSame('initech.io', $this->normalizer->extractDomain('http://WWW.INITECH.IO:8080/'));
        self::assertSame('acmecloud.io', $this->normalizer->extractDomain('alice@acmecloud.io'));
        self::assertSame('', $this->normalizer->extractDomain('not a valid url'));
        self::assertSame('', $this->normalizer->extractDomain('https://bad..domain.com'));
        self::assertSame('', $this->normalizer->extractDomain('localhost'));
        self::assertTrue($this->normalizer->isValidWebsiteUrl('https://acmecloud.io'));
        self::assertFalse($this->normalizer->isValidWebsiteUrl('not a valid url'));
        self::assertFalse($this->normalizer->isValidWebsiteUrl('https://bad..domain.com'));
    }

    public function testNormalizesAddresses(): void
    {
        $addr = new Address(
            street: '100 Market St., Ste 400',
            city: 'San Francisco',
            state: 'CA',
            postalCode: '94105-1234',
            country: 'USA',
        );
        $norm = $this->normalizer->normalizeAddress($addr);

        self::assertSame('100 market street suite 400', $norm->street);
        self::assertSame('san francisco', $norm->city);
        self::assertSame('ca', $norm->state);
        self::assertSame('94105', $norm->postalCode);
    }
}
