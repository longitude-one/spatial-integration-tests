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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Support;

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialEncoder\Encoder;
use LongitudeOne\SpatialEncoder\Strategy as Write;
use UnexpectedValueException as InvalidFixture;

/** Select the named public encoder strategy. */
final class EncoderStrategies
{
    /**
     * Select the public encoder; these strategies expose no output options.
     *
     * @param string $strategy strategy name
     */
    public static function encoder(string $strategy): Encoder
    {
        return new Encoder(match ($strategy) {
            'Wkt' => new Write\WktTextStrategy(),
            'Ewkt' => new Write\EwktTextStrategy(),
            'Wkb' => new Write\WkbBinaryStrategy(),
            'Ewkb' => new Write\EwkbBinaryStrategy(),
            'MySQL' => new Write\MySQLBinaryStrategy(),
            'MariaDB' => new Write\MariaDbEncoderStrategy(),
            default => throw new InvalidFixture($strategy),
        });
    }

    /**
     * Select the native SQL Server binary writer for the column type.
     *
     * @param SpatialModelEnum $family SQL native type
     */
    public static function sqlServer(SpatialModelEnum $family): Write\SqlServerGeographyEncoderStrategy|Write\SqlServerGeometryEncoderStrategy
    {
        return $family->isGeography() ? new Write\SqlServerGeographyEncoderStrategy() : new Write\SqlServerGeometryEncoderStrategy();
    }
}
