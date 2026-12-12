<?php

declare(strict_types=1);

namespace SfDupeScan\Engine;

use NoDiscard;
use SfDupeScan\Config\CustomFieldRule;
use SfDupeScan\Config\CustomMatchMode;
use SfDupeScan\Domain\Address;
use SfDupeScan\Normalization\NormalizedEmail;
use SfDupeScan\Normalization\ValueNormalizer;

/**
 * Generates multi-pass blocking keys so candidate pair generation scales
 * sub-quadratically instead of O(N^2) brute-force comparisons.
 */
final readonly class BlockingKeyGenerator
{
    public function __construct(
        private ValueNormalizer $normalizer = new ValueNormalizer(),
    ) {
    }

    /**
     * @param array<string, string> $customFields
     * @param list<CustomFieldRule> $customRules
     * @return list<string>
     */
    #[NoDiscard]
    public function generate(
        ?string $canonicalId18,
        string $normalizedFullName,
        string $normalizedLastName,
        string $normalizedCompany,
        ?NormalizedEmail $normalizedEmail,
        string $websiteDomain,
        string $normalizedPhone,
        string $normalizedMobilePhone,
        Address $normalizedAddress,
        array $customFields = [],
        array $customRules = [],
    ): array {
        $keys = [];

        if ($canonicalId18 !== null) {
            $keys['sfid15:' . substr($canonicalId18, 0, 15)] = true;
        }

        if ($normalizedEmail !== null && $normalizedEmail->normalized !== '') {
            $keys['email:' . $normalizedEmail->normalized] = true;

            if (strlen($normalizedEmail->canonicalLocalPart) >= 4) {
                $keys['email_local:' . $normalizedEmail->canonicalLocalPart] = true;
            }

            // Only block by email domain for non-free corporate domains
            if ($normalizedEmail->domain !== '' && !$normalizedEmail->isFreeProvider) {
                $keys['domain:' . $normalizedEmail->domain] = true;
            }
        }

        if ($websiteDomain !== '' && !$this->normalizer->isFreeEmailDomain($websiteDomain)) {
            $keys['domain:' . $websiteDomain] = true;
        }

        foreach ([$normalizedPhone, $normalizedMobilePhone] as $phone) {
            if (strlen($phone) >= 7) {
                $keys['phone7:' . substr($phone, -7)] = true;
                $keys['phone6p:' . substr($phone, 0, 6)] = true;
            }
        }

        if ($normalizedFullName !== '') {
            $compact = str_replace(' ', '', $normalizedFullName);
            if (strlen($compact) >= 3) {
                $keys['name3:' . substr($compact, 0, 3)] = true;
            }
        }

        if ($normalizedLastName !== '' && strlen($normalizedLastName) >= 3) {
            $keys['lname3:' . substr($normalizedLastName, 0, 3)] = true;
        }

        if ($normalizedCompany !== '') {
            $compactCo = str_replace(' ', '', $normalizedCompany);
            if (strlen($compactCo) >= 3) {
                $keys['co3:' . substr($compactCo, 0, 3)] = true;
            }
        }

        if (strlen($normalizedAddress->postalCode) >= 3) {
            $keys['zip:' . substr($normalizedAddress->postalCode, 0, 5)] = true;
        }

        // Also generate blocking keys for configured custom field rules so records
        // matching primarily on custom fields (e.g. Custom_External_ID__c) are paired.
        foreach ($customRules as $rule) {
            $rawVal = $customFields[$rule->field] ?? '';
            if (trim($rawVal) === '') {
                continue;
            }

            $fieldKey = $this->normalizer->toLower($rule->field);

            if ($rule->mode === CustomMatchMode::Exact) {
                $keys['cf_exact:' . $fieldKey . ':' . $rawVal] = true;
            } elseif ($rule->mode === CustomMatchMode::NormalizedExact) {
                $norm = $this->normalizer->normalizeText($rawVal);
                if ($norm !== '') {
                    $keys['cf_norm:' . $fieldKey . ':' . $norm] = true;
                }
            } elseif ($rule->mode === CustomMatchMode::Fuzzy || $rule->mode === CustomMatchMode::Contains) {
                $norm = str_replace(' ', '', $this->normalizer->normalizeText($rawVal));
                if (strlen($norm) >= 3) {
                    $keys['cf_pre:' . $fieldKey . ':' . substr($norm, 0, 3)] = true;
                }
            } elseif ($rule->mode === CustomMatchMode::NumericProximity) {
                $num = StringSimilarity::parseNumeric($rawVal);
                if ($num !== null) {
                    $bucketWidth = max(1.0, $rule->numericTolerance * 2.0);
                    $bucket = (int) floor($num / $bucketWidth);
                    $keys['cf_num:' . $fieldKey . ':' . $bucket] = true;
                    // Adjacent bucket handles boundary crossings
                    $keys['cf_num:' . $fieldKey . ':' . ($bucket + 1)] = true;
                }
            }
        }

        return array_keys($keys);
    }
}
