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
            }
        }
    }

    /**
     * Compare individual SQL ordinate accessors with the authored values.
     *
     * @param NativeCase           $case        independently authored expectation
     * @param array                $coordinates ordinates for the current point
     * @param array<string, mixed> $point       SQL X, Y, Z and M projection
     *
     * @phpstan-param list<float> $coordinates
     */
    private static function assertOrdinates(NativeCase $case, array $coordinates, array $point): void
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
            self::assertIsNumeric($ordinate, $name);
            self::assertSame($expected[$index], (float) $ordinate, $name);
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
            [] === $case->points => 0,
            str_starts_with($case->graph->type, 'MULTI'), 'GEOMETRYCOLLECTION' === $case->graph->type => \count($case->graph->children),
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
                "SELECT p.{$sqlX} AS x, p.{$sqlY} AS y, p.Z AS z, p.M AS m FROM input CROSS APPLY (SELECT value.STPointN(?) AS p) AS point",
                [...$values, $index + 1],
                $bytes
            );
            self::assertOrdinates($case, $coordinates, $point);
        }
    }

    /**
     * Bind exactly the bytes from the encoder and inspect the server's CAST.
     *
     * @param SpatialModelEnum $family SQL native type
     * @param NativeCase       $case   independently authored expectation
     */
    #[DataProvider('baseline')]
    public function testPhpToSql(SpatialModelEnum $family, NativeCase $case): void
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
        foreach (['STGeometryType()', 'STNumPoints()', 'STNumGeometries()', 'STPointN(1).Z'] as $accessor) {
            try {
                $database->row($family, NativeConnection::RAW, 'SELECT value.'.$accessor.' AS result FROM input', bytes: $bytes);
                self::fail('SQL Server accepted '.$accessor.' on the unvalidated value.');
            } catch (SqlException $exception) {
                self::assertStringContainsString('24144', $exception->getMessage(), $accessor);
            }
        }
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

        foreach ([false, true] as $mutable) {
            $decoded = DecoderStrategies::sqlServer($family, $mutable)->decode($bytes);
            self::assertSame($family, $decoded->getFamily());
            self::assertSame($case->graph->type, $decoded->getType()->name);
            self::assertSame($case->graph->dimension, $decoded->getDimension()->name);
            self::assertSame($case->graph->srid, $decoded->getSrid());
            self::assertEquals($case->graph->build($family, $mutable), $decoded);
        }
    }
}
