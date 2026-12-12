<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

use NoDiscard;

/**
 * Configurable point weights for standard duplicate scoring criteria.
 * Default weights sum to 100 points.
 */
final readonly class ScoringWeights
{
    public function __construct(
        public float $emailDomain = 35.0,
        public float $nameCompany = 30.0,
        public float $phone = 20.0,
        public float $address = 15.0,
        public float $salesforceIdBonus = 40.0,
    ) {
        if (
            $this->emailDomain < 0
            || $this->nameCompany < 0
            || $this->phone < 0
            || $this->address < 0
            || $this->salesforceIdBonus < 0
        ) {
            throw new \InvalidArgumentException('Scoring weights must be non-negative.');
        }
    }

    public function totalStandardWeight(): float
    {
        return $this->emailDomain + $this->nameCompany + $this->phone + $this->address;
    }

    /**
     * @return array<string, float>
     */
    public function toArray(): array
    {
        return [
            'email_domain' => $this->emailDomain,
            'name_company' => $this->nameCompany,
            'phone' => $this->phone,
            'address' => $this->address,
            'salesforce_id_bonus' => $this->salesforceIdBonus,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[NoDiscard]
    public static function fromArray(array $data): self
    {
        return new self(
            emailDomain: max(0.0, (float) ($data['email_domain'] ?? 35.0)),
            nameCompany: max(0.0, (float) ($data['name_company'] ?? 30.0)),
            phone: max(0.0, (float) ($data['phone'] ?? 20.0)),
            address: max(0.0, (float) ($data['address'] ?? 15.0)),
            salesforceIdBonus: max(0.0, (float) ($data['salesforce_id_bonus'] ?? 40.0)),
        );
    }
}
