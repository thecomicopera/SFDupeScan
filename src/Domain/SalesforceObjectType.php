<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

enum SalesforceObjectType: string
{
    case Auto = 'auto';
    case Lead = 'lead';
    case Contact = 'contact';
    case Account = 'account';
    case Generic = 'generic';

    public function label(): string
    {
        return match ($this) {
            self::Auto => 'Auto-Detect',
            self::Lead => 'Lead',
            self::Contact => 'Contact',
            self::Account => 'Account',
            self::Generic => 'Generic CSV',
        };
    }

    /**
     * Standard 3-character Salesforce key prefix for the object, or null when generic/auto.
     */
    public function expectedIdPrefix(): ?string
    {
        return match ($this) {
            self::Lead => '00Q',
            self::Contact => '003',
            self::Account => '001',
            self::Auto, self::Generic => null,
        };
    }

    public static function fromIdPrefix(string $prefix): ?self
    {
        return match ($prefix) {
            '00Q' => self::Lead,
            '003' => self::Contact,
            '001' => self::Account,
            default => null,
        };
    }
}
