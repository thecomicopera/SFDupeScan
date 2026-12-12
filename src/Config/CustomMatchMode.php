<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

enum CustomMatchMode: string
{
    case Exact = 'exact';
    case NormalizedExact = 'normalized_exact';
    case Fuzzy = 'fuzzy';
    case NumericProximity = 'numeric_proximity';
    case Contains = 'contains';

    public function label(): string
    {
        return match ($this) {
            self::Exact => 'Exact Match',
            self::NormalizedExact => 'Normalized Exact',
            self::Fuzzy => 'Fuzzy Similarity',
            self::NumericProximity => 'Numeric Proximity',
            self::Contains => 'Contains Substring',
        };
    }
}
