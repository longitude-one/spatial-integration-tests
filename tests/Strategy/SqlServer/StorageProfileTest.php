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
use LongitudeOne\SpatialDecoder\Exception\InvalidArgumentException as InvalidNativeValue;
use LongitudeOne\SpatialEncoder\Exception\UnsupportedDimensionException;
use LongitudeOne\SpatialEncoder\Exception\UnsupportedGeometryStructureException;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Node;
use LongitudeOne\SpatialTypes\Types\Dimension3m\Geometry\LineStringImmutable as MeasuredLine;
use LongitudeOne\SpatialTypes\Types\Dimension3m\Geometry\PointImmutable as MeasuredPoint;
use PDOException as SqlException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** A successful constructor alone cannot certify validity or V1 eligibility. */
#[Group('sqlserver')]
final class StorageProfileTest extends TestCase
{
    /** @return iterable<string, array{SpatialModelEnum, Node, string, bool, int}> */
    public static function boundaries(): iterable
    {
        foreach (SpatialModelEnum::cases() as $family) {
            yield $family->name.' overlap' => [
                $family, self::line([[0, 0], [3, 0], [2, 0]]), 'LINESTRING (0 0, 3 0, 2 0)', false, $family->isGeometry() ? 1 : 2,
            ];
            yield $family->name.' point crossing' => [
                $family, self::line([[0, 0], [2, 2], [0, 2], [2, 0]]), 'LINESTRING (0 0, 2 2, 0 2, 2 0)', true, 1,
            ];
        }
        yield 'near antipodes' => [
            SpatialModelEnum::GEOGRAPHY, self::line([[0, 0], [179.99999, 0]]), 'LINESTRING (0 0, 179.99999 0)', true, 2,
        ];
        yield 'small geographic interior' => [
            SpatialModelEnum::GEOGRAPHY,
            new Node('POLYGON', 'XY', 4326, [], [self::line([[2, 48], [4, 48], [4, 50], [2, 50], [2, 48]])]),
            'POLYGON ((2 48, 4 48, 4 50, 2 50, 2 48))', true, 1,
        ];
        yield 'geographic complement' => [
            SpatialModelEnum::GEOGRAPHY,
            new Node('POLYGON', 'XY', 4326, [], [self::line([[2, 48], [2, 50], [4, 50], [4, 48], [2, 48]])]),
            'POLYGON ((2 48, 2 50, 4 50, 4 48, 2 48))', true, 2,
        ];
    }

    /**
     * Construct an XY line independently of the SQL witness.
     *
     * @param list<array{float, float}> $positions ordered XY vertices
     */
    private static function line(array $positions): Node
    {
        $points = array_map(static fn (array $position): Node => new Node('POINT', 'XY', 4326, [(float) $position[0], (float) $position[1]], []), $positions);

        return new Node('LINESTRING', 'XY', 4326, [], $points);
    }

    /** The Geography constructor itself rejects an exact antipodal edge. */
    public function testAntipodalEdge(): void
    {
        $database = NativeConnection::connect();
        $family = SpatialModelEnum::GEOGRAPHY;
        $parameter = SpatialParameter::encode(self::line([[0, 0], [180, 0]])->build($family, false));
        self::assertIsString($parameter);
        $this->expectException(SqlException::class);
        $this->expectExceptionMessageMatches('/24206/');
        $database->snapshot($family, SpatialParameter::SOURCE, [$parameter]);
    }

    /** A missing line vertex is not an empty collection member. */
    public function testEmptyVertex(): void
    {
        $line = new Node('LINESTRING', 'XY', 4326, [], [
            new Node('POINT', 'XY', 4326, [2.0, 48.0], []),
            new Node('POINT', 'XY', 4326, [], []),
        ]);
        $value = $line->build(SpatialModelEnum::GEOMETRY, false);
        $this->expectException(UnsupportedGeometryStructureException::class);
        SpatialParameter::encode($value);
    }

    /** A missing declared measure must not be packed as zero. */
    public function testMissingMeasure(): void
    {
        $line = new MeasuredLine([new MeasuredPoint(2, 48, 59, 4326), new MeasuredPoint(3, 49, null, 4326)], 4326);
        $this->expectException(UnsupportedDimensionException::class);
        SpatialParameter::encode($line);
    }

    /**
     * Compare the WKB write to independent SQL text and check both acceptance conditions.
     *
     * @param SpatialModelEnum $family  SQL column type
     * @param Node             $graph   authored input
     * @param string           $wkt     independent SQL witness
     * @param bool             $valid   expected STIsValid
     * @param int              $version expected native serialization version
     */
    #[DataProvider('boundaries')]
    public function testStorageProfile(SpatialModelEnum $family, Node $graph, string $wkt, bool $valid, int $version): void
    {
        $database = NativeConnection::connect();
        $input = $graph->build($family, false);
        $parameter = SpatialParameter::encode($input);
        self::assertIsString($parameter);
        self::assertStringStartsWith('B4326;', $parameter);
        $stored = $database->snapshot($family, SpatialParameter::SOURCE, [$parameter]);
        self::assertSame($database->snapshot($family, NativeConnection::REFERENCE, [$wkt, 4326]), $stored);
        self::assertSame($valid, $stored['valid']);
        $bytes = $stored['bytes'];
        self::assertIsString($bytes);
        self::assertSame($version, \ord($bytes[4]));
        if (!$valid || 1 !== $version) {
            $this->expectException(InvalidNativeValue::class);
        }

        $decoded = DecoderStrategies::sqlServer($family, false)->decode($bytes);
        self::assertEquals($input, $decoded);
        if ('POLYGON' === $graph->type) {
            $query = 'SELECT value.STArea() AS area FROM input';
            $area = $database->row($family, SpatialParameter::SOURCE, $query, [$parameter]);
            self::assertSame($database->row($family, NativeConnection::REFERENCE, $query, [$wkt, 4326]), $area);
            self::assertIsNumeric($area['area']);
            self::assertGreaterThan(0, (float) $area['area']);
        }
    }
}
