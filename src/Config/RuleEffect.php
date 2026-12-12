<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

enum RuleEffect: string
{
    case Boost = 'boost';
    case Penalize = 'penalize';

    public function label(): string
    {
        return match ($this) {
            self::Boost => 'Boost (+)',
            self::Penalize => 'Penalize (-)',
        };
    }
}
