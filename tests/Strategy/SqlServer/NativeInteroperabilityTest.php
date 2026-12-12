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
use LongitudeOne\SpatialIntegrationTests\Tests\Support\DecoderStrategies;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use PDOException as SqlException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Compare each PHP codec to an independently constructed SQL Server value. */
#[Group('sqlserver')]
final class NativeInteroperabilityTest extends TestCase
{
    /** @return iterable<string, array{SpatialModelEnum, NativeCase}> */
    public static function baseline(): iterable
    {
        foreach (SpatialModelEnum::cases() as $family) {
            foreach (CoordinateDimensionEnum::cases() as $dimension) {
                foreach (NativeCase::baseline($dimension, 4326) as $type => $case) {
                    $name = $family->name.'-'.$dimension->name.'-'.$type;
                    yield $name => [$family, $case];
                    if (CoordinateDimensionEnum::XY === $dimension) {
                        yield $name.'-EMPTY' => [$family, NativeCase::empty($type, $dimension, 4326)];
                    }
                }
                if (CoordinateDimensionEnum::XYZ === $dimension) {
                    $cases = iterator_to_array(NativeCase::writes($dimension, 4326));
                    yield $family->name.'-XYZ-three vertices' => [$family, $cases['three vertices'][1]];
                }
            }
        }
    }

    /** @return iterable<string, array{SpatialModelEnum, string, NativeCase}> */
    public static function writes(): iterable
    {
        foreach (SpatialModelEnum::cases() as $family) {
            foreach (CoordinateDimensionEnum::cases() as $dimension) {
                foreach (NativeCase::writes($dimension, 4326) as $name => [$tag, $case]) {
                    yield $family->name.'-'.$dimension->name.'-'.$name => [$family, $tag, $case];
                }
            }
        }
    }

    /**
     * Compare both public decoder modes with the independent PHP graph.
     *
     * @param SpatialModelEnum $family spatial column family
     * @param NativeCase       $case   expected shape, coordinates and metadata
     * @param string           $bytes  native SQL Server result
     */
    private static function assertDecoded(SpatialModelEnum $family, NativeCase $case, string $bytes): void
    {
        foreach ([false, true] as $mutable) {
            $decoded = DecoderStrategies::sqlServer($family, $mutable)->decode($bytes);
            self::assertSame($family, $decoded->getFamily());
            self::assertSame($case->graph->type, $decoded->getType()->name);
            self::assertSame($case->graph->dimension, $decoded->getDimension()->name);
            self::assertSame($case->graph->srid, $decoded->getSrid());
            self::assertEquals($case->graph->build($family, $mutable), $decoded);
        }
    }

    /**
     * Compare individual SQL ordinate accessors with the authored values.
     *
     * @param NativeCase           $case        independently authored expectation
     * @param array                $coordinates ordinates for the current point
     * @param array<string, mixed> $point       SQL X, Y, Z and M projection
     * @param string               $route       tested write format or SQL reference
     *
     * @phpstan-param list<float> $coordinates
     */
    private static function assertOrdinates(NativeCase $case, array $coordinates, array $point, string $route): void
    {
        $dimension = CoordinateDimensionEnum::from($case->graph->dimension);
        $expected = [$coordinates[0], $coordinates[1],
            $dimension->hasZ() ? $coordinates[2] : null,
            $dimension->hasM() ? $coordinates[$dimension->hasZ() ? 3 : 2] : null];
        foreach (['x', 'y', 'z', 'm'] as $index => $name) {
            $ordinate = $point[$name];
            if (null === $expected[$index]) {
                self::assertNull($ordinate, $name);

                continue;
            }
            self::assertIsString($ordinate);
            self::assertTrue(Binary64::matches($expected[$index], $ordinate, $route), $name);
        }
    }

    /**
     * Verify SQL-level type, cardinality and separate X/Y/Z/M accessors.
     *
     * @param NativeConnection $database live oracle
     * @param SpatialModelEnum $family   SQL native type
     * @param NativeCase       $case     independently authored expectation
     * @param string           $source   constructor expression
     * @param list<int|string> $values   scalar parameters
     * @param string|null      $bytes    binary parameter
     */
    private static function assertSqlStructure(NativeConnection $database, SpatialModelEnum $family, NativeCase $case, string $source, array $values = [], ?string $bytes = null): void
    {
        $row = $database->row(
            $family,
            $source,
            'SELECT value.STGeometryType() AS shape, value.STNumPoints() AS points, value.STNumGeometries() AS members FROM input',
            $values,
            $bytes
        );
        self::assertIsString($row['shape']);
        self::assertSame($case->graph->type, strtoupper($row['shape']));
        self::assertIsNumeric($row['points']);
        self::assertSame(\count($case->points), (int) $row['points']);
        $members = match (true) {
            str_starts_with($case->graph->type, 'MULTI'), 'GEOMETRYCOLLECTION' === $case->graph->type => \count($case->graph->children),
            [] === $case->points => 0,
            default => 1,
        };
        self::assertIsNumeric($row['members']);
        self::assertSame($members, (int) $row['members']);

        $sqlX = $family->isGeometry() ? 'STX' : 'Long';
        $sqlY = $family->isGeometry() ? 'STY' : 'Lat';
        foreach ($case->points as $index => $coordinates) {
            $point = $database->row(
                $family,
                $source,
                "SELECT CAST(p.{$sqlX} AS binary(8)) AS x, CAST(p.{$sqlY} AS binary(8)) AS y,
                    CAST(p.Z AS binary(8)) AS z, CAST(p.M AS binary(8)) AS m
                    FROM input CROSS APPLY (SELECT value.STPointN(?) AS p) AS point",
                [...$values, $index + 1],
                $bytes
            );
            $route = SpatialParameter::SOURCE === $source ? substr((string) $values[0], 0, 1) : 'control';
            self::assertOrdinates($case, $coordinates, $point, $route);
        }
    }

    /**
     * Bind exactly the bytes from the encoder and inspect the server's CAST.
     *
     * @param SpatialModelEnum $family SQL native type
     * @param NativeCase       $case   independently authored expectation
     */
    #[DataProvider('baseline')]
    public function testDirectNativeCast(SpatialModelEnum $family, NativeCase $case): void
    {
        $database = NativeConnection::connect();
        $bytes = EncoderStrategies::sqlServer($family)->encode($case->graph->build($family, false));
        $stored = $database->snapshot($family, NativeConnection::RAW, bytes: $bytes);
        self::assertSame($case->graph->srid, $stored['srid']);
        self::assertSame($case->wkt, $stored['wkt']);
        self::assertSame($bytes, $stored['bytes']);
        self::assertSame(\strlen($bytes), $stored['length']);
        self::assertSame(strtoupper(bin2hex($bytes)), $stored['hex']);
        if ('POINT' === $case->graph->type || [] === $case->points) {
            self::assertTrue($stored['valid']);
            self::assertSqlStructure($database, $family, $case, NativeConnection::RAW, bytes: $bytes);

            return;
        }

        // The V1 encoder clears IsValid on non-empty aggregates. SQL Server exposes
        // AsTextZM and STSrid, while its typed accessors raise spatial error 24144.
        self::assertFalse($stored['valid']);
        self::assertSame(0, \ord($bytes[5]) & 0x04);
        foreach (['STGeometryType()', 'STNumPoints()', 'STNumGeometries()', 'STPointN(1).Z'] as $accessor) {
            try {
                $database->row($family, NativeConnection::RAW, 'SELECT value.'.$accessor.' AS result FROM input', bytes: $bytes);
                self::fail('SQL Server accepted '.$accessor.' on the unvalidated value.');
            } catch (SqlException $exception) {
                self::assertStringContainsString('24144', $exception->getMessage(), $accessor);
            }
        }
        $this->expectException(InvalidNativeValue::class);
        DecoderStrategies::sqlServer($family, false)->decode($bytes);
    }

    /**
     * Compare each selected write with an independent SQL witness and an authored graph.
     *
     * @param SpatialModelEnum $family column family
     * @param string           $tag    expected route specified by the fixture
     * @param NativeCase       $case   independent graph and constructor text
     */
    #[DataProvider('writes')]
    public function testPhpToSql(SpatialModelEnum $family, string $tag, NativeCase $case): void
    {
        $database = NativeConnection::connect();
        $parameter = SpatialParameter::encode($case->graph->build($family, false));
        self::assertIsString($parameter);
        self::assertSame($tag, $parameter[0]);
        if ('T' === $tag) {
            self::assertSame('T'.$case->graph->srid.';'.$case->wkt, $parameter);
        }
        $stored = $database->snapshot($family, SpatialParameter::SOURCE, [$parameter]);
        $bytes = $stored['bytes'];
        self::assertIsString($bytes);
        self::assertTrue($stored['valid']);
        self::assertSame(1, \ord($bytes[4]));
        self::assertSame($case->graph->srid, $stored['srid']);
        self::assertSame($case->wkt, $stored['wkt']);
        self::assertSame(\strlen($bytes), $stored['length']);
        self::assertSame(strtoupper(bin2hex($bytes)), $stored['hex']);
        self::assertSqlStructure($database, $family, $case, SpatialParameter::SOURCE, [$parameter]);

        $witness = $database->snapshot($family, NativeConnection::REFERENCE, [$case->wkt, $case->graph->srid]);
        self::assertDecoded($family, $case, $bytes);
        if ('N' !== $tag) {
            self::assertSame($witness, $stored);

            return;
        }

        // The text witness can establish empty descendants and offsets, but has no Z or M flags.
        self::assertSame('N;'.bin2hex($bytes), $parameter);
        self::assertIsString($witness['bytes']);
        self::assertSame(substr($witness['bytes'], 6), substr($bytes, 6));
        $flags = match (CoordinateDimensionEnum::from($case->graph->dimension)) {
            CoordinateDimensionEnum::XY => 4,
            CoordinateDimensionEnum::XYZ => 5,
            CoordinateDimensionEnum::XYM => 6,
            CoordinateDimensionEnum::XYZM => 7,
        };
        self::assertSame($flags, \ord($bytes[5]));
    }

    /**
     * Verify the complete SQL-side graph, raw driver bytes and PHP decoding.
     *
     * @param SpatialModelEnum $family SQL native type
     * @param NativeCase       $case   independently authored expectation
     */
    #[DataProvider('baseline')]
    public function testSqlToPhp(SpatialModelEnum $family, NativeCase $case): void
    {
        $database = NativeConnection::connect();
        $values = [$case->wkt, $case->graph->srid];
        $reference = $database->snapshot($family, NativeConnection::REFERENCE, $values);
        self::assertTrue($reference['valid']);
        self::assertSame($case->graph->srid, $reference['srid']);
        self::assertSame($case->wkt, $reference['wkt']);
        $bytes = $reference['bytes'];
        self::assertIsString($bytes);
        self::assertSame(\strlen($bytes), $reference['length']);
        self::assertSame(strtoupper(bin2hex($bytes)), $reference['hex']);
        self::assertSqlStructure($database, $family, $case, NativeConnection::REFERENCE, $values);

        self::assertDecoded($family, $case, $bytes);
    }
}
