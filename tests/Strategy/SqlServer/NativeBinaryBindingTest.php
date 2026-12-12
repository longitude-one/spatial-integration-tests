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
use LongitudeOne\SpatialEncoder\Strategy\SqlServerGeometryEncoderStrategy;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Node;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Reproduce the binary parameter modes in Doctrine DBAL's SQL Server drivers. */
#[Group('sqlserver')]
final class NativeBinaryBindingTest extends TestCase
{
    /**
     * Bind Doctrine's native BINARY string or LARGE_OBJECT stream and verify exactly what arrived.
     *
     * @param resource        $connection SQL Server driver session
     * @param string|resource $value      input parameter value
     * @param int             $phpType    driver parameter PHP type
     * @param string          $bytes      expected payload
     * @param string          $wkt        expected geometry text
     */
    private static function assertSqlsrvBinding($connection, mixed $value, int $phpType, string $bytes, string $wkt): void
    {
        $parameters = [[&$value, \SQLSRV_PARAM_IN, $phpType]];
        if (\is_resource($value)) {
            $parameters[0][] = SQLSRV_SQLTYPE_VARBINARY('max');
        }
        $statement = sqlsrv_prepare($connection, 'WITH input AS (SELECT CAST(? AS geometry) AS value)
            SELECT CAST(value AS varbinary(max)), DATALENGTH(CAST(value AS varbinary(max))), value.AsTextZM() FROM input', $parameters);
        self::assertIsResource($statement);
        try {
            self::assertTrue(sqlsrv_execute($statement), json_encode(sqlsrv_errors(), \JSON_THROW_ON_ERROR));
            self::assertTrue(sqlsrv_fetch($statement));
            $output = sqlsrv_get_field($statement, 0, SQLSRV_PHPTYPE_STREAM(\SQLSRV_ENC_BINARY));
            self::assertIsResource($output);
            self::assertSame($bytes, stream_get_contents($output));
            $length = sqlsrv_get_field($statement, 1);
            self::assertIsNumeric($length);
            self::assertSame(\strlen($bytes), (int) $length);
            self::assertSame($wkt, sqlsrv_get_field($statement, 2, SQLSRV_PHPTYPE_STRING(\SQLSRV_ENC_CHAR)));
        } finally {
            sqlsrv_free_stmt($statement);
        }
    }

    /**
     * Expose the same expected payload as a rewindable input stream.
     *
     * @param string $bytes expected binary input
     *
     * @return resource
     */
    private static function binaryStream(string $bytes): mixed
    {
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);
        self::assertSame(\strlen($bytes), fwrite($stream, $bytes));
        self::assertTrue(rewind($stream));

        return $stream;
    }

    /**
     * Author a line whose raw representation exceeds 8000 bytes.
     *
     * @return array{string, string}
     */
    private static function largeGeometry(): array
    {
        $points = [];
        $coordinates = [];
        for ($index = 0; $index < 600; ++$index) {
            $points[] = new Node('POINT', 'XY', 2154, [(float) $index, 0.0], []);
            $coordinates[] = $index.' 0';
        }
        $graph = new Node('LINESTRING', 'XY', 2154, [], $points);
        $bytes = new SqlServerGeometryEncoderStrategy()->encode($graph->build(SpatialModelEnum::GEOMETRY, false));
        self::assertGreaterThan(8000, \strlen($bytes));
        self::assertStringContainsString("\x00", $bytes);
        self::assertMatchesRegularExpression('/[\x80-\xFF]/', $bytes);

        return [$bytes, 'LINESTRING ('.implode(', ', $coordinates).')'];
    }

    /**
     * Bind long raw strings and streams in native PDO prepared statements.
     */
    public function testPdoBinaryBinding(): void
    {
        $database = NativeConnection::connect();
        $family = SpatialModelEnum::GEOMETRY;
        [$bytes, $wkt] = self::largeGeometry();
        $stream = self::binaryStream($bytes);
        try {
            foreach ([$bytes, $stream] as $input) {
                $row = $database->snapshot($family, NativeConnection::RAW, bytes: $input);
                self::assertSame($wkt, $row['wkt']);
                self::assertSame($bytes, $row['bytes']);
                self::assertSame(\strlen($bytes), $row['length']);
                self::assertSame(strtoupper(bin2hex($bytes)), $row['hex']);
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Bind bytes with the native sqlsrv prepared statement API and fetch a binary stream.
     */
    public function testSqlsrvBinaryBinding(): void
    {
        NativeConnection::connect();
        self::assertTrue(\extension_loaded('sqlsrv'), 'The SQL Server driver profile requires the sqlsrv extension.');
        $server = getenv('SQLSERVER_SERVER');
        self::assertIsString($server, 'Set SQLSERVER_SERVER to the same endpoint as SQLSERVER_DSN.');
        $connection = sqlsrv_connect($server, [
            'UID' => getenv('SQLSERVER_USER') ?: '',
            'PWD' => getenv('SQLSERVER_PASSWORD') ?: '',
            'TrustServerCertificate' => true,
        ]);
        self::assertIsResource($connection);
        [$bytes, $wkt] = self::largeGeometry();
        $stream = self::binaryStream($bytes);
        try {
            self::assertSqlsrvBinding($connection, $bytes, SQLSRV_PHPTYPE_STRING(\SQLSRV_ENC_BINARY), $bytes, $wkt);
            self::assertSqlsrvBinding($connection, $stream, SQLSRV_PHPTYPE_STREAM(\SQLSRV_ENC_BINARY), $bytes, $wkt);
        } finally {
            fclose($stream);
            sqlsrv_close($connection);
        }
    }
}
