<?php

declare(strict_types=1);

namespace SfDupeScan\Normalization;

final readonly class NormalizedEmail
{
    public function __construct(
        public string $raw,
        public string $normalized,
        public string $localPart,
        public string $canonicalLocalPart,
        public string $domain,
        public bool $isFreeProvider,
        public bool $isValidSyntax,
    ) {
    }
}
