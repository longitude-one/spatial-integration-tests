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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Strategy\Wkt;

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Scenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Published WKT spelling and independently authored local encoder expectations. */
final class OfficialExamplesTest extends TestCase
{
    /** @return iterable<string, array{Scenario}> */
    public static function scenarios(): iterable
    {
        return Scenario::officialCases('Wkt');
    }

    /**
     * Keep official input spelling separate from the explicit local output oracle.
     *
     * @param Scenario $scenario published WKT and independently authored graph
     */
    #[DataProvider('scenarios')]
    public function testOfficialExample(Scenario $scenario): void
    {
        foreach (SpatialModelEnum::cases() as $family) {
            foreach ([false, true] as $mutable) {
                $message = $scenario->identifier.' / Wkt / '.$family->name.' / mutable='.(int) $mutable.' / '.$scenario->source;
                $expected = $scenario->graph->build($family, $mutable);
                $decoder = DecoderStrategies::decoder('Wkt', $family, $mutable);
                self::assertEquals($expected, $decoder->decode($scenario->data), $message.' / published literal');
                $encoded = EncoderStrategies::encoder('Wkt')->encode($expected);
                self::assertSame($scenario->wkt, $encoded, $message.' / local canonical expectation');
                self::assertEquals($expected, $decoder->decode($encoded), $message.' / object round trip');
                self::assertSame($scenario->wkt, EncoderStrategies::encoder('Wkt')->encode($decoder->decode($scenario->wkt)), $message.' / canonical data round trip');
            }
        }
    }
}
