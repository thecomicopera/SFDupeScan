<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

final readonly class ScoreBreakdownItem
{
    public function __construct(
        public string $criterion,
        public string $label,
        public float $points,
        public float $maxPoints,
        public float $similarity,
        public string $reason,
        public bool $isCustom = false,
        public bool $isPenalty = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'criterion' => $this->criterion,
            'label' => $this->label,
            'points' => round($this->points, 2),
            'max_points' => round($this->maxPoints, 2),
            'similarity' => round($this->similarity, 4),
            'reason' => $this->reason,
            'is_custom' => $this->isCustom,
            'is_penalty' => $this->isPenalty,
        ];
    }
}
