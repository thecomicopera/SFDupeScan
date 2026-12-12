<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Config\CustomFieldRule;
use SfDupeScan\Config\CustomMatchMode;
use SfDupeScan\Config\ProfileRepository;
use SfDupeScan\Config\RuleEffect;
use SfDupeScan\Config\ScanConfig;
use SfDupeScan\Domain\SalesforceObjectType;

final class ProfileRepositoryTest extends TestCase
{
    public function testSavesReloadsListsAndDeletesJsonProfilesSafely(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sfdupescan_profiles_' . bin2hex(random_bytes(4));
        $repo = new ProfileRepository($tmpDir);

        try {
            $config = new ScanConfig(
                name: 'RevOps Team Leads',
                description: 'Custom profile test',
                objectType: SalesforceObjectType::Lead,
                customRules: [
                    new CustomFieldRule('Custom_External_ID__c', CustomMatchMode::NormalizedExact, 25.0, RuleEffect::Boost),
                ],
            );

            $slug = $repo->save('../RevOps Team Leads!!', $config);
            self::assertSame('revops-team-leads', $slug);

            $list = $repo->listProfiles();
            self::assertCount(1, $list);
            self::assertSame('revops-team-leads', $list[0]['slug']);

            $loaded = $repo->loadBySlug($slug);
            self::assertSame('RevOps Team Leads', $loaded->name);
            self::assertSame(SalesforceObjectType::Lead, $loaded->objectType);
            self::assertCount(1, $loaded->customRules);
            self::assertSame('Custom_External_ID__c', $loaded->customRules[0]->field);

            self::assertTrue($repo->delete($slug));
            self::assertSame([], $repo->listProfiles());
        } finally {
            @rmdir($tmpDir);
        }
    }

    public function testLoadsYamlConfigProfile(): void
    {
        $repo = new ProfileRepository(dirname(__DIR__) . '/profiles');
        $loaded = $repo->loadFromPath(dirname(__DIR__) . '/fixtures/custom_profile.yaml');

        self::assertSame('YAML Custom Leads Profile', $loaded->name);
        self::assertSame(SalesforceObjectType::Lead, $loaded->objectType);
        self::assertSame(200, $loaded->maxBlockSize);
        self::assertCount(2, $loaded->customRules);
        self::assertSame('Custom_External_ID__c', $loaded->customRules[0]->field);
        self::assertSame(RuleEffect::Penalize, $loaded->customRules[1]->effect);
    }
}
