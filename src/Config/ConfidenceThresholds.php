<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

use NoDiscard;
use SfDupeScan\Domain\ConfidenceLevel;

final readonly class ConfidenceThresholds
{
    public function __construct(
        public float $high = 80.0,
        public float $medium = 55.0,
        public float $low = 35.0,
    ) {
        if ($this->low < 0 || $this->medium < $this->low || $this->high < $this->medium || $this->high > 100) {
            throw new \InvalidArgumentException('Confidence thresholds must satisfy 0 <= low <= medium <= high <= 100.');
        }
    }

    #[NoDiscard]
    public function classify(float $score): ConfidenceLevel
    {
        return match (true) {
            $score >= $this->high => ConfidenceLevel::High,
            $score >= $this->medium => ConfidenceLevel::Medium,
            $score >= $this->low => ConfidenceLevel::Low,
            default => ConfidenceLevel::None,
        };
    }

    /**
     * @return array<string, float>
     */
    public function toArray(): array
    {
        return [
            'high' => $this->high,
            'medium' => $this->medium,
            'low' => $this->low,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[NoDiscard]
    public static function fromArray(array $data): self
    {
        $low = min(100.0, max(0.0, (float) ($data['low'] ?? 35.0)));
        $medium = min(100.0, max($low, (float) ($data['medium'] ?? 55.0)));
        $high = min(100.0, max($medium, (float) ($data['high'] ?? 80.0)));

        return new self(high: $high, medium: $medium, low: $low);
    }
}
