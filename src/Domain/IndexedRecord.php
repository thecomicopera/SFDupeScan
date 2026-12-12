<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

use SfDupeScan\Normalization\NormalizedEmail;

/**
 * Lightweight, pre-normalized representation of a streamed CSV row.
 * Keeps only mapped standard fields, configured custom fields, and display values.
 */
final readonly class IndexedRecord
{
    /**
     * @param array<string, string> $customFields   Raw values keyed by CSV header for configured custom rules
     * @param array<string, string> $displayFields  Selected raw fields for UI side-by-side inspection
     * @param list<string>          $blockingKeys   Blocking keys generated for this record
     */
    public function __construct(
        public int $rowNumber,
        public string $rawId,
        public ?string $canonicalId18,
        public string $rawFullName,
        public string $normalizedFullName,
        public string $normalizedFirstName,
        public string $normalizedLastName,
        public string $rawCompany,
        public string $normalizedCompany,
        public string $rawEmail,
        public ?NormalizedEmail $normalizedEmail,
        public string $rawWebsite,
        public string $websiteDomain,
        public string $rawPhone,
        public string $normalizedPhone,
        public string $rawMobilePhone,
        public string $normalizedMobilePhone,
        public Address $rawAddress,
        public Address $normalizedAddress,
        public array $customFields,
        public array $displayFields,
        public array $blockingKeys,
        public int $nonEmptyFieldCount,
    ) {
    }

    public function displayLabel(): string
    {
        $parts = array_filter([
            $this->rawFullName,
            $this->rawCompany !== '' && $this->rawCompany !== $this->rawFullName ? $this->rawCompany : '',
            $this->rawEmail,
        ], static fn (string $v): bool => $v !== '');

        if ($parts !== []) {
            return implode(' · ', array_slice($parts, 0, 2));
        }

        if ($this->rawId !== '') {
            return $this->rawId;
        }

        return 'Row #' . $this->rowNumber;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummaryArray(): array
    {
        return [
            'row_number' => $this->rowNumber,
            'id' => $this->rawId,
            'canonical_id_18' => $this->canonicalId18,
            'display_label' => $this->displayLabel(),
            'full_name' => $this->rawFullName,
            'company' => $this->rawCompany,
            'email' => $this->rawEmail,
            'website' => $this->rawWebsite,
            'phone' => $this->rawPhone !== '' ? $this->rawPhone : $this->rawMobilePhone,
            'address' => $this->rawAddress->formatted(),
            'custom_fields' => $this->customFields,
            'display_fields' => $this->displayFields,
            'non_empty_field_count' => $this->nonEmptyFieldCount,
        ];
    }
}
