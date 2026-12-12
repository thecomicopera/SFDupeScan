<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

final readonly class DuplicatePair
{
    /**
     * @param list<ScoreBreakdownItem> $breakdown
     * @param list<string>             $matchedBlockingKeys
     */
    public function __construct(
        public IndexedRecord $left,
        public IndexedRecord $right,
        public float $score,
        public ConfidenceLevel $confidence,
        public array $breakdown,
        public array $matchedBlockingKeys,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'left' => $this->left->toSummaryArray(),
            'right' => $this->right->toSummaryArray(),
            'score' => round($this->score, 2),
            'confidence' => $this->confidence->value,
            'confidence_label' => $this->confidence->label(),
            'matched_blocking_keys' => $this->matchedBlockingKeys,
            'breakdown' => array_map(
                static fn (ScoreBreakdownItem $item): array => $item->toArray(),
                $this->breakdown,
            ),
        ];
    }
}
