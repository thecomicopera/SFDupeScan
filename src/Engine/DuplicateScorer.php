<?php

declare(strict_types=1);

namespace SfDupeScan\Engine;

use NoDiscard;
use SfDupeScan\Config\ScanConfig;
use SfDupeScan\Domain\Address;
use SfDupeScan\Domain\ConfidenceLevel;
use SfDupeScan\Domain\DuplicatePair;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Domain\ScoreBreakdownItem;

/**
 * Scores a candidate record pair on a 0–100 scale using weighted standard
 * criteria (Email/Domain, Name/Company, Phone, Address), Salesforce ID matching,
 * and runtime-configured custom field rules.
 */
final readonly class DuplicateScorer
{
    public function __construct(
        private CustomFieldScorer $customFieldScorer = new CustomFieldScorer(),
    ) {
    }

    /**
     * @param list<string> $matchedBlockingKeys
     */
    #[NoDiscard]
    public function score(
        IndexedRecord $left,
        IndexedRecord $right,
        ScanConfig $config,
        SalesforceObjectType $objectType,
        array $matchedBlockingKeys = [],
    ): DuplicatePair {
        $weights = $config->weights;
        $breakdown = [];
        $rawScore = 0.0;

        // 0. Exact canonical Salesforce ID match (handles 15-char vs 18-char equivalence)
        if (
            $weights->salesforceIdBonus > 0.0
            && $left->canonicalId18 !== null
            && $right->canonicalId18 !== null
            && $left->canonicalId18 === $right->canonicalId18
        ) {
            $breakdown[] = new ScoreBreakdownItem(
                criterion: 'salesforce_id',
                label: 'Salesforce ID Match',
                points: $weights->salesforceIdBonus,
                maxPoints: $weights->salesforceIdBonus,
                similarity: 1.0,
                reason: sprintf('Same canonical 18-char ID (%s)', $left->canonicalId18),
            );
            $rawScore += $weights->salesforceIdBonus;
        }

        // 1. Email & Website Domain
        if ($weights->emailDomain > 0.0) {
            $emailItem = $this->scoreEmailAndDomain($left, $right, $weights->emailDomain, $objectType);
            if ($emailItem !== null) {
                $breakdown[] = $emailItem;
                $rawScore += $emailItem->points;
            }
        }

        // 2. Name / Company Name
        if ($weights->nameCompany > 0.0) {
            $nameItem = $this->scoreNameAndCompany($left, $right, $weights->nameCompany, $objectType);
            if ($nameItem !== null) {
                $breakdown[] = $nameItem;
                $rawScore += $nameItem->points;
            }
        }

        // 3. Phone
        if ($weights->phone > 0.0) {
            $phoneItem = $this->scorePhone($left, $right, $weights->phone);
            if ($phoneItem !== null) {
                $breakdown[] = $phoneItem;
                $rawScore += $phoneItem->points;
            }
        }

        // 4. Mailing / Billing Address
        if ($weights->address > 0.0) {
            $addrItem = $this->scoreAddress($left->normalizedAddress, $right->normalizedAddress, $weights->address);
            if ($addrItem !== null) {
                $breakdown[] = $addrItem;
                $rawScore += $addrItem->points;
            }
        }

        // 5. Custom Field Scoring Rules (boost or penalize)
        foreach ($config->customRules as $rule) {
            $customItem = $this->customFieldScorer->evaluate($rule, $left, $right);
            if ($customItem !== null) {
                $breakdown[] = $customItem;
                $rawScore += $customItem->points;
            }
        }

        $finalScore = max(0.0, min(100.0, round($rawScore, 2)));
        $confidence = $config->thresholds->classify($finalScore);

        return new DuplicatePair(
            left: $left,
            right: $right,
            score: $finalScore,
            confidence: $confidence,
            breakdown: $breakdown,
            matchedBlockingKeys: $matchedBlockingKeys,
        );
    }

    private function scoreEmailAndDomain(
        IndexedRecord $left,
        IndexedRecord $right,
        float $weight,
        SalesforceObjectType $objectType,
    ): ?ScoreBreakdownItem {
        $emailL = $left->normalizedEmail;
        $emailR = $right->normalizedEmail;

        // Exact normalized email match (includes +tag stripping and case folding)
        if ($emailL !== null && $emailR !== null && $emailL->normalized !== '' && $emailR->normalized !== '') {
            if ($emailL->normalized === $emailR->normalized) {
                return new ScoreBreakdownItem(
                    criterion: 'email_domain',
                    label: 'Email / Domain',
                    points: $weight,
                    maxPoints: $weight,
                    similarity: 1.0,
                    reason: sprintf('Exact normalized email match (%s)', $emailL->normalized),
                );
            }

            // Fuzzy email match (e.g., typo in local part or domain)
            $emailSim = StringSimilarity::levenshteinRatio($emailL->normalized, $emailR->normalized);
            if ($emailSim >= 0.85) {
                return new ScoreBreakdownItem(
                    criterion: 'email_domain',
                    label: 'Email / Domain',
                    points: $weight * $emailSim * 0.85,
                    maxPoints: $weight,
                    similarity: $emailSim,
                    reason: sprintf('Near-exact fuzzy email match (%.0f%% similarity)', $emailSim * 100.0),
                );
            }

            // Same local part across different domains (e.g., corporate domain rename / typo)
            if (
                strlen($emailL->canonicalLocalPart) >= 4
                && $emailL->canonicalLocalPart === $emailR->canonicalLocalPart
            ) {
                $domSim = StringSimilarity::levenshteinRatio($emailL->domain, $emailR->domain);
                $ratio = $domSim >= 0.70 ? 0.72 : 0.45;

                return new ScoreBreakdownItem(
                    criterion: 'email_domain',
                    label: 'Email / Domain',
                    points: $weight * $ratio,
                    maxPoints: $weight,
                    similarity: $ratio,
                    reason: sprintf('Same email local part "%s" across domains', $emailL->canonicalLocalPart),
                );
            }
        }

        // Website domain exact match (very strong for Accounts)
        if ($left->websiteDomain !== '' && $right->websiteDomain !== '') {
            if ($left->websiteDomain === $right->websiteDomain) {
                $ratio = $objectType === SalesforceObjectType::Account ? 1.0 : 0.80;

                return new ScoreBreakdownItem(
                    criterion: 'email_domain',
                    label: 'Email / Domain',
                    points: $weight * $ratio,
                    maxPoints: $weight,
                    similarity: $ratio,
                    reason: sprintf('Exact website domain match (%s)', $left->websiteDomain),
                );
            }
        }

        // Corporate email domain <-> corporate email domain or website domain match
        $domainL = ($emailL !== null && !$emailL->isFreeProvider && $emailL->domain !== '')
            ? $emailL->domain
            : $left->websiteDomain;
        $domainR = ($emailR !== null && !$emailR->isFreeProvider && $emailR->domain !== '')
            ? $emailR->domain
            : $right->websiteDomain;

        if ($domainL !== '' && $domainR !== '' && $domainL === $domainR) {
            $ratio = $objectType === SalesforceObjectType::Account ? 0.90 : 0.40;

            return new ScoreBreakdownItem(
                criterion: 'email_domain',
                label: 'Email / Domain',
                points: $weight * $ratio,
                maxPoints: $weight,
                similarity: $ratio,
                reason: sprintf('Shared corporate domain (%s)', $domainL),
            );
        }

        return null;
    }

    private function scoreNameAndCompany(
        IndexedRecord $left,
        IndexedRecord $right,
        float $weight,
        SalesforceObjectType $objectType,
    ): ?ScoreBreakdownItem {
        $nameSim = ($left->normalizedFullName !== '' && $right->normalizedFullName !== '')
            ? StringSimilarity::combined($left->normalizedFullName, $right->normalizedFullName)
            : null;

        $companySim = ($left->normalizedCompany !== '' && $right->normalizedCompany !== '')
            ? StringSimilarity::combined($left->normalizedCompany, $right->normalizedCompany)
            : null;

        // Account objects focus on Company/Account Name
        if ($objectType === SalesforceObjectType::Account) {
            $sim = $companySim ?? $nameSim;
            if ($sim === null || $sim < 0.65) {
                return null;
            }

            return new ScoreBreakdownItem(
                criterion: 'name_company',
                label: 'Account / Company Name',
                points: $weight * $sim,
                maxPoints: $weight,
                similarity: $sim,
                reason: sprintf('Account name similarity %.0f%%', $sim * 100.0),
            );
        }

        // Leads, Contacts, Generic: combine person name + company name intelligently
        if ($nameSim !== null && $companySim !== null) {
            // If person name matches well AND company matches well, reward strong combined signal
            $blended = (0.65 * $nameSim) + (0.35 * $companySim);
            if ($blended < 0.62 && $nameSim < 0.78) {
                return null;
            }
            $effective = max($blended, $nameSim * 0.85);

            return new ScoreBreakdownItem(
                criterion: 'name_company',
                label: 'Name & Company',
                points: $weight * $effective,
                maxPoints: $weight,
                similarity: $effective,
                reason: sprintf('Name %.0f%%, Company %.0f%%', $nameSim * 100.0, $companySim * 100.0),
            );
        }

        if ($nameSim !== null && $nameSim >= 0.70) {
            return new ScoreBreakdownItem(
                criterion: 'name_company',
                label: 'Person Name',
                points: $weight * $nameSim,
                maxPoints: $weight,
                similarity: $nameSim,
                reason: sprintf('Name similarity %.0f%%', $nameSim * 100.0),
            );
        }

        if ($companySim !== null && $companySim >= 0.72) {
            return new ScoreBreakdownItem(
                criterion: 'name_company',
                label: 'Company Name',
                points: $weight * $companySim * 0.85,
                maxPoints: $weight,
                similarity: $companySim,
                reason: sprintf('Company similarity %.0f%%', $companySim * 100.0),
            );
        }

        return null;
    }

    private function scorePhone(IndexedRecord $left, IndexedRecord $right, float $weight): ?ScoreBreakdownItem
    {
        $leftPhones = array_values(array_filter([$left->normalizedPhone, $left->normalizedMobilePhone], static fn (string $p): bool => strlen($p) >= 7));
        $rightPhones = array_values(array_filter([$right->normalizedPhone, $right->normalizedMobilePhone], static fn (string $p): bool => strlen($p) >= 7));

        if ($leftPhones === [] || $rightPhones === []) {
            return null;
        }

        $bestSim = 0.0;
        $bestReason = '';

        foreach ($leftPhones as $lp) {
            foreach ($rightPhones as $rp) {
                if ($lp === $rp) {
                    return new ScoreBreakdownItem(
                        criterion: 'phone',
                        label: 'Phone',
                        points: $weight,
                        maxPoints: $weight,
                        similarity: 1.0,
                        reason: sprintf('Exact normalized phone match (%s)', $lp),
                    );
                }

                // Match on last 7 digits (same local subscriber number, different country/area prefix)
                if (substr($lp, -7) === substr($rp, -7) && $bestSim < 0.75) {
                    $bestSim = 0.75;
                    $bestReason = sprintf('Last 7 digits phone match (...%s)', substr($lp, -7));
                }
            }
        }

        if ($bestSim > 0.0) {
            return new ScoreBreakdownItem(
                criterion: 'phone',
                label: 'Phone',
                points: $weight * $bestSim,
                maxPoints: $weight,
                similarity: $bestSim,
                reason: $bestReason,
            );
        }

        return null;
    }

    private function scoreAddress(Address $left, Address $right, float $weight): ?ScoreBreakdownItem
    {
        if ($left->isEmpty() || $right->isEmpty()) {
            return null;
        }

        $weightedSum = 0.0;
        $availableWeight = 0.0;
        $matchedParts = [];

        if ($left->street !== '' && $right->street !== '') {
            $streetSim = StringSimilarity::combined($left->street, $right->street);
            $weightedSum += $streetSim * 0.50;
            $availableWeight += 0.50;
            if ($streetSim >= 0.70) {
                $matchedParts[] = sprintf('street %.0f%%', $streetSim * 100.0);
            }
        }

        if ($left->postalCode !== '' && $right->postalCode !== '') {
            $zipSim = $left->postalCode === $right->postalCode ? 1.0 : 0.0;
            $weightedSum += $zipSim * 0.25;
            $availableWeight += 0.25;
            if ($zipSim === 1.0) {
                $matchedParts[] = 'postal exact';
            }
        }

        if ($left->city !== '' && $right->city !== '') {
            $citySim = StringSimilarity::levenshteinRatio($left->city, $right->city);
            $weightedSum += $citySim * 0.15;
            $availableWeight += 0.15;
            if ($citySim >= 0.80) {
                $matchedParts[] = 'city match';
            }
        }

        if ($left->state !== '' && $right->state !== '') {
            $stateSim = $left->state === $right->state ? 1.0 : 0.0;
            $weightedSum += $stateSim * 0.10;
            $availableWeight += 0.10;
            if ($stateSim === 1.0) {
                $matchedParts[] = 'state match';
            }
        }

        if ($availableWeight <= 0.0) {
            return null;
        }

        $sim = $weightedSum / $availableWeight;
        // Require either street match or postal+city match to avoid matching solely on state/country
        if ($sim < 0.60 || $matchedParts === []) {
            return null;
        }

        return new ScoreBreakdownItem(
            criterion: 'address',
            label: 'Mailing / Billing Address',
            points: $weight * $sim,
            maxPoints: $weight,
            similarity: $sim,
            reason: 'Address match: ' . implode(', ', $matchedParts),
        );
    }
}
