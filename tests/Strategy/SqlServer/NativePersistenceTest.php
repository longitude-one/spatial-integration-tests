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
    public static function rejectedSrids(): iterable
    {
        yield 'negative Geometry' => [SpatialModelEnum::GEOMETRY, -1];
        yield 'Geometry above maximum' => [SpatialModelEnum::GEOMETRY, 1_000_000];
        yield 'explicit Geography zero' => [SpatialModelEnum::GEOGRAPHY, 0];
        yield 'Geography outside V1 range' => [SpatialModelEnum::GEOGRAPHY, 104001];
    }

    /** @return iterable<string, array{SpatialModelEnum, int}> */
    public static function storageSrids(): iterable
    {
        yield 'Geometry upper bound' => [SpatialModelEnum::GEOMETRY, 999999];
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
        self::assertTrue($stored['valid']);
        self::assertSame($bytes, $stored['bytes']);
        self::assertSame(\strlen($bytes), $stored['length']);
        self::assertEquals($case->graph->build($family, false), DecoderStrategies::sqlServer($family, false)->decode($stored['bytes']));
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
        $parameter = SpatialParameter::encode($point);
        self::assertIsString($parameter);
        self::assertSame(0, $database->snapshot(SpatialModelEnum::GEOMETRY, SpatialParameter::SOURCE, [$parameter])['srid']);
        $this->expectException(UnsupportedGeometryStructureException::class);
        SpatialParameter::encode(SpatialBuilder::create()->family(SpatialModelEnum::GEOGRAPHY)->point(2, 48));
    }

    /** Geography SRID 4125 is in the numeric range but absent from the SQL Server catalog. */
    public function testGeographyCatalogGap(): void
    {
        $database = NativeConnection::connect();
        $family = SpatialModelEnum::GEOGRAPHY;
        $catalog = $database->row($family, 'SELECT spatial_reference_id FROM sys.spatial_reference_systems WHERE spatial_reference_id = 4125', 'SELECT COUNT(*) AS matches FROM input');
        self::assertContains($catalog['matches'], [0, '0']);
        $cases = iterator_to_array(NativeCase::writes(CoordinateDimensionEnum::XY, 4125));
        foreach (['POINT', 'MULTIPOINT first'] as $name) {
            [$tag, $case] = $cases[$name];
            $parameter = SpatialParameter::encode($case->graph->build($family, false));
            self::assertIsString($parameter);
            self::assertStringStartsWith($tag.'4125;', $parameter);
            try {
                $database->snapshot($family, SpatialParameter::SOURCE, [$parameter]);
                self::fail('SQL Server accepted unsupported Geography SRID 4125.');
            } catch (SqlException $exception) {
                self::assertStringContainsString('24204', $exception->getMessage());
            }
        }
        $this->expectException(UnsupportedGeometryStructureException::class);
        SpatialParameter::encode($cases['POINT-EMPTY'][1]->graph->build($family, false));
    }

    /**
     * Reject references outside the profile before sending a constructor parameter.
     *
     * @param SpatialModelEnum $family SQL column type
     * @param int              $srid   out-of-range reference
     */
    #[DataProvider('rejectedSrids')]
    public function testRejectedSrid(SpatialModelEnum $family, int $srid): void
    {
        NativeConnection::connect();
        $point = NativeCase::point(2, 48, CoordinateDimensionEnum::XY, $srid)->graph->build($family, false);
        $this->expectException(UnsupportedGeometryStructureException::class);
        SpatialParameter::encode($point);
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
            $first = $database->snapshot($family, NativeConnection::REFERENCE, [$initial->wkt, $srid])['bytes'];
            $second = $database->snapshot($family, NativeConnection::REFERENCE, [$updated->wkt, $srid])['bytes'];
            self::assertIsString($first);
            self::assertIsString($second);
            $insert = SpatialParameter::encode($initial->graph->build($family, false));
            $update = SpatialParameter::encode($updated->graph->build($family, false));
            self::assertIsString($insert);
            self::assertIsString($update);
            $database->execute($family, 'INSERT INTO #native_spatial ({type}_value) VALUES ('.SpatialParameter::EXPRESSION.')', [$insert]);
            self::assertStored($database, $family, $source, $initial, $first);
            $database->execute($family, 'UPDATE #native_spatial SET {type}_value = '.SpatialParameter::EXPRESSION, [$update]);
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
