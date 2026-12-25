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
use PDO as DatabaseConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Reuse the same UPDATE across formats, lengths, SRIDs and NULL with both DBAL driver conventions. */
#[Group('sqlserver')]
final class PreparedColumnTest extends TestCase
{
    private const string CREATE = 'CREATE TABLE #spatial (value {type} NULL)';
    private const string INSERT = 'INSERT INTO #spatial (value) VALUES ('.SpatialParameter::EXPRESSION.')';
    private const string READ = 'SELECT value.STSrid AS srid, value.STIsValid() AS valid, value.AsTextZM() AS wkt,
        CAST(value AS varbinary(max)) AS bytes, DATALENGTH(CAST(value AS varbinary(max))) AS length,
        CONVERT(varchar(max), CAST(value AS varbinary(max)), 2) AS hex FROM #spatial';
    private const string UPDATE = 'UPDATE #spatial SET value = '.SpatialParameter::EXPRESSION;

    /** @return iterable<string, array{SpatialModelEnum}> */
    public static function families(): iterable
    {
        yield 'Geometry' => [SpatialModelEnum::GEOMETRY];
        yield 'Geography' => [SpatialModelEnum::GEOGRAPHY];
    }

    /**
     * Check the independent object expectation and the unmodified native payload.
     *
     * @param array<mixed>     $row    driver result
     * @param SpatialModelEnum $family SQL column type
     * @param NativeCase|null  $case   expected value or SQL NULL
     */
    private static function assertStored(array $row, SpatialModelEnum $family, ?NativeCase $case): void
    {
        if (null === $case) {
            self::assertSame(['srid' => null, 'valid' => null, 'wkt' => null, 'bytes' => null, 'length' => null, 'hex' => null], $row);

            return;
        }
        self::assertIsNumeric($row['srid']);
        self::assertSame($case->graph->srid, (int) $row['srid']);
        self::assertContains($row['valid'], [1, '1', true]);
        self::assertSame($case->wkt, $row['wkt']);
        $bytes = $row['bytes'];
        if (\is_resource($bytes)) {
            $bytes = stream_get_contents($bytes);
        }
        self::assertIsString($bytes);
        self::assertSame(1, \ord($bytes[4]));
        self::assertIsNumeric($row['length']);
        self::assertSame(\strlen($bytes), (int) $row['length']);
        self::assertSame(strtoupper(bin2hex($bytes)), $row['hex']);
        self::assertEquals($case->graph->build($family, false), DecoderStrategies::sqlServer($family, false)->decode($bytes));
    }

    /**
     * Start with an SRID-only update and include writes longer than 8,000 characters.
     *
     * @param SpatialModelEnum $family SQL column type
     *
     * @return iterable<array{?string, ?NativeCase}>
     */
    private static function sequence(SpatialModelEnum $family): iterable
    {
        self::assertSame(1, substr_count(SpatialParameter::EXPRESSION, '?'));
        $otherSrid = $family->isGeometry() ? 2154 : 4269;
        foreach ([4326, $otherSrid] as $srid) {
            $point = NativeCase::point(2, 48, CoordinateDimensionEnum::XY, $srid);
            yield [SpatialParameter::encode($point->graph->build($family, false)), $point];
        }
        yield [SpatialParameter::encode(null), null];
        foreach (CoordinateDimensionEnum::cases() as $dimension) {
            foreach (NativeCase::writes($dimension, 4326) as [$tag, $case]) {
                $parameter = SpatialParameter::encode($case->graph->build($family, false));
                self::assertIsString($parameter);
                self::assertSame($tag, $parameter[0]);
                yield [$parameter, $case];
            }
        }
        foreach (NativeCase::largeValues($otherSrid) as $tag => $case) {
            $parameter = SpatialParameter::encode($case->graph->build($family, false));
            self::assertIsString($parameter);
            self::assertSame($tag, $parameter[0]);
            self::assertGreaterThan(8000, \strlen($parameter));
            yield [$parameter, $case];
        }
        yield [SpatialParameter::encode(null), null];
    }

    /**
     * Only the trusted family decides the SQL type.
     *
     * @param SpatialModelEnum $family SQL column type
     * @param string           $sql    fixed expression
     */
    private static function sql(SpatialModelEnum $family, string $sql): string
    {
        return str_replace('{type}', strtolower($family->value), $sql);
    }

    /**
     * Bind exactly one string or NULL and fetch the actual column in a separate query.
     *
     * @param SpatialModelEnum $family SQL column type
     */
    #[DataProvider('families')]
    public function testPdo(SpatialModelEnum $family): void
    {
        $database = NativeConnection::pdo();
        $database->exec('DROP TABLE IF EXISTS #spatial');
        $database->exec(self::sql($family, self::CREATE));
        try {
            $insert = $database->prepare(self::sql($family, self::INSERT));
            $update = $database->prepare(self::sql($family, self::UPDATE));
            $read = $database->prepare(self::READ);
            foreach (self::sequence($family) as $index => [$parameter, $case]) {
                $statement = 0 === $index ? $insert : $update;
                $statement->bindValue(1, $parameter, null === $parameter ? DatabaseConnection::PARAM_NULL : DatabaseConnection::PARAM_STR);
                $statement->execute();
                $statement->closeCursor();
                $read->execute();
                $row = $read->fetch(DatabaseConnection::FETCH_ASSOC);
                self::assertIsArray($row);
                self::assertFalse($read->fetch());
                $read->closeCursor();
                self::assertStored($row, $family, $case);
            }
        } finally {
            $database->exec('DROP TABLE IF EXISTS #spatial');
        }
    }

    /**
     * SQLSRV holds a reference to the same PHP variable through every execution.
     *
     * @param SpatialModelEnum $family SQL column type
     */
    #[DataProvider('families')]
    public function testSqlsrv(SpatialModelEnum $family): void
    {
        $database = NativeConnection::sqlsrv();
        try {
            sqlsrv_query($database, 'DROP TABLE IF EXISTS #spatial');
            $create = sqlsrv_query($database, self::sql($family, self::CREATE));
            self::assertIsResource($create);
            sqlsrv_free_stmt($create);
            $parameter = null;
            $insert = sqlsrv_prepare($database, self::sql($family, self::INSERT), [&$parameter]);
            $update = sqlsrv_prepare($database, self::sql($family, self::UPDATE), [&$parameter]);
            $read = sqlsrv_prepare($database, self::READ);
            self::assertIsResource($insert);
            self::assertIsResource($update);
            self::assertIsResource($read);
            foreach (self::sequence($family) as $index => [$parameter, $case]) {
                $statement = 0 === $index ? $insert : $update;
                self::assertTrue(sqlsrv_execute($statement), json_encode(sqlsrv_errors(), \JSON_THROW_ON_ERROR));
                self::assertTrue(sqlsrv_execute($read), json_encode(sqlsrv_errors(), \JSON_THROW_ON_ERROR));
                $row = sqlsrv_fetch_array($read, \SQLSRV_FETCH_ASSOC);
                self::assertIsArray($row);
                self::assertNull(sqlsrv_fetch($read));
                self::assertStored($row, $family, $case);
            }
        } finally {
            sqlsrv_query($database, 'DROP TABLE IF EXISTS #spatial');
            sqlsrv_close($database);
        }
    }
}
