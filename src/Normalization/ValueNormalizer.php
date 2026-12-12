<?php

declare(strict_types=1);

namespace SfDupeScan\Normalization;

use NoDiscard;
use SfDupeScan\Domain\Address;
use Uri\InvalidUriException;
use Uri\Rfc3986\Uri as Rfc3986Uri;
use Uri\WhatWg\InvalidUrlException;
use Uri\WhatWg\Url as WhatWgUrl;

/**
 * Normalizes strings, organization names, emails, URLs/domains, phones, and addresses.
 * Uses PHP 8.5 pipe operator (|>) and native URI extension (Uri\WhatWg\Url).
 */
final readonly class ValueNormalizer
{
    /**
     * Common consumer/free email domains excluded from corporate domain blocking & scoring.
     *
     * @var array<string, true>
     */
    private const array FREE_EMAIL_DOMAINS = [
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
    private const array COMPANY_SUFFIXES = [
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
    private const array STREET_ABBREVIATIONS = [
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

    #[NoDiscard]
    public function normalizeWhitespace(string $value): string
    {
        return $value
            |> trim(...)
            |> (static fn (string $s): string => preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    #[NoDiscard]
    public function toLower(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }

        return strtolower($value);
    }

    #[NoDiscard]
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

    #[NoDiscard]
    public function normalizeText(string $value): string
    {
        return $value
            |> $this->normalizeWhitespace(...)
            |> $this->transliterateAscii(...)
            |> $this->toLower(...)
            |> (static fn (string $s): string => preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s)
            |> $this->normalizeWhitespace(...);
    }

    /**
     * Normalize a person's name (handles "Last, First" order cleanly as well as punctuation/diacritics).
     */
    #[NoDiscard]
    public function normalizeName(string $value): string
    {
        $cleaned = $this->normalizeWhitespace($value);
        if ($cleaned === '') {
            return '';
        }

        // Strip common honorifics/prefixes and personal suffixes
        $normalized = $cleaned
            |> $this->transliterateAscii(...)
            |> $this->toLower(...)
            |> (static fn (string $s): string => preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s)
            |> $this->normalizeWhitespace(...);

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
    #[NoDiscard]
    public function normalizeCompany(string $value): string
    {
        $cleaned = $value
            |> $this->normalizeWhitespace(...)
            |> $this->transliterateAscii(...)
            |> $this->toLower(...)
            |> (static fn (string $s): string => str_replace('&', ' and ', $s))
            // Collapse dotted initialisms like L.L.C. -> llc, U.S.A. -> usa before stripping punctuation
            |> (static fn (string $s): string => preg_replace('/\b([a-z])\.(?=[a-z]\b)/', '$1', $s) ?? $s)
            |> (static fn (string $s): string => preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s)
            |> $this->normalizeWhitespace(...);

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
            $last = array_last($tokens);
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
    #[NoDiscard]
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
    #[NoDiscard]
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
     * Extract a normalized lowercase domain from a website URL (or email) using PHP 8.5's native URI extension.
     */
    #[NoDiscard]
    public function extractDomain(string $urlOrEmail): string
    {
        $candidate = trim($urlOrEmail);
        if ($candidate === '') {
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

        $host = null;

        try {
            $url = new WhatWgUrl($withScheme);
            $host = $url->getAsciiHost();
        } catch (InvalidUrlException) {
            try {
                $rfcUri = new Rfc3986Uri($withScheme);
                $host = $rfcUri->getHost();
            } catch (InvalidUriException) {
                return '';
            }
        }

        if ($host === null || $host === '') {
            return '';
        }

        $normalizedHost = $host
            |> trim(...)
            |> $this->toLower(...)
            |> (static fn (string $h): string => rtrim($h, '.'))
            |> (static fn (string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h);

        // Must contain at least one dot to be a valid registrable domain (avoid "localhost" or stray words)
        if (!str_contains($normalizedHost, '.') || preg_match('/^[a-z0-9.-]+$/', $normalizedHost) !== 1) {
            return '';
        }

        return $normalizedHost;
    }

    #[NoDiscard]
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
        $tld = array_last($parts);

        return strlen($tld) >= 2 && ctype_alpha($tld);
    }

    #[NoDiscard]
    public function normalizeStreet(string $street): string
    {
        $base = $street
            |> $this->normalizeWhitespace(...)
            |> $this->transliterateAscii(...)
            |> $this->toLower(...)
            |> (static fn (string $s): string => preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s)
            |> $this->normalizeWhitespace(...);

        if ($base === '') {
            return '';
        }

        $tokens = array_map(
            static fn (string $token): string => self::STREET_ABBREVIATIONS[$token] ?? $token,
            explode(' ', $base),
        );

        return implode(' ', $tokens);
    }

    #[NoDiscard]
    public function normalizePostalCode(string $postalCode): string
    {
        $cleaned = $postalCode
            |> $this->normalizeWhitespace(...)
            |> $this->toLower(...)
            |> (static fn (string $s): string => preg_replace('/[^a-z0-9]/', '', $s) ?? $s);

        // US ZIP+4: truncate to 5-digit primary ZIP for consistent matching
        if (strlen($cleaned) === 9 && ctype_digit($cleaned)) {
            return substr($cleaned, 0, 5);
        }

        return $cleaned;
    }

    #[NoDiscard]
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

    #[NoDiscard]
    public function isFreeEmailDomain(string $domain): bool
    {
        return isset(self::FREE_EMAIL_DOMAINS[$this->toLower(trim($domain))]);
    }
}
