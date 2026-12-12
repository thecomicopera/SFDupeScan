<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

enum IssueSeverity: string
{
    case Error = 'error';
    case Warning = 'warning';
    case Info = 'info';

    public function label(): string
    {
        return match ($this) {
            self::Error => 'Error',
            self::Warning => 'Warning',
            self::Info => 'Info',
        };
    }
}
