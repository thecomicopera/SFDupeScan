<?php

declare(strict_types=1);

namespace SfDupeScan\Engine;

use NoDiscard;
use SfDupeScan\Domain\ConfidenceLevel;
use SfDupeScan\Domain\DuplicateCluster;
use SfDupeScan\Domain\DuplicatePair;
use SfDupeScan\Domain\IndexedRecord;

/**
 * Groups flagged duplicate pairs into connected duplicate clusters via Disjoint Set Union (Union-Find)
 * and selects a suggested survivorship/master record per cluster.
 */
final readonly class ClusterBuilder
{
    /**
     * @param list<DuplicatePair> $pairs
     * @return list<DuplicateCluster>
     */
    #[NoDiscard]
    public function build(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }

        /** @var array<int, int> $parent */
        $parent = [];
        /** @var array<int, IndexedRecord> $recordsByRow */
        $recordsByRow = [];

        $find = static function (int $x) use (&$parent, &$find): int {
            if (!isset($parent[$x])) {
                $parent[$x] = $x;
            }
            if ($parent[$x] !== $x) {
                $parent[$x] = $find($parent[$x]);
            }

            return $parent[$x];
        };

        $union = static function (int $a, int $b) use (&$parent, $find): void {
            $rootA = $find($a);
            $rootB = $find($b);
            if ($rootA !== $rootB) {
                if ($rootA < $rootB) {
                    $parent[$rootB] = $rootA;
                } else {
                    $parent[$rootA] = $rootB;
                }
            }
        };

        foreach ($pairs as $pair) {
            $leftRow = $pair->left->rowNumber;
            $rightRow = $pair->right->rowNumber;
            $recordsByRow[$leftRow] = $pair->left;
            $recordsByRow[$rightRow] = $pair->right;
            $union($leftRow, $rightRow);
        }

        /** @var array<int, list<IndexedRecord>> $clusterRecords */
        $clusterRecords = [];
        foreach ($recordsByRow as $row => $record) {
            $root = $find($row);
            $clusterRecords[$root][] = $record;
        }

        /** @var array<int, list<DuplicatePair>> $clusterPairs */
        $clusterPairs = [];
        foreach ($pairs as $pair) {
            $root = $find($pair->left->rowNumber);
            $clusterPairs[$root][] = $pair;
        }

        $clusters = [];
        foreach ($clusterRecords as $root => $members) {
            usort($members, static fn (IndexedRecord $a, IndexedRecord $b): int => $a->rowNumber <=> $b->rowNumber);
            $memberPairs = $clusterPairs[$root] ?? [];

            $maxScore = 0.0;
            $scoreSum = 0.0;
            $bestConfidence = ConfidenceLevel::None;

            foreach ($memberPairs as $p) {
                if ($p->score > $maxScore) {
                    $maxScore = $p->score;
                }
                if ($p->confidence->rank() > $bestConfidence->rank()) {
                    $bestConfidence = $p->confidence;
                }
                $scoreSum += $p->score;
            }

            $avgScore = $memberPairs !== [] ? $scoreSum / count($memberPairs) : 0.0;
            $masterRow = $this->pickSuggestedMaster($members);

            $clusters[] = new DuplicateCluster(
                clusterId: 0, // assigned sequentially after sorting
                records: $members,
                pairs: $memberPairs,
                maxScore: $maxScore,
                averageScore: $avgScore,
                confidence: $bestConfidence,
                suggestedMasterRow: $masterRow,
            );
        }

        // Sort clusters by max score desc, then cluster size desc
        usort($clusters, static function (DuplicateCluster $a, DuplicateCluster $b): int {
            $scoreCmp = $b->maxScore <=> $a->maxScore;
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            return count($b->records) <=> count($a->records);
        });

        // Assign 1-based sequential cluster IDs
        $numbered = [];
        foreach ($clusters as $idx => $cluster) {
            $numbered[] = new DuplicateCluster(
                clusterId: $idx + 1,
                records: $cluster->records,
                pairs: $cluster->pairs,
                maxScore: $cluster->maxScore,
                averageScore: $cluster->averageScore,
                confidence: $cluster->confidence,
                suggestedMasterRow: $cluster->suggestedMasterRow,
            );
        }

        return $numbered;
    }

    /**
     * Suggest the most complete record with a valid Salesforce ID as the master record.
     *
     * @param list<IndexedRecord> $members
     */
    private function pickSuggestedMaster(array $members): int
    {
        $best = $members[0];
        $bestRank = -1;

        foreach ($members as $record) {
            $rank = $record->nonEmptyFieldCount * 10;
            if ($record->canonicalId18 !== null) {
                $rank += 25;
            }
            if ($record->normalizedEmail?->isValidSyntax === true) {
                $rank += 10;
            }
            if ($record->normalizedPhone !== '') {
                $rank += 5;
            }

            if ($rank > $bestRank || ($rank === $bestRank && $record->rowNumber < $best->rowNumber)) {
                $bestRank = $rank;
                $best = $record;
            }
        }

        return $best->rowNumber;
    }
}
