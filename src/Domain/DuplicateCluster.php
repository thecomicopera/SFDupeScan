<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

final readonly class DuplicateCluster
{
    /**
     * @param list<IndexedRecord> $records
     * @param list<DuplicatePair> $pairs
     */
    public function __construct(
        public int $clusterId,
        public array $records,
        public array $pairs,
        public float $maxScore,
        public float $averageScore,
        public ConfidenceLevel $confidence,
        public int $suggestedMasterRow,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cluster_id' => $this->clusterId,
            'size' => count($this->records),
            'max_score' => round($this->maxScore, 2),
            'average_score' => round($this->averageScore, 2),
            'confidence' => $this->confidence->value,
            'confidence_label' => $this->confidence->label(),
            'suggested_master_row' => $this->suggestedMasterRow,
            'records' => array_map(
                static fn (IndexedRecord $r): array => $r->toSummaryArray(),
                $this->records,
            ),
            'pair_count' => count($this->pairs),
        ];
    }
}
