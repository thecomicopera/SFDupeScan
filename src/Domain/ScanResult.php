<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

use SfDupeScan\Config\ColumnMapping;
use SfDupeScan\Config\ScanConfig;

final readonly class ScanResult
{
    /**
     * @param list<string>           $headers
     * @param list<DuplicatePair>    $pairs
     * @param list<DuplicateCluster> $clusters
     * @param list<QualityIssue>     $qualityIssues
     */
    public function __construct(
        public string $sourceName,
        public SalesforceObjectType $detectedObjectType,
        public array $headers,
        public ColumnMapping $resolvedMapping,
        public ScanConfig $config,
        public array $pairs,
        public array $clusters,
        public array $qualityIssues,
        public ScanStats $stats,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source_name' => $this->sourceName,
            'detected_object_type' => $this->detectedObjectType->value,
            'detected_object_label' => $this->detectedObjectType->label(),
            'headers' => $this->headers,
            'resolved_mapping' => $this->resolvedMapping->toArray(),
            'config' => $this->config->toArray(),
            'stats' => $this->stats->toArray(),
            'pairs' => array_map(
                static fn (DuplicatePair $p): array => $p->toArray(),
                $this->pairs,
            ),
            'clusters' => array_map(
                static fn (DuplicateCluster $c): array => $c->toArray(),
                $this->clusters,
            ),
            'quality_issues' => array_map(
                static fn (QualityIssue $i): array => $i->toArray(),
                $this->qualityIssues,
            ),
        ];
    }
}
