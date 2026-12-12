<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

final readonly class Address
{
    public function __construct(
        public string $street = '',
        public string $city = '',
        public string $state = '',
        public string $postalCode = '',
        public string $country = '',
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->street === ''
            && $this->city === ''
            && $this->state === ''
            && $this->postalCode === ''
            && $this->country === '';
    }

    public function formatted(): string
    {
        $parts = array_filter(
            [$this->street, $this->city, $this->state, $this->postalCode, $this->country],
            static fn (string $part): bool => $part !== '',
        );

        return implode(', ', $parts);
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'street' => $this->street,
            'city' => $this->city,
            'state' => $this->state,
            'postal_code' => $this->postalCode,
            'country' => $this->country,
        ];
    }
}
