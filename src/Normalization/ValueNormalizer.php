<?php

declare(strict_types=1);

namespace SfDupeScan\Normalization;

use SfDupeScan\Domain\Address;

/**
 * Normalizes strings, organization names, emails, URLs/domains, phones, and addresses.
 * Zero external extension requirements — uses built-in PHP 8.2+ primitives (with opportunistic
 * mbstring/iconv support when loaded).
 */
final readonly class ValueNormalizer
{
    /**
     * Common consumer/free email domains excluded from corporate domain blocking & scoring.
     *
     * @var array<string, true>
     */
    private const FREE_EMAIL_DOMAINS = [
        'gmail.com' => true,
        'googlemail.com' => true,
        'yahoo.com' => true,
        'ymail.com' => true,
        'hotmail.com' => true,
        'outlook.com' => true,
        'live.com' => true,
        'msn.com' => true,
        'icloud.com' => true,
        'me.com' => true,
        'mac.com' => true,
        'aol.com' => true,
        'protonmail.com' => true,
        'proton.me' => true,
        'fastmail.com' => true,
        'zoho.com' => true,
        'gmx.com' => true,
        'comcast.net' => true,
        'att.net' => true,
    ];

    /**
     * Legal entity / corporate suffixes stripped during company name normalization.
     *
     * @var list<string>
     */
    private const COMPANY_SUFFIXES = [
        'incorporated',
        'corporation',
        'company',
        'limited',
        'holdings',
        'holding',
        'enterprise',
        'enterprises',
        'international',
        'intl',
        'inc',
        'llc',
        'llp',
        'lp',
        'corp',
        'co',
        'ltd',
        'plc',
        'gmbh',
        'sarl',
        'pty',
        'sa',
        'ag',
        'bv',
        'nv',
        'pc',
        'pllc',
    ];

    /**
     * Common street abbreviations normalized to canonical forms.
     *
     * @var array<string, string>
     */
    private const STREET_ABBREVIATIONS = [
        'st' => 'street',
        'str' => 'street',
        'ave' => 'avenue',
        'av' => 'avenue',
        'blvd' => 'boulevard',
        'rd' => 'road',
        'dr' => 'drive',
        'ln' => 'lane',
        'ct' => 'court',
        'cir' => 'circle',
        'pl' => 'place',
        'pkwy' => 'parkway',
        'hwy' => 'highway',
        'ste' => 'suite',
        'apt' => 'apartment',
        'fl' => 'floor',
        'bldg' => 'building',
        'n' => 'north',
        's' => 'south',
        'e' => 'east',
        'w' => 'west',
        'ne' => 'northeast',
        'nw' => 'northwest',
        'se' => 'southeast',
        'sw' => 'southwest',
    ];

    public function normalizeWhitespace(string $value): string
    {
        $trimmed = trim($value);

        return preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
    }

    public function toLower(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }

        return strtolower($value);
    }

    public function transliterateAscii(string $value): string
    {
        if ($value === '' || preg_match('/[^\x20-\x7E]/', $value) !== 1) {
            return $value;
        }

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($converted !== false && $converted !== '') {
                return $converted;
            }
        }

        return $value;
    }

    public function normalizeText(string $value): string
    {
        $s = $this->normalizeWhitespace($value);
        $s = $this->transliterateAscii($s);
        $s = $this->toLower($s);
        $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s;

        return $this->normalizeWhitespace($s);
    }

    /**
     * Normalize a person's name (handles punctuation, diacritics, and honorifics/suffixes).
     */
    public function normalizeName(string $value): string
    {
        $cleaned = $this->normalizeWhitespace($value);
        if ($cleaned === '') {
            return '';
        }

        $normalized = $this->transliterateAscii($cleaned);
        $normalized = $this->toLower($normalized);
        $normalized = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $normalized) ?? $normalized;
        $normalized = $this->normalizeWhitespace($normalized);

        $tokens = array_values(array_filter(
            explode(' ', $normalized),
            static fn (string $t): bool => $t !== '' && !in_array($t, ['mr', 'mrs', 'ms', 'dr', 'prof', 'jr', 'sr', 'ii', 'iii', 'iv'], true),
        ));

        return $tokens !== [] ? implode(' ', $tokens) : $normalized;
    }

    /**
     * Normalize an organization/company name: lowercase, strip punctuation, normalize ampersands,
     * and remove trailing corporate suffixes (Inc., LLC, Corp., Co., Ltd., etc.).
     */
    public function normalizeCompany(string $value): string
    {
        $cleaned = $this->normalizeWhitespace($value);
        $cleaned = $this->transliterateAscii($cleaned);
        $cleaned = $this->toLower($cleaned);
        $cleaned = str_replace('&', ' and ', $cleaned);
        // Collapse dotted initialisms like L.L.C. -> llc, U.S.A. -> usa before stripping punctuation
        $cleaned = preg_replace('/\b([a-z])\.(?=[a-z]\b)/', '$1', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = $this->normalizeWhitespace($cleaned);

        if ($cleaned === '') {
            return '';
        }

        $tokens = explode(' ', $cleaned);
        // Strip leading "the" when multiple tokens exist
        if (count($tokens) > 1 && $tokens[0] === 'the') {
            array_shift($tokens);
        }

        // Strip trailing corporate suffixes, preserving at least one meaningful token
        while (count($tokens) > 1) {
            $last = $tokens[count($tokens) - 1];
            if (in_array($last, self::COMPANY_SUFFIXES, true)) {
                array_pop($tokens);
                continue;
            }
            break;
        }

        return implode(' ', $tokens);
    }

    /**
     * Normalize a phone number to digits only, stripping extensions and normalizing US leading "1".
     */
    public function normalizePhone(string $value): string
    {
        $trimmed = $this->normalizeWhitespace($value);
        if ($trimmed === '') {
            return '';
        }

        // Remove common trailing extension markers like "ext 123", "x45", "#202"
        $withoutExt = preg_replace('/\s*(?:ext\.?|extension|x|#)\s*\d+$/i', '', $trimmed) ?? $trimmed;
        $digits = preg_replace('/\D+/', '', $withoutExt) ?? '';

        // Strip US/NANP country code "1" on 11-digit numbers
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            return substr($digits, 1);
        }

        return $digits;
    }

    /**
     * Normalize an email address, optionally stripping "+tag" sub-addressing and extracting domain info.
     */
    public function normalizeEmail(string $value, bool $stripPlusTag = true): ?NormalizedEmail
    {
        $raw = trim($value);
        if ($raw === '') {
            return null;
        }

        $lower = $this->toLower($raw);
        $isValid = filter_var($lower, FILTER_VALIDATE_EMAIL) !== false
            && !str_contains($lower, '..')
            && preg_match('/\s/', $lower) !== 1;

        $atPos = strrpos($lower, '@');
        if ($atPos === false || $atPos === 0 || $atPos === strlen($lower) - 1) {
            return new NormalizedEmail(
                raw: $raw,
                normalized: $lower,
                localPart: $lower,
                canonicalLocalPart: $lower,
                domain: '',
                isFreeProvider: false,
                isValidSyntax: false,
            );
        }

        $localPart = substr($lower, 0, $atPos);
        $domain = substr($lower, $atPos + 1);
        $canonicalLocal = $localPart;

        if ($stripPlusTag) {
            $plusPos = strpos($canonicalLocal, '+');
            if ($plusPos !== false && $plusPos > 0) {
                $canonicalLocal = substr($canonicalLocal, 0, $plusPos);
            }
        }

        // Gmail ignores dots in the local part
        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $domain = 'gmail.com';
            $canonicalLocal = str_replace('.', '', $canonicalLocal);
        }

        $normalized = $canonicalLocal . '@' . $domain;
        $isFree = isset(self::FREE_EMAIL_DOMAINS[$domain]);

        return new NormalizedEmail(
            raw: $raw,
            normalized: $normalized,
            localPart: $localPart,
            canonicalLocalPart: $canonicalLocal,
            domain: $domain,
            isFreeProvider: $isFree,
            isValidSyntax: $isValid,
        );
    }

    /**
     * Extract a normalized lowercase domain from a website URL (or email) using standard PHP parse_url().
     */
    public function extractDomain(string $urlOrEmail): string
    {
        $candidate = trim($urlOrEmail);
        if ($candidate === '' || preg_match('/\s/', $candidate) === 1) {
            return '';
        }

        // Handle email input directly
        if (str_contains($candidate, '@') && !str_contains($candidate, '://')) {
            $email = $this->normalizeEmail($candidate);

            return $email !== null ? $email->domain : '';
        }

        // Prepend default scheme when website exports omit http(s)://
        $withScheme = preg_match('#^[a-z][a-z0-9+.\-]*://#i', $candidate) === 1
            ? $candidate
            : 'https://' . ltrim($candidate, '/');

        $host = parse_url($withScheme, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }

        $normalizedHost = rtrim($this->toLower(trim($host)), '.');
        if (str_starts_with($normalizedHost, 'www.')) {
            $normalizedHost = substr($normalizedHost, 4);
        }

        // Validate domain syntax: must have at least one dot, no empty labels, valid RFC 1035 hostname characters
        if (
            !str_contains($normalizedHost, '.')
            || str_contains($normalizedHost, '..')
            || preg_match('/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)+$/', $normalizedHost) !== 1
        ) {
            return '';
        }

        return $normalizedHost;
    }

    public function isValidWebsiteUrl(string $website): bool
    {
        $trimmed = trim($website);
        if ($trimmed === '') {
            return true;
        }

        if (preg_match('/\s/', $trimmed) === 1) {
            return false;
        }

        $domain = $this->extractDomain($trimmed);
        if ($domain === '') {
            return false;
        }

        $parts = explode('.', $domain);
        $tld = $parts[count($parts) - 1];

        return strlen($tld) >= 2 && ctype_alpha($tld);
    }

    public function normalizeStreet(string $street): string
    {
        $base = $this->normalizeWhitespace($street);
        $base = $this->transliterateAscii($base);
        $base = $this->toLower($base);
        $base = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $base) ?? $base;
        $base = $this->normalizeWhitespace($base);

        if ($base === '') {
            return '';
        }

        $tokens = array_map(
            static fn (string $token): string => self::STREET_ABBREVIATIONS[$token] ?? $token,
            explode(' ', $base),
        );

        return implode(' ', $tokens);
    }

    public function normalizePostalCode(string $postalCode): string
    {
        $cleaned = $this->toLower($this->normalizeWhitespace($postalCode));
        $cleaned = preg_replace('/[^a-z0-9]/', '', $cleaned) ?? $cleaned;

        // US ZIP+4: truncate to 5-digit primary ZIP for consistent matching
        if (strlen($cleaned) === 9 && ctype_digit($cleaned)) {
            return substr($cleaned, 0, 5);
        }

        return $cleaned;
    }

    public function normalizeAddress(Address $address): Address
    {
        return new Address(
            street: $this->normalizeStreet($address->street),
            city: $this->normalizeText($address->city),
            state: $this->normalizeText($address->state),
            postalCode: $this->normalizePostalCode($address->postalCode),
            country: $this->normalizeText($address->country),
        );
    }

    public function isFreeEmailDomain(string $domain): bool
    {
        return isset(self::FREE_EMAIL_DOMAINS[$this->toLower(trim($domain))]);
    }
}
