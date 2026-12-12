<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

use NoDiscard;
use SfDupeScan\Domain\FieldRole;

/**
 * Maps standard FieldRole values to concrete CSV column header names.
 */
final readonly class ColumnMapping
{
    /**
     * @param array<string, string> $roleToHeader Map of FieldRole::value => CSV header name
     */
    public function __construct(
        private array $roleToHeader = [],
    ) {
    }

    public function headerFor(FieldRole $role): ?string
    {
        $header = $this->roleToHeader[$role->value] ?? null;

        return ($header !== null && $header !== '') ? $header : null;
    }

    /**
     * Overlay explicit manual overrides on top of detected mappings.
     * Passing an empty string for a role explicitly unmaps it.
     *
     * @param list<string> $availableHeaders
     */
    #[NoDiscard]
    public function withOverrides(self $overrides, array $availableHeaders = []): self
    {
        $merged = $this->roleToHeader;
        $headerLookup = $availableHeaders !== [] ? array_fill_keys($availableHeaders, true) : null;

        foreach ($overrides->roleToHeader as $role => $header) {
            if ($header === '') {
                unset($merged[$role]);
                continue;
            }
            if ($headerLookup === null || isset($headerLookup[$header])) {
                $merged[$role] = $header;
            }
        }

        return new self($merged);
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return $this->roleToHeader;
    }

    /**
     * @param array<string, mixed> $data
     */
    #[NoDiscard]
    public static function fromArray(array $data): self
    {
        $validRoles = array_fill_keys(
            array_map(static fn (FieldRole $r): string => $r->value, FieldRole::cases()),
            true,
        );

        $clean = [];
        foreach ($data as $role => $header) {
            if (!isset($validRoles[$role]) || !is_string($header)) {
                continue;
            }
            $clean[$role] = trim($header);
        }

        return new self($clean);
    }
}
