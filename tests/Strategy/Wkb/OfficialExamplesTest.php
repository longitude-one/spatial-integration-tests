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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Strategy\Wkb;

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Scenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exact published bytes provide an oracle outside both libraries. */
final class OfficialExamplesTest extends TestCase
{
    /** @return iterable<string, array{Scenario}> */
    public static function ndrScenarios(): iterable
    {
        return Scenario::officialCases('Wkb');
    }

    /** @return iterable<string, array{Scenario}> */
    public static function xdrScenarios(): iterable
    {
        return Scenario::officialCases('WkbXdr');
    }

    /**
     * Compare both directions with the published NDR bytes and authored graph.
     *
     * @param Scenario $scenario official bytes and independent graph
     */
    #[DataProvider('ndrScenarios')]
    public function testOfficialNdrExample(Scenario $scenario): void
    {
        foreach (SpatialModelEnum::cases() as $family) {
            foreach ([false, true] as $mutable) {
                $message = $scenario->identifier.' / Wkb NDR / '.$family->name.' / mutable='.(int) $mutable.' / '.$scenario->source;
                $expected = $scenario->graph->build($family, $mutable);
                $decoder = DecoderStrategies::decoder('Wkb', $family, $mutable);
                $encoder = EncoderStrategies::encoder('Wkb');
                $decoded = $decoder->decode($scenario->data);
                self::assertEquals($expected, $decoded, $message.' / published bytes');
                self::assertSame($scenario->data, $encoder->encode($expected), $message.' / independent encoder oracle');
                self::assertSame($scenario->data, $encoder->encode($decoded), $message.' / data round trip');
                self::assertEquals($expected, $decoder->decode($encoder->encode($expected)), $message.' / object round trip');
            }
        }
    }

    /**
     * XDR is a decoding-only capability of the locked component pair.
     *
     * @param Scenario $scenario official big-endian bytes and independent graph
     */
    #[DataProvider('xdrScenarios')]
    public function testOfficialXdrDecoding(Scenario $scenario): void
    {
        foreach (SpatialModelEnum::cases() as $family) {
            foreach ([false, true] as $mutable) {
                $message = $scenario->identifier.' / Wkb XDR / '.$family->name.' / mutable='.(int) $mutable.' / '.$scenario->source;
                self::assertEquals($scenario->graph->build($family, $mutable), DecoderStrategies::decoder('Wkb', $family, $mutable)->decode($scenario->data), $message);
            }
        }
    }
}
