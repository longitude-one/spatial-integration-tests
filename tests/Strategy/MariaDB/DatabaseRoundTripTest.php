<?php

/*
 * This file is part of the LongitudeOne Spatial project.
 *
 * Copyright (c) 2026 Alexandre Tranchant <alexandre.tranchant@gmail.com>
 *
 * See LICENSE for copyright and license information.
 *
 */

declare(strict_types=1);

namespace LongitudeOne\SpatialIntegrationTests\Tests\Strategy\MariaDB;

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\MariaDBConnection;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Scenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verify the raw bytes in both directions against an independent MariaDB 11.8 reference. */
final class DatabaseRoundTripTest extends TestCase
{
    /** @return iterable<string, array{Scenario}> */
    public static function scenarios(): iterable
    {
        return Scenario::cases('MySQL');
    }

    /**
     * Read a server-built geometry and store the bytes produced by PHP.
     *
     * @param Scenario $scenario shared XY fixture with independent WKT, SRID and graph
     */
    #[DataProvider('scenarios')]
    public function testDatabaseRoundTrip(Scenario $scenario): void
    {
        $database = new MariaDBConnection($scenario->identifier);
        $reference = $database->storeFromWkt($scenario->wkt, $scenario->graph->srid);
        $message = $scenario->identifier.' / MariaDB / '.$scenario->source;
        self::assertSame($scenario->graph->srid, $reference['srid'], $message.' / SQL reference SRID');
        self::assertSame($scenario->data, $reference['bytes'], $message.' / SQL reference bytes');
        $encoder = EncoderStrategies::encoder('MariaDB');

        foreach (SpatialModelEnum::cases() as $family) {
            foreach ([false, true] as $mutable) {
                $configuration = $message.' / '.$family->name.' / mutable='.(int) $mutable;
                $expected = $scenario->graph->build($family, $mutable);
                $decoder = DecoderStrategies::decoder('MariaDB', $family, $mutable);
                $decoded = $decoder->decode($reference['bytes']);
                self::assertEquals($expected, $decoded, $configuration.' / decoded SQL reference graph');
                self::assertSame($reference['srid'], $decoded->getSrid(), $configuration.' / decoded SQL reference SRID');
                self::assertSame($reference['bytes'], $encoder->encode($decoded), $configuration.' / data round-trip bytes');
                $bytes = $encoder->encode($expected);
                self::assertSame($reference['bytes'], $bytes, $configuration.' / encoded graph bytes');
                $stored = $database->storeRaw($bytes);
                self::assertSame($bytes, $stored['bytes'], $configuration.' / stored column bytes');
                self::assertSame($reference['srid'], $stored['srid'], $configuration.' / stored column SRID');
                $roundTrip = $decoder->decode($stored['bytes']);
                self::assertEquals($expected, $roundTrip, $configuration.' / database round-trip graph');
                self::assertSame($stored['srid'], $roundTrip->getSrid(), $configuration.' / database round-trip SRID');
            }
        }
    }
}
