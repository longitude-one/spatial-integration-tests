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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Strategy\Ewkb;

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Scenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exact data → decoder → object → encoder equality for Ewkb. */
final class DataRoundTripTest extends TestCase
{
    /** @return iterable<string, array{Scenario}> */
    public static function scenarios(): iterable
    {
        return Scenario::cases('Ewkb');
    }

    /**
     * Check every jointly supported decoder output configuration.
     *
     * @param Scenario $scenario explicit, independently sourced input
     */
    #[DataProvider('scenarios')]
    public function testDataRoundTrip(Scenario $scenario): void
    {
        foreach (SpatialModelEnum::cases() as $family) {
            foreach ([false, true] as $mutable) {
                $message = $scenario->identifier.' / Ewkb / '.$family->name.' / mutable='.(int) $mutable.' / '.$scenario->source;
                $decoded = DecoderStrategies::decoder('Ewkb', $family, $mutable)->decode($scenario->data);
                self::assertEquals($scenario->graph->build($family, $mutable), $decoded, $message.' / independent graph');
                self::assertSame($scenario->data, EncoderStrategies::encoder('Ewkb')->encode($decoded), $message);
            }
        }
    }
}
