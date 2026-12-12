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
use LongitudeOne\SpatialDecoder\Decoder;
use LongitudeOne\SpatialDecoder\Strategy as Read;
use UnexpectedValueException as InvalidFixture;

/** Select explicit format pairs, without changing their input or output. */
final class DecoderStrategies
{
    /**
     * Select the configured public decoder.
     *
     * @param string           $strategy strategy name
     * @param SpatialModelEnum $family   output spatial family
     * @param bool             $mutable  output mutability
     */
    public static function decoder(string $strategy, SpatialModelEnum $family, bool $mutable): Decoder
    {
        $options = ['mode' => $family, 'mutable' => $mutable];

        return new Decoder(match ($strategy) {
            'Wkt' => new Read\WktDecoderStrategy($options),
            'Ewkt' => new Read\EwktDecoderStrategy($options),
            'Wkb' => new Read\WkbDecoderStrategy($options),
            'Ewkb' => new Read\EwkbDecoderStrategy($options),
            'MySQL' => new Read\MySQLDecoderStrategy($options),
            'MariaDB' => new Read\MariaDbDecoderStrategy($options),
            default => throw new InvalidFixture($strategy),
        });
    }

    /**
     * Select the native SQL Server binary reader for the column type.
     *
     * @param SpatialModelEnum $family  SQL native type
     * @param bool             $mutable PHP representation
     */
    public static function sqlServer(SpatialModelEnum $family, bool $mutable): Read\StringDecoderStrategyInterface
    {
        $options = ['mutable' => $mutable];

        return $family->isGeography() ? new Read\SqlServerGeographyDecoderStrategy($options) : new Read\SqlServerGeometryDecoderStrategy($options);
    }
}
