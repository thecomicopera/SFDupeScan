<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

final readonly class ScanStats
{
    public function __construct(
        public int $totalRows,
        public int $totalPossiblePairs,
        public int $candidatePairsEvaluated,
        public int $skippedSuperBlocks,
        public int $flaggedPairs,
        public int $highConfidencePairs,
        public int $mediumConfidencePairs,
        public int $lowConfidencePairs,
        public int $clusterCount,
        public int $qualityIssueCount,
        public int $errorIssueCount,
        public int $warningIssueCount,
        public int $infoIssueCount,
        public float $durationMs,
        public int $peakMemoryBytes,
    ) {
    }

    public function blockingReductionPercent(): float
    {
        if ($this->totalPossiblePairs <= 0) {
            return 0.0;
        }

        $saved = max(0, $this->totalPossiblePairs - $this->candidatePairsEvaluated);

        return round(($saved / $this->totalPossiblePairs) * 100.0, 2);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total_rows' => $this->totalRows,
            'total_possible_pairs' => $this->totalPossiblePairs,
            'candidate_pairs_evaluated' => $this->candidatePairsEvaluated,
            'blocking_reduction_percent' => $this->blockingReductionPercent(),
            'skipped_super_blocks' => $this->skippedSuperBlocks,
            'flagged_pairs' => $this->flaggedPairs,
            'high_confidence_pairs' => $this->highConfidencePairs,
            'medium_confidence_pairs' => $this->mediumConfidencePairs,
            'low_confidence_pairs' => $this->lowConfidencePairs,
            'cluster_count' => $this->clusterCount,
            'quality_issue_count' => $this->qualityIssueCount,
            'error_issue_count' => $this->errorIssueCount,
            'warning_issue_count' => $this->warningIssueCount,
            'info_issue_count' => $this->infoIssueCount,
            'duration_ms' => round($this->durationMs, 2),
            'peak_memory_bytes' => $this->peakMemoryBytes,
        ];
    }
}
