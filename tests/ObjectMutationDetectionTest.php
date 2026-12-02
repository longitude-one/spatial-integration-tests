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
use LongitudeOne\SpatialTypes\Interfaces\MutablePointInterface;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Prove that direct object equality detects an altered decoded coordinate. */
final class ObjectMutationDetectionTest extends TestCase
{
    /** @return iterable<string, array{string, Scenario}> */
    public static function strategies(): iterable
    {
        foreach (['Wkt', 'Ewkt', 'Wkb', 'Ewkb', 'MySQL'] as $strategy) {
            foreach (Scenario::cases($strategy) as [$scenario]) {
                if ('POINT' === $scenario->graph->type && [] !== $scenario->graph->coordinates) {
                    yield $strategy => [$strategy, $scenario];
                    break;
                }
            }
        }
    }

    /**
     * Mutate the returned object without changing the original equality contract.
     *
     * @param string   $strategy named format
     * @param Scenario $scenario independently constructed point
     */
    #[DataProvider('strategies')]
    public function testAlteredObjectIsDetected(string $strategy, Scenario $scenario): void
    {
        $initial = $scenario->graph->build(SpatialModelEnum::GEOMETRY, true);
        $data = EncoderStrategies::encoder($strategy)->encode($initial);
        self::assertIsString($data);
        $actual = DecoderStrategies::decoder($strategy, SpatialModelEnum::GEOMETRY, true)->decode($data);
        self::assertEquals($initial, $actual);
        self::assertInstanceOf(MutablePointInterface::class, $actual);
        $coordinate = $actual->getX();
        self::assertNotNull($coordinate);
        $actual->setX($coordinate + 1.0);
        $this->expectException(AssertionFailedError::class);
        self::assertEquals($initial, $actual, $strategy.' deliberate object mutation');
    }
}
