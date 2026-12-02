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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Strategy\MySQL;

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\MySQLConnection;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Scenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Direct object → encoder → data → decoder equality for MySQL. */
final class ObjectRoundTripTest extends TestCase
{
    /** @return iterable<string, array{Scenario}> */
    public static function scenarios(): iterable
    {
        return Scenario::cases('MySQL');
    }

    /**
     * Check every jointly supported decoder output configuration.
     *
     * @param Scenario $scenario independent explicit graph used to construct the initial object
     */
    #[DataProvider('scenarios')]
    public function testObjectRoundTrip(Scenario $scenario): void
    {
        self::assertSame($scenario->data, MySQLConnection::fromWkb($scenario), $scenario->identifier.' / live MySQL oracle');
        foreach (SpatialModelEnum::cases() as $family) {
            foreach ([false, true] as $mutable) {
                $message = $scenario->identifier.' / MySQL / '.$family->name.' / mutable='.(int) $mutable.' / '.$scenario->source;
                $initial = $scenario->graph->build($family, $mutable);
                $data = EncoderStrategies::encoder('MySQL')->encode($initial);
                self::assertSame($scenario->data, $data, $message.' / independent representation');
                self::assertIsString($data);
                $actual = DecoderStrategies::decoder('MySQL', $family, $mutable)->decode($data);
                self::assertEquals($initial, $actual, $message);
            }
        }
    }
}
