<?php

declare(strict_types=1);

namespace SfDupeScan\Engine;

use NoDiscard;
use SfDupeScan\Config\CustomFieldRule;
use SfDupeScan\Config\CustomMatchMode;
use SfDupeScan\Config\RuleEffect;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Domain\ScoreBreakdownItem;
use SfDupeScan\Normalization\ValueNormalizer;

/**
 * Evaluates user-defined custom field rules against a candidate record pair.
 */
final readonly class CustomFieldScorer
{
    public function __construct(
        private ValueNormalizer $normalizer = new ValueNormalizer(),
    ) {
    }

    #[NoDiscard]
    public function evaluate(CustomFieldRule $rule, IndexedRecord $left, IndexedRecord $right): ?ScoreBreakdownItem
    {
        if ($rule->weight <= 0.0) {
            return null;
        }

        $rawLeft = $left->customFields[$rule->field] ?? '';
        $rawRight = $right->customFields[$rule->field] ?? '';

        if (trim($rawLeft) === '' || trim($rawRight) === '') {
            return null;
        }

        [$matched, $similarity, $reason] = match ($rule->mode) {
            CustomMatchMode::Exact => $this->matchExact($rawLeft, $rawRight),
            CustomMatchMode::NormalizedExact => $this->matchNormalizedExact($rawLeft, $rawRight),
            CustomMatchMode::Fuzzy => $this->matchFuzzy($rawLeft, $rawRight, $rule->fuzzyThreshold),
            CustomMatchMode::NumericProximity => $this->matchNumericProximity($rawLeft, $rawRight, $rule->numericTolerance),
            CustomMatchMode::Contains => $this->matchContains($rawLeft, $rawRight),
        };

        if (!$matched) {
            return null;
        }

        $magnitude = $rule->weight * $similarity;
        $isPenalty = $rule->effect === RuleEffect::Penalize;
        $signedPoints = $isPenalty ? -$magnitude : $magnitude;

        return new ScoreBreakdownItem(
            criterion: 'custom:' . $rule->field,
            label: sprintf('Custom: %s (%s)', $rule->field, $rule->mode->label()),
            points: $signedPoints,
            maxPoints: $rule->weight,
            similarity: $similarity,
            reason: $reason,
            isCustom: true,
            isPenalty: $isPenalty,
        );
    }

    /**
     * @return array{0: bool, 1: float, 2: string}
     */
    private function matchExact(string $left, string $right): array
    {
        if ($left === $right) {
            return [true, 1.0, sprintf('Exact match on "%s"', $left)];
        }

        return [false, 0.0, ''];
    }

    /**
     * @return array{0: bool, 1: float, 2: string}
     */
    private function matchNormalizedExact(string $left, string $right): array
    {
        $normL = $this->normalizer->normalizeText($left);
        $normR = $this->normalizer->normalizeText($right);

        if ($normL !== '' && $normL === $normR) {
            return [true, 1.0, sprintf('Normalized exact match ("%s")', $normL)];
        }

        return [false, 0.0, ''];
    }

    /**
     * @return array{0: bool, 1: float, 2: string}
     */
    private function matchFuzzy(string $left, string $right, float $threshold): array
    {
        $normL = $this->normalizer->normalizeText($left);
        $normR = $this->normalizer->normalizeText($right);

        if ($normL === '' || $normR === '') {
            return [false, 0.0, ''];
        }

        $sim = StringSimilarity::combined($normL, $normR);
        if ($sim >= $threshold) {
            return [true, $sim, sprintf('Fuzzy similarity %.0f%% (threshold %.0f%%)', $sim * 100.0, $threshold * 100.0)];
        }

        return [false, 0.0, ''];
    }

    /**
     * @return array{0: bool, 1: float, 2: string}
     */
    private function matchNumericProximity(string $left, string $right, float $tolerance): array
    {
        $numL = StringSimilarity::parseNumeric($left);
        $numR = StringSimilarity::parseNumeric($right);

        if ($numL === null || $numR === null) {
            return [false, 0.0, ''];
        }

        $diff = abs($numL - $numR);
        if ($diff > $tolerance) {
            return [false, 0.0, ''];
        }

        // Smooth decay from 1.0 (diff == 0) down to 0.5 at exact tolerance boundary
        $sim = $tolerance > 0.0
            ? 1.0 - (0.5 * ($diff / $tolerance))
            : 1.0;

        return [
            true,
            max(0.5, min(1.0, $sim)),
            sprintf('Numeric proximity: %.2f vs %.2f (diff %.2f <= %.2f)', $numL, $numR, $diff, $tolerance),
        ];
    }

    /**
     * @return array{0: bool, 1: float, 2: string}
     */
    private function matchContains(string $left, string $right): array
    {
        $normL = $this->normalizer->normalizeText($left);
        $normR = $this->normalizer->normalizeText($right);

        if (strlen($normL) < 2 || strlen($normR) < 2) {
            return [false, 0.0, ''];
        }

        if ($normL === $normR) {
            return [true, 1.0, sprintf('Exact substring match ("%s")', $normL)];
        }

        if (str_contains($normL, $normR) || str_contains($normR, $normL)) {
            $shorter = min(strlen($normL), strlen($normR));
            $longer = max(strlen($normL), strlen($normR));
            $ratio = max(0.65, $shorter / $longer);

            return [true, $ratio, sprintf('Substring containment ("%s" / "%s")', $normL, $normR)];
        }

        return [false, 0.0, ''];
    }
}
