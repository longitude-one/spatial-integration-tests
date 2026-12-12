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
use LongitudeOne\SpatialDecoder\Exception\InvalidArgumentException as InvalidNativeValue;
use LongitudeOne\SpatialDecoder\Strategy\SqlServerGeographyDecoderStrategy;
use LongitudeOne\SpatialDecoder\Strategy\SqlServerGeometryDecoderStrategy;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Verify the committed SQL Server bytes and characterize unsupported wire values. */
#[Group('sqlserver')]
final class NativeFixtureTest extends TestCase
{
    /**
     * Load the complete native serialization captured independently from SQL Server.
     *
     * @return iterable<string, array{SpatialModelEnum, NativeCase, string, int}>
     */
    public static function literalCases(): iterable
    {
        $json = file_get_contents(__DIR__.'/../../Corpus/SqlServerNative.json');
        \assert(\is_string($json));
        $rows = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($rows));
        $cases = iterator_to_array(NativeCase::baseline(CoordinateDimensionEnum::XY, 4326));
        foreach ($rows as $fixture) {
            \assert(\is_array($fixture));
            \assert(\is_string($fixture['family']) && \is_string($fixture['shape']) && \is_string($fixture['hex']) && \is_int($fixture['length']));
            $family = SpatialModelEnum::from(ucfirst($fixture['family']));
            yield $family->name.'-'.$fixture['shape'] => [$family, $cases[$fixture['shape']], $fixture['hex'], $fixture['length']];
        }
    }

    /**
     * The closed SQL wire profile excludes invalid, partial-ordinate and V2 values.
     *
     * @return iterable<string, array{SpatialModelEnum, string, int, bool}>
     */
    public static function unsupportedSqlValues(): iterable
    {
        yield 'self-intersecting geometry' => [SpatialModelEnum::GEOMETRY, 'POLYGON ((0 0, 4 4, 4 0, 0 4, 0 0))', 1, false];
        yield 'missing geometry elevation' => [SpatialModelEnum::GEOMETRY, 'LINESTRING (0 0 1, 1 1)', 1, true];
        yield 'missing geography elevation' => [SpatialModelEnum::GEOGRAPHY, 'LINESTRING (0 0 1, 1 1)', 1, true];
        yield 'missing geometry measure' => [SpatialModelEnum::GEOMETRY, 'LINESTRING (0 0 NULL 2, 1 1)', 1, true];
        yield 'missing geography measure' => [SpatialModelEnum::GEOGRAPHY, 'LINESTRING (0 0 NULL 2, 1 1)', 1, true];
        yield 'Geography complement with simple polygon type' => [SpatialModelEnum::GEOGRAPHY, 'POLYGON ((0 0, 0 4, 4 4, 4 0, 0 0))', 2, true];
    }

    /**
     * SQL WKT only produces XY EMPTY; native dimensional flags have independent meaning.
     */
    public function testDimensionalEmpty(): void
    {
        $database = NativeConnection::connect();
        $family = SpatialModelEnum::GEOMETRY;
        $empty = NativeCase::empty('POINT', CoordinateDimensionEnum::XYZM, 4326);
        $encoded = EncoderStrategies::sqlServer($family)->encode($empty->graph->build($family, false));
        $stored = $database->snapshot($family, NativeConnection::RAW, bytes: $encoded);
        $reference = $database->snapshot($family, NativeConnection::REFERENCE, [$empty->wkt, 4326]);
        self::assertSame('POINT EMPTY', $reference['wkt']);
        self::assertSame($reference['wkt'], $stored['wkt']);
        self::assertSame($encoded, $stored['bytes']);
        self::assertIsString($reference['bytes']);
        self::assertSame(3, \ord($encoded[5]) ^ \ord($reference['bytes'][5]));
        self::assertSame(CoordinateDimensionEnum::XYZM, DecoderStrategies::sqlServer($family, false)->decode($encoded)->getDimension());
    }

    /**
     * Decode the committed external bytes before contacting SQL Server.
     *
     * @param SpatialModelEnum $family SQL native type
     * @param NativeCase       $case   independent graph
     * @param string           $hex    committed native bytes
     * @param int              $length engine-reported DATALENGTH at capture
     */
    #[DataProvider('literalCases')]
    public function testExternalLiteralDecoding(SpatialModelEnum $family, NativeCase $case, string $hex, int $length): void
    {
        $decoderClass = $family->isGeography() ? SqlServerGeographyDecoderStrategy::class : SqlServerGeometryDecoderStrategy::class;
        if (!getenv('SQLSERVER_DSN') && !class_exists($decoderClass)) {
            self::markTestSkipped('This published Decoder version predates the SQL Server native strategy.');
        }
        $bytes = hex2bin($hex);
        self::assertIsString($bytes);
        self::assertSame($length, \strlen($bytes));
        self::assertEquals($case->graph->build($family, false), DecoderStrategies::sqlServer($family, false)->decode($bytes));
    }

    /**
     * Compare a fresh engine export with the committed bytes and CAST the literal.
     *
     * @param SpatialModelEnum $family SQL native type
     * @param NativeCase       $case   independent graph
     * @param string           $hex    committed native bytes
     * @param int              $length engine-reported DATALENGTH at capture
     */
    #[DataProvider('literalCases')]
    public function testExternalLiteralSql(SpatialModelEnum $family, NativeCase $case, string $hex, int $length): void
    {
        $database = NativeConnection::connect();
        $reference = $database->snapshot($family, NativeConnection::REFERENCE, [$case->wkt, $case->graph->srid]);
        $bytes = hex2bin($hex);
        self::assertIsString($bytes);
        self::assertSame($length, $reference['length']);
        self::assertSame($hex, $reference['hex']);
        self::assertSame($bytes, $reference['bytes']);
        self::assertSame($reference, $database->snapshot($family, NativeConnection::RAW, bytes: $bytes));
    }

    /**
     * Retrieve genuine server-created bytes that the decoder must reject explicitly.
     *
     * @param SpatialModelEnum $family  SQL native type
     * @param string           $wkt     independent SQL input
     * @param int              $version native format version
     * @param bool             $valid   SQL STIsValid result
     */
    #[DataProvider('unsupportedSqlValues')]
    public function testUnsupportedServerValues(SpatialModelEnum $family, string $wkt, int $version, bool $valid): void
    {
        $database = NativeConnection::connect();
        $server = $database->snapshot($family, NativeConnection::REFERENCE, [$wkt, 4326]);
        $bytes = $server['bytes'];
        self::assertIsString($bytes);
        self::assertSame($wkt, $server['wkt']);
        self::assertSame($version, \ord($bytes[4]));
        self::assertSame($valid, $server['valid']);
        self::assertSame(\strlen($bytes), $server['length']);
        if (2 === $version) {
            $type = $database->row($family, NativeConnection::REFERENCE, 'SELECT value.STGeometryType() AS shape FROM input', [$wkt, 4326]);
            self::assertSame('Polygon', $type['shape']);
        }
        $this->expectException(InvalidNativeValue::class);
        DecoderStrategies::sqlServer($family, false)->decode($bytes);
    }
}
