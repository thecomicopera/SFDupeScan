<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Config\CustomFieldRule;
use SfDupeScan\Config\CustomMatchMode;
use SfDupeScan\Domain\Address;
use SfDupeScan\Engine\BlockingKeyGenerator;
use SfDupeScan\Normalization\ValueNormalizer;

final class BlockingKeyGeneratorTest extends TestCase
{
    public function testGeneratesStandardAndCustomBlockingKeysWhileSkippingFreeEmailDomains(): void
    {
        $normalizer = new ValueNormalizer();
        $generator = new BlockingKeyGenerator($normalizer);

        $corpEmail = $normalizer->normalizeEmail('sarah.chen+tag@acmecloud.io');
        $freeEmail = $normalizer->normalizeEmail('hannah.brooks@gmail.com');

        $rules = [
            new CustomFieldRule('Custom_External_ID__c', CustomMatchMode::NormalizedExact, 25.0),
            new CustomFieldRule('Annual_ARR__c', CustomMatchMode::NumericProximity, 10.0, numericTolerance: 5000.0),
        ];

        $corpKeys = $generator->generate(
            canonicalId18: '00Q5f00000A1b2CEAR',
            normalizedFullName: 'sarah chen',
            normalizedLastName: 'chen',
            normalizedCompany: 'acme cloud',
            normalizedEmail: $corpEmail,
            websiteDomain: 'acmecloud.io',
            normalizedPhone: '4155550192',
            normalizedMobilePhone: '',
            normalizedAddress: new Address(postalCode: '94105'),
            customFields: [
                'Custom_External_ID__c' => 'EXT-9001',
                'Annual_ARR__c' => '$125,000',
            ],
            customRules: $rules,
        );

        self::assertContains('sfid15:00Q5f00000A1b2C', $corpKeys);
        self::assertContains('email:sarah.chen@acmecloud.io', $corpKeys);
        self::assertContains('domain:acmecloud.io', $corpKeys);
        self::assertContains('phone7:5550192', $corpKeys);
        self::assertContains('name3:sar', $corpKeys);
        self::assertContains('co3:acm', $corpKeys);
        self::assertContains('zip:94105', $corpKeys);
        self::assertContains('cf_norm:custom_external_id__c:ext 9001', $corpKeys);

        $freeKeys = $generator->generate(
            canonicalId18: null,
            normalizedFullName: 'hannah brooks',
            normalizedLastName: 'brooks',
            normalizedCompany: 'redwood media',
            normalizedEmail: $freeEmail,
            websiteDomain: '',
            normalizedPhone: '',
            normalizedMobilePhone: '',
            normalizedAddress: new Address(),
        );

        self::assertContains('email:hannahbrooks@gmail.com', $freeKeys);
        self::assertNotContains('domain:gmail.com', $freeKeys);
    }
}
