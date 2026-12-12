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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Strategy\SqlServer;

/** Compare an expected ordinate with SQL Server's big-endian binary(8) projection. */
final class Binary64
{
    /**
     * Only the text constructor can turn a negative zero into a positive zero.
     *
     * @param float  $expected authored coordinate
     * @param string $actual   eight bytes returned by SQL
     * @param string $route    selected write format or independent SQL witness
     */
    public static function matches(float $expected, string $actual, string $route): bool
    {
        $bits = pack('E', $expected);

        return $bits === $actual || ('T' === $route && pack('E', -0.0) === $bits && pack('E', 0.0) === $actual);
    }
}
