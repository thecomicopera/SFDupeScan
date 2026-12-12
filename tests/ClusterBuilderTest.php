<?php

declare(strict_types=1);

namespace SfDupeScan\Tests;

use PHPUnit\Framework\TestCase;
use SfDupeScan\Domain\Address;
use SfDupeScan\Domain\ConfidenceLevel;
use SfDupeScan\Domain\DuplicatePair;
use SfDupeScan\Domain\IndexedRecord;
use SfDupeScan\Engine\ClusterBuilder;

final class ClusterBuilderTest extends TestCase
{
    public function testBuildsConnectedClustersAndSelectsMostCompleteMaster(): void
    {
        $rec2 = $this->makeRecord(2, '00Q5f00000A1b2CEAR', 12);
        $rec3 = $this->makeRecord(3, null, 5);
        $rec4 = $this->makeRecord(4, '00Q5f00000A1b2DEAR', 8);

        $pairAB = new DuplicatePair($rec2, $rec3, 92.0, ConfidenceLevel::High, [], ['email:a@b.com']);
        $pairBC = new DuplicatePair($rec3, $rec4, 74.0, ConfidenceLevel::Medium, [], ['phone7:5550192']);

        $clusters = (new ClusterBuilder())->build([$pairAB, $pairBC]);

        self::assertCount(1, $clusters);
        self::assertSame(1, $clusters[0]->clusterId);
        self::assertCount(3, $clusters[0]->records);
        self::assertSame(92.0, $clusters[0]->maxScore);
        self::assertSame(ConfidenceLevel::High, $clusters[0]->confidence);
        self::assertSame(2, $clusters[0]->suggestedMasterRow);
    }

    private function makeRecord(int $row, ?string $canonicalId, int $nonEmptyCount): IndexedRecord
    {
        return new IndexedRecord(
            rowNumber: $row,
            rawId: $canonicalId ?? '',
            canonicalId18: $canonicalId,
            rawFullName: 'Row ' . $row,
            normalizedFullName: 'row ' . $row,
            normalizedFirstName: 'row',
            normalizedLastName: (string) $row,
            rawCompany: 'Acme',
            normalizedCompany: 'acme',
            rawEmail: '',
            normalizedEmail: null,
            rawWebsite: '',
            websiteDomain: '',
            rawPhone: '',
            normalizedPhone: '',
            rawMobilePhone: '',
            normalizedMobilePhone: '',
            rawAddress: new Address(),
            normalizedAddress: new Address(),
            customFields: [],
            displayFields: [],
            blockingKeys: [],
            nonEmptyFieldCount: $nonEmptyCount,
        );
    }
}
