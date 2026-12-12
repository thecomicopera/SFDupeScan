<?php

declare(strict_types=1);

namespace SfDupeScan\Normalization;

use NoDiscard;
use SfDupeScan\Domain\SalesforceObjectType;

/**
 * Validates and canonicalizes 15-character (case-sensitive) and
 * 18-character (case-insensitive checksummed) Salesforce record IDs.
 */
final readonly class SalesforceIdHelper
{
    private const string CHECKSUM_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ012345';

    /**
     * Common Salesforce standard object 3-character prefixes.
     *
     * @var array<int|string, string>
     */
    private const array KNOWN_PREFIXES = [
        '001' => 'Account',
        '003' => 'Contact',
        '00Q' => 'Lead',
        '006' => 'Opportunity',
        '500' => 'Case',
        '005' => 'User',
        '00T' => 'Task',
        '00U' => 'Event',
        '701' => 'Campaign',
        '00v' => 'CampaignMember',
    ];

    /**
     * Compute the 3-character Salesforce checksum suffix for a 15-character ID.
     */
    #[NoDiscard]
    public static function computeChecksumSuffix(string $id15): string
    {
        if (strlen($id15) !== 15) {
            throw new \InvalidArgumentException('Salesforce 15-character ID must be exactly 15 bytes long.');
        }

        $suffix = '';
        for ($chunk = 0; $chunk < 3; $chunk++) {
            $flags = 0;
            for ($bit = 0; $bit < 5; $bit++) {
                $char = $id15[$chunk * 5 + $bit];
                if ($char >= 'A' && $char <= 'Z') {
                    $flags |= (1 << $bit);
                }
            }
            $suffix .= self::CHECKSUM_ALPHABET[$flags];
        }

        return $suffix;
    }

    /**
     * Convert a valid 15-character ID to its canonical 18-character ID,
     * or return a valid 18-character ID as-is. Returns null if invalid.
     */
    #[NoDiscard]
    public static function toCanonical18(string $rawId): ?string
    {
        $trimmed = trim($rawId);
        $len = strlen($trimmed);

        if ($len === 15 && preg_match('/^[A-Za-z0-9]{15}$/', $trimmed) === 1) {
            return $trimmed . self::computeChecksumSuffix($trimmed);
        }

        if ($len === 18 && preg_match('/^[A-Za-z0-9]{18}$/', $trimmed) === 1) {
            $prefix15 = substr($trimmed, 0, 15);
            $expectedSuffix = self::computeChecksumSuffix($prefix15);
            if (strcasecmp(substr($trimmed, 15, 3), $expectedSuffix) === 0) {
                return $prefix15 . $expectedSuffix;
            }
        }

        return null;
    }

    /**
     * Returns true if the input is a syntactically valid 15-char ID or
     * a checksum-valid 18-char Salesforce ID.
     */
    #[NoDiscard]
    public static function isValid(string $rawId): bool
    {
        return self::toCanonical18($rawId) !== null;
    }

    /**
     * Detects placeholder, synthetic, or stale-looking Salesforce IDs
     * (e.g., all-zero suffixes, test strings, repeating characters).
     */
    #[NoDiscard]
    public static function looksStaleOrPlaceholder(string $rawId): bool
    {
        $trimmed = trim($rawId);
        if ($trimmed === '') {
            return false;
        }

        $upper = strtoupper($trimmed);
        if (
            str_contains($upper, 'TEST')
            || str_contains($upper, 'DUMMY')
            || str_contains($upper, 'FAKE')
            || str_contains($upper, 'SAMPLE')
            || str_contains($upper, 'NULL')
            || str_contains($upper, 'NONE')
        ) {
            return true;
        }

        if (strlen($trimmed) >= 15) {
            $body = substr($trimmed, 3, 12);
            // All zeros or 10+ consecutive identical characters in the ID body
            if (preg_match('/^0{12}$/', $body) === 1 || preg_match('/(.)\1{9,}/', $body) === 1) {
                return true;
            }
        }

        return false;
    }

    #[NoDiscard]
    public static function detectObjectType(string $rawId): ?SalesforceObjectType
    {
        $trimmed = trim($rawId);
        if (strlen($trimmed) < 3) {
            return null;
        }

        return SalesforceObjectType::fromIdPrefix(substr($trimmed, 0, 3));
    }

    #[NoDiscard]
    public static function describePrefix(string $rawId): ?string
    {
        $trimmed = trim($rawId);
        if (strlen($trimmed) < 3) {
            return null;
        }

        return self::KNOWN_PREFIXES[substr($trimmed, 0, 3)] ?? null;
    }
}
