<?php

declare(strict_types=1);

namespace SfDupeScan\Csv;

use NoDiscard;
use SfDupeScan\Config\ColumnMapping;
use SfDupeScan\Domain\FieldRole;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Normalization\SalesforceIdHelper;

/**
 * Automatically detects Salesforce object types and maps standard CSV headers
 * to canonical FieldRoles, while allowing manual overrides.
 */
final readonly class ColumnDetector
{
    /**
     * Priority-ordered normalized header aliases for each standard field role.
     *
     * @var array<string, list<string>>
     */
    private const array ROLE_ALIASES = [
        'id' => ['id', 'recordid', 'salesforceid', 'sfid', 'leadid', 'contactid', 'accountid', 'casafeid'],
        'first_name' => ['firstname', 'first', 'fname', 'givenname'],
        'last_name' => ['lastname', 'last', 'lname', 'surname', 'familyname'],
        'full_name' => ['fullname', 'contactname', 'leadname', 'personname', 'name'],
        'company' => ['company', 'companyname', 'accountname', 'organization', 'organizationname', 'orgname', 'employer', 'account'],
        'email' => ['email', 'emailaddress', 'personemail', 'workemail', 'primaryemail', 'businessemail'],
        'website' => ['website', 'websiteurl', 'companywebsite', 'url', 'domain', 'web'],
        'phone' => ['phone', 'phonenumber', 'workphone', 'businessphone', 'telephone', 'directphone', 'accountphone'],
        'mobile_phone' => ['mobilephone', 'mobile', 'cellphone', 'cell', 'personmobilephone'],
        'street' => ['street', 'mailingstreet', 'billingstreet', 'shippingstreet', 'address', 'streetaddress', 'address1'],
        'city' => ['city', 'mailingcity', 'billingcity', 'shippingcity'],
        'state' => ['state', 'stateprovince', 'mailingstate', 'billingstate', 'shippingstate', 'province', 'statecode'],
        'postal_code' => ['postalcode', 'zip', 'zipcode', 'mailingpostalcode', 'billingpostalcode', 'shippingpostalcode', 'postcode'],
        'country' => ['country', 'mailingcountry', 'billingcountry', 'shippingcountry', 'countrycode'],
    ];

    /**
     * Detect the most likely Salesforce object type from headers and optional sample rows.
     *
     * @param list<string>                $headers
     * @param list<array<string, string>> $sampleRows
     */
    #[NoDiscard]
    public function detectObjectType(array $headers, array $sampleRows = []): SalesforceObjectType
    {
        $normalizedHeaders = array_map(self::normalizeHeaderKey(...), $headers);
        $headerSet = array_fill_keys($normalizedHeaders, true);

        // 1. Check Salesforce ID prefixes in sample rows first (highest accuracy)
        $prefixVotes = [];
        $idHeader = $this->findBestHeaderForRole($headers, FieldRole::Id);
        if ($idHeader !== null && $sampleRows !== []) {
            foreach ($sampleRows as $row) {
                $rawId = $row[$idHeader] ?? '';
                $detected = SalesforceIdHelper::detectObjectType($rawId);
                if ($detected !== null) {
                    $prefixVotes[$detected->value] = ($prefixVotes[$detected->value] ?? 0) + 1;
                }
            }
        }

        if ($prefixVotes !== []) {
            arsort($prefixVotes);
            $topKey = array_key_first($prefixVotes);

            return SalesforceObjectType::from($topKey);
        }

        // 2. Score headers heuristically
        $leadScore = 0;
        $contactScore = 0;
        $accountScore = 0;

        foreach (['leadid', 'leadsource', 'isconverted', 'converteddate', 'company', 'status'] as $k) {
            if (isset($headerSet[$k])) {
                $leadScore += ($k === 'leadid' || $k === 'leadsource' || $k === 'isconverted') ? 3 : 1;
            }
        }

        foreach (['contactid', 'accountid', 'mailingstreet', 'mailingcity', 'mailingpostalcode', 'mobilephone', 'reportstoid'] as $k) {
            if (isset($headerSet[$k])) {
                $contactScore += ($k === 'contactid' || $k === 'accountid' || $k === 'mailingstreet') ? 3 : 1;
            }
        }

        foreach (['accountid', 'accountname', 'accountnumber', 'billingstreet', 'billingcity', 'billingpostalcode', 'annualrevenue', 'numberofemployees', 'industry', 'parentid'] as $k) {
            if (isset($headerSet[$k])) {
                $accountScore += ($k === 'accountname' || $k === 'billingstreet' || $k === 'accountnumber') ? 3 : 1;
            }
        }

        // If FirstName/LastName exist, it's unlikely to be an Account export
        if (isset($headerSet['firstname']) || isset($headerSet['lastname'])) {
            $leadScore += 1;
            $contactScore += 1;
            $accountScore = max(0, $accountScore - 3);
        }

        $maxScore = max($leadScore, $contactScore, $accountScore);
        if ($maxScore <= 1) {
            return SalesforceObjectType::Generic;
        }

        if ($accountScore === $maxScore && $accountScore > $leadScore && $accountScore > $contactScore) {
            return SalesforceObjectType::Account;
        }

        if ($contactScore === $maxScore && $contactScore > $leadScore) {
            return SalesforceObjectType::Contact;
        }

        return SalesforceObjectType::Lead;
    }

    /**
     * Automatically detect column mappings for the given CSV headers and object type,
     * then overlay any manual user overrides.
     *
     * @param list<string> $headers
     */
    #[NoDiscard]
    public function detectMapping(
        array $headers,
        SalesforceObjectType $objectType,
        ?ColumnMapping $manualOverride = null,
    ): ColumnMapping {
        $detected = [];

        foreach (FieldRole::cases() as $role) {
            $match = $this->findBestHeaderForRole($headers, $role, $objectType);
            if ($match !== null) {
                $detected[$role->value] = $match;
            }
        }

        // For Account exports, Salesforce exports account name as "Name" -> map to Company role instead of FullName
        if ($objectType === SalesforceObjectType::Account) {
            if (!isset($detected[FieldRole::Company->value]) && isset($detected[FieldRole::FullName->value])) {
                $detected[FieldRole::Company->value] = $detected[FieldRole::FullName->value];
                unset($detected[FieldRole::FullName->value]);
            }
        }

        $autoMapping = new ColumnMapping($detected);

        if ($manualOverride === null) {
            return $autoMapping;
        }

        return $autoMapping->withOverrides($manualOverride, $headers);
    }

    /**
     * @param list<string> $headers
     */
    private function findBestHeaderForRole(
        array $headers,
        FieldRole $role,
        SalesforceObjectType $objectType = SalesforceObjectType::Auto,
    ): ?string {
        $aliases = self::ROLE_ALIASES[$role->value];

        // Prioritize Billing* for Accounts and Mailing* for Contacts
        if ($objectType === SalesforceObjectType::Account && in_array($role, [FieldRole::Street, FieldRole::City, FieldRole::State, FieldRole::PostalCode, FieldRole::Country], true)) {
            usort($aliases, static function (string $a, string $b): int {
                $aBill = str_starts_with($a, 'billing') ? 0 : 1;
                $bBill = str_starts_with($b, 'billing') ? 0 : 1;

                return $aBill <=> $bBill;
            });
        }

        $normalizedMap = [];
        foreach ($headers as $header) {
            $key = self::normalizeHeaderKey($header);
            if (!isset($normalizedMap[$key])) {
                $normalizedMap[$key] = $header;
            }
        }

        foreach ($aliases as $alias) {
            if (isset($normalizedMap[$alias])) {
                return $normalizedMap[$alias];
            }
        }

        return null;
    }

    private static function normalizeHeaderKey(string $header): string
    {
        return $header
            |> trim(...)
            |> strtolower(...)
            |> (static fn (string $s): string => preg_replace('/[^a-z0-9]+/', '', $s) ?? $s);
    }
}
