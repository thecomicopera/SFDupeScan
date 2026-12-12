<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

use NoDiscard;

/**
 * Runtime-configurable custom field scoring rule matching any CSV column header
 * (e.g., Salesforce custom API fields like Custom_External_ID__c).
 */
final readonly class CustomFieldRule
{
    public function __construct(
        public string $field,
        public CustomMatchMode $mode,
        public float $weight,
        public RuleEffect $effect = RuleEffect::Boost,
        public float $fuzzyThreshold = 0.75,
        public float $numericTolerance = 5.0,
    ) {
        if (trim($this->field) === '') {
            throw new \InvalidArgumentException('Custom field rule must specify a non-empty column header.');
        }
        if ($this->weight < 0) {
            throw new \InvalidArgumentException('Custom field rule weight must be non-negative.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'mode' => $this->mode->value,
            'weight' => $this->weight,
            'effect' => $this->effect->value,
            'fuzzy_threshold' => $this->fuzzyThreshold,
            'numeric_tolerance' => $this->numericTolerance,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[NoDiscard]
    public static function fromArray(array $data): self
    {
        $field = trim((string) ($data['field'] ?? ''));
        $mode = CustomMatchMode::tryFrom((string) ($data['mode'] ?? 'normalized_exact'))
            ?? CustomMatchMode::NormalizedExact;
        $effect = RuleEffect::tryFrom((string) ($data['effect'] ?? 'boost'))
            ?? RuleEffect::Boost;

        return new self(
            field: $field,
            mode: $mode,
            weight: max(0.0, (float) ($data['weight'] ?? 15.0)),
            effect: $effect,
            fuzzyThreshold: min(1.0, max(0.1, (float) ($data['fuzzy_threshold'] ?? 0.75))),
            numericTolerance: max(0.0, (float) ($data['numeric_tolerance'] ?? 5.0)),
        );
    }
}
