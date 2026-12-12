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

use LongitudeOne\Core\Enum\CoordinateDimensionEnum;
use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialEncoder\Exception\UnsupportedGeometryStructureException;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialTypes\Builder\SpatialBuilder;
use PDOException as SqlException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Exercise native spatial columns and the SQL Server SRID contract. */
#[Group('sqlserver')]
final class NativePersistenceTest extends TestCase
{
    /** @return iterable<string, array{SpatialModelEnum, int}> */
    public static function storageSrids(): iterable
    {
        yield 'Geometry zero' => [SpatialModelEnum::GEOMETRY, 0];
        yield 'Geometry WGS 84' => [SpatialModelEnum::GEOMETRY, 4326];
        yield 'Geometry Lambert-93' => [SpatialModelEnum::GEOMETRY, 2154];
        yield 'Geography WGS 84' => [SpatialModelEnum::GEOGRAPHY, 4326];
        yield 'Geography NAD83' => [SpatialModelEnum::GEOGRAPHY, 4269];
    }

    /**
     * Verify a reloaded value against raw bytes, direct SQL SRID and the authored graph.
     *
     * @param NativeConnection $database open table session
     * @param SpatialModelEnum $family   SQL native type
     * @param string           $source   spatial column query
     * @param NativeCase       $case     expected object
     * @param string           $bytes    expected bytes
     */
    private static function assertStored(NativeConnection $database, SpatialModelEnum $family, string $source, NativeCase $case, string $bytes): void
    {
        $stored = $database->snapshot($family, $source);
        self::assertSame($case->graph->srid, $stored['srid']);
        self::assertSame($case->wkt, $stored['wkt']);
        self::assertSame($bytes, $stored['bytes']);
        self::assertSame(\strlen($bytes), $stored['length']);
        self::assertEquals($case->graph->build($family, false), DecoderStrategies::sqlServer($family, false)->decode($bytes));
    }

    /**
     * SQL and PHP choose their respective default references from their public entry points.
     */
    public function testAbsentSrid(): void
    {
        $database = NativeConnection::connect();
        foreach (SpatialModelEnum::cases() as $family) {
            $default = $database->snapshot($family, 'SELECT {type}::Parse(?) AS value', ['POINT (2 48)']);
            self::assertSame($family->isGeometry() ? 0 : 4326, $default['srid']);
        }
        $point = SpatialBuilder::create()->family(SpatialModelEnum::GEOMETRY)->point(2, 48);
        $bytes = EncoderStrategies::sqlServer(SpatialModelEnum::GEOMETRY)->encode($point);
        self::assertSame(0, $database->snapshot(SpatialModelEnum::GEOMETRY, NativeConnection::RAW, bytes: $bytes)['srid']);
        $this->expectException(UnsupportedGeometryStructureException::class);
        EncoderStrategies::sqlServer(SpatialModelEnum::GEOGRAPHY)->encode(SpatialBuilder::create()->family(SpatialModelEnum::GEOGRAPHY)->point(2, 48));
    }

    /**
     * Exercise insert, reload, update and SQL NULL on real spatial columns.
     *
     * @param SpatialModelEnum $family SQL native type
     * @param int              $srid   explicit spatial reference
     */
    #[DataProvider('storageSrids')]
    public function testSpatialColumn(SpatialModelEnum $family, int $srid): void
    {
        $database = NativeConnection::connect();
        $database->direct('CREATE TABLE #native_spatial (geometry_value geometry NULL, geography_value geography NULL)');
        $source = 'SELECT {type}_value AS value FROM #native_spatial';
        try {
            $initial = NativeCase::point(2, 48, CoordinateDimensionEnum::XY, $srid);
            $updated = NativeCase::point(3, 49, CoordinateDimensionEnum::XYZM, $srid);
            $first = EncoderStrategies::sqlServer($family)->encode($initial->graph->build($family, false));
            $second = EncoderStrategies::sqlServer($family)->encode($updated->graph->build($family, false));
            $database->execute($family, 'INSERT INTO #native_spatial ({type}_value) VALUES (CAST(? AS {type}))', bytes: $first);
            self::assertStored($database, $family, $source, $initial, $first);
            $database->execute($family, 'UPDATE #native_spatial SET {type}_value = CAST(? AS {type})', bytes: $second);
            self::assertStored($database, $family, $source, $updated, $second);
            $database->execute($family, 'UPDATE #native_spatial SET {type}_value = NULL');
            self::assertSame(
                ['srid' => null, 'wkt' => null, 'valid' => null, 'bytes' => null, 'length' => null, 'hex' => null],
                $database->snapshot($family, $source)
            );
        } finally {
            $database->direct('DROP TABLE #native_spatial');
        }
    }

    /**
     * Catalog-incompatible Geography SRIDs are rejected by both PHP and SQL Server.
     */
    public function testUnsupportedGeographySrid(): void
    {
        $database = NativeConnection::connect();
        $family = SpatialModelEnum::GEOGRAPHY;
        try {
            $database->snapshot($family, NativeConnection::REFERENCE, ['POINT (2 48)', 2154]);
            self::fail('SQL Server accepted unsupported Geography SRID 2154.');
        } catch (SqlException $exception) {
            self::assertStringContainsString('24204', $exception->getMessage());
        }
        $this->expectException(UnsupportedGeometryStructureException::class);
        EncoderStrategies::sqlServer($family)->encode(NativeCase::point(2, 48, CoordinateDimensionEnum::XY, 2154)->graph->build($family, false));
    }
}
