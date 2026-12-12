<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

use NoDiscard;
use SfDupeScan\Domain\SalesforceObjectType;

final readonly class ScanConfig
{
    /**
     * @param list<CustomFieldRule> $customRules
     */
    public function __construct(
        public string $name = 'Default Profile',
        public string $description = '',
        public SalesforceObjectType $objectType = SalesforceObjectType::Auto,
        public ScoringWeights $weights = new ScoringWeights(),
        public ConfidenceThresholds $thresholds = new ConfidenceThresholds(),
        public ColumnMapping $columnMapping = new ColumnMapping(),
        public array $customRules = [],
        public bool $stripEmailPlusTag = true,
        public int $maxBlockSize = 250,
    ) {
        if ($this->maxBlockSize < 2) {
            throw new \InvalidArgumentException('maxBlockSize must be at least 2.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'object_type' => $this->objectType->value,
            'weights' => $this->weights->toArray(),
            'thresholds' => $this->thresholds->toArray(),
            'column_mapping' => $this->columnMapping->toArray(),
            'custom_rules' => array_map(
                static fn (CustomFieldRule $r): array => $r->toArray(),
                $this->customRules,
            ),
            'strip_email_plus_tag' => $this->stripEmailPlusTag,
            'max_block_size' => $this->maxBlockSize,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[NoDiscard]
    public static function fromArray(array $data): self
    {
        $objectType = SalesforceObjectType::tryFrom((string) ($data['object_type'] ?? 'auto'))
            ?? SalesforceObjectType::Auto;

        $weights = is_array($data['weights'] ?? null)
            ? ScoringWeights::fromArray($data['weights'])
            : new ScoringWeights();

        $thresholds = is_array($data['thresholds'] ?? null)
            ? ConfidenceThresholds::fromArray($data['thresholds'])
            : new ConfidenceThresholds();

        $mapping = is_array($data['column_mapping'] ?? null)
            ? ColumnMapping::fromArray($data['column_mapping'])
            : new ColumnMapping();

        $customRules = [];
        if (is_array($data['custom_rules'] ?? null)) {
            foreach ($data['custom_rules'] as $rawRule) {
                if (!is_array($rawRule)) {
                    continue;
                }
                $field = trim((string) ($rawRule['field'] ?? ''));
                if ($field === '') {
                    continue;
                }
                $customRules[] = CustomFieldRule::fromArray($rawRule);
            }
        }

        return new self(
            name: trim((string) ($data['name'] ?? 'Custom Profile')) ?: 'Custom Profile',
            description: trim((string) ($data['description'] ?? '')),
            objectType: $objectType,
            weights: $weights,
            thresholds: $thresholds,
            columnMapping: $mapping,
            customRules: $customRules,
            stripEmailPlusTag: (bool) ($data['strip_email_plus_tag'] ?? true),
            maxBlockSize: max(2, (int) ($data['max_block_size'] ?? 250)),
        );
    }
}
