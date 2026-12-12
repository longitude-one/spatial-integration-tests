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

use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Node;
use LongitudeOne\SpatialTypes\Interfaces\CollectionInterface;
use LongitudeOne\SpatialTypes\Interfaces\PointInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The exception for the server's WKT parser is directional and confined to signed zero. */
#[Group('sqlserver')]
final class SignedZeroTest extends TestCase
{
    /**
     * An accepted server sign change never grants the PHP decoder the same latitude.
     *
     * @param NativeConnection $database open driver session
     * @param SpatialModelEnum $family   column family
     * @param string           $route    write format
     * @param string           $payload  raw native bytes or one tagged parameter
     */
    private static function assertResult(NativeConnection $database, SpatialModelEnum $family, string $route, string $payload): void
    {
        $horizontal = $family->isGeometry() ? 'p.STX' : 'p.Long';
        $vertical = $family->isGeometry() ? 'p.STY' : 'p.Lat';
        $row = $database->row(
            $family,
            'N' === $route ? NativeConnection::RAW : SpatialParameter::SOURCE,
            "SELECT CAST({$horizontal} AS binary(8)) AS x, CAST({$vertical} AS binary(8)) AS y,
                CAST(p.Z AS binary(8)) AS z, CAST(p.M AS binary(8)) AS m, CAST(value AS varbinary(max)) AS bytes
                FROM input CROSS APPLY (SELECT value.STPointN(1) AS p) AS pt",
            'N' === $route ? [] : [$payload],
            'N' === $route ? $payload : null
        );
        self::assertIsString($row['bytes']);
        $decoded = DecoderStrategies::sqlServer($family, false)->decode($row['bytes']);
        if ('T' === $route) {
            self::assertInstanceOf(CollectionInterface::class, $decoded);
            self::assertSame([], $decoded->getElements()[0]->toArray());
            $decoded = $decoded->getElements()[1];
        }
        self::assertInstanceOf(PointInterface::class, $decoded);
        $coordinates = $decoded->toArray();
        foreach (['x' => -0.0, 'y' => 48.00000000000001, 'z' => -0.0, 'm' => 0.0] as $axis => $expected) {
            $ordinate = array_shift($coordinates);
            self::assertIsFloat($ordinate);
            self::assertIsString($row[$axis]);
            self::assertTrue(Binary64::matches($expected, $row[$axis], $route), $axis);
            self::assertSame($row[$axis], pack('E', $ordinate), $axis);
        }
    }

    /** A reversed sign change, a binary sign change or a one-bit difference must fail. */
    public function testComparisonPolicy(): void
    {
        self::assertTrue(Binary64::matches(-0.0, pack('E', 0.0), 'T'));
        self::assertTrue(Binary64::matches(-0.0, pack('E', -0.0), 'T'));
        self::assertFalse(Binary64::matches(0.0, pack('E', -0.0), 'T'));
        self::assertFalse(Binary64::matches(-0.0, pack('E', 0.0), 'N'));
        self::assertFalse(Binary64::matches(-0.0, pack('E', 0.0), 'B'));
        self::assertFalse(Binary64::matches(48.00000000000001, pack('E', 48.0), 'T'));
    }

    /** Compare X, Y, Z and M in SQL and PHP, including one value adjacent to 48. */
    public function testRoundTrips(): void
    {
        $database = NativeConnection::connect();
        $point = new Node('POINT', 'XYZM', 4326, [-0.0, 48.00000000000001, -0.0, 0.0], []);
        $mixed = new Node('GEOMETRYCOLLECTION', 'XYZM', 4326, [], [new Node('POINT', 'XYZM', 4326, [], []), $point]);
        foreach (SpatialModelEnum::cases() as $family) {
            $input = $point->build($family, false);
            $native = EncoderStrategies::sqlServer($family)->encode($input);
            $binary = SpatialParameter::encode($input);
            $text = SpatialParameter::encode($mixed->build($family, false));
            self::assertIsString($binary);
            self::assertStringStartsWith('B4326;', $binary);
            self::assertSame('T4326;GEOMETRYCOLLECTION (POINT EMPTY, POINT (-0 48.00000000000001 -0 0))', $text);

            // The raw native Point is a byte-preservation control outside the selector.
            self::assertResult($database, $family, 'N', $native);
            self::assertResult($database, $family, 'B', $binary);
            self::assertResult($database, $family, 'T', $text);
        }
    }
}
