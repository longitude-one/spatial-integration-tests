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

namespace LongitudeOne\SpatialIntegrationTests\Tests;

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Scenario;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Prove that the unchanged assertion detects an altered encoder result. */
final class DataMutationDetectionTest extends TestCase
{
    /** @return iterable<string, array{string, Scenario}> */
    public static function strategies(): iterable
    {
        foreach (['Wkt', 'Ewkt', 'Wkb', 'Ewkb', 'MySQL'] as $strategy) {
            foreach (Scenario::cases($strategy) as [$scenario]) {
                yield $strategy => [$strategy, $scenario];
                break;
            }
        }
    }

    /**
     * Append one byte after the real round trip, without changing the assertion.
     *
     * @param string   $strategy named format
     * @param Scenario $scenario explicit corpus input
     */
    #[DataProvider('strategies')]
    public function testAlteredOutputIsDetected(string $strategy, Scenario $scenario): void
    {
        $decoded = DecoderStrategies::decoder($strategy, SpatialModelEnum::GEOMETRY, false)->decode($scenario->data);
        $actual = EncoderStrategies::encoder($strategy)->encode($decoded);
        self::assertSame($scenario->data, $actual);
        self::assertIsString($actual);
        $this->expectException(AssertionFailedError::class);
        self::assertSame($scenario->data, $actual."\0", $strategy.' deliberate output mutation');
    }
}
