<?php

declare(strict_types=1);

namespace SfDupeScan\Engine;

use NoDiscard;

/**
 * Pure string and numeric similarity primitives (Levenshtein, similar_text, token Jaccard).
 */
final readonly class StringSimilarity
{
    #[NoDiscard]
    public static function levenshteinRatio(string $a, string $b): float
    {
        if ($a === '' && $b === '') {
            return 1.0;
        }
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }

        // PHP levenshtein() has a 255-byte limit; fall back cleanly for very long strings
        if (strlen($a) > 255 || strlen($b) > 255) {
            return self::similarTextRatio($a, $b);
        }

        $maxLen = max(strlen($a), strlen($b));
        $distance = levenshtein($a, $b);

        return max(0.0, 1.0 - ($distance / $maxLen));
    }

    #[NoDiscard]
    public static function similarTextRatio(string $a, string $b): float
    {
        if ($a === '' && $b === '') {
            return 1.0;
        }
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }

        $percent = 0.0;
        similar_text($a, $b, $percent);

        return max(0.0, min(1.0, $percent / 100.0));
    }

    #[NoDiscard]
    public static function tokenJaccard(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }

        $tokensA = array_unique(array_filter(explode(' ', $a), static fn (string $t): bool => $t !== ''));
        $tokensB = array_unique(array_filter(explode(' ', $b), static fn (string $t): bool => $t !== ''));

        if ($tokensA === [] || $tokensB === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($tokensA, $tokensB));
        $union = count(array_unique([...$tokensA, ...$tokensB]));

        return $intersection / $union;
    }

    /**
     * Blended similarity metric combining Levenshtein, similar_text, and token overlap.
     * Handles both character typos ("Jonh" vs "John") and token swaps ("Doe Jane" vs "Jane Doe").
     */
    #[NoDiscard]
    public static function combined(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }

        $lev = self::levenshteinRatio($a, $b);
        $sim = self::similarTextRatio($a, $b);
        $jaccard = self::tokenJaccard($a, $b);

        // Also compare sorted tokens to reward word-order transpositions ("Jane Doe" vs "Doe Jane")
        $sortedA = self::sortTokens($a);
        $sortedB = self::sortTokens($b);
        $sortedSim = $sortedA === $sortedB ? 0.96 : self::similarTextRatio($sortedA, $sortedB) * 0.95;

        $blended = (0.40 * $lev) + (0.35 * $sim) + (0.25 * $jaccard);

        return max(0.0, min(1.0, max($blended, $sortedSim)));
    }

    #[NoDiscard]
    public static function parseNumeric(string $raw): ?float
    {
        $cleaned = trim($raw);
        if ($cleaned === '') {
            return null;
        }

        // Strip common currency symbols, spaces, commas, and trailing percent sign
        $normalized = preg_replace('/[\$,\s€£¥%]/', '', $cleaned) ?? '';
        if ($normalized === '' || !is_numeric($normalized)) {
            return null;
        }

        return (float) $normalized;
    }

    private static function sortTokens(string $text): string
    {
        $tokens = array_filter(explode(' ', $text), static fn (string $t): bool => $t !== '');
        sort($tokens);

        return implode(' ', $tokens);
    }
}
