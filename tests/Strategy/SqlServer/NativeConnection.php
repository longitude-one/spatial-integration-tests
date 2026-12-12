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
use PDO as DatabaseConnection;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException as InvalidResult;

/** Execute SQL Server spatial constructors and prepared binary bindings on one session. */
final readonly class NativeConnection
{
    public const string RAW = 'SELECT CAST(? AS {type}) AS value';
    public const string REFERENCE = 'SELECT {type}::STGeomFromText(?, ?) AS value';

    private const string SNAPSHOT = 'SELECT value.STSrid AS srid, value.AsTextZM() AS wkt, value.STIsValid() AS valid,
        CAST(value AS varbinary(max)) AS bytes, DATALENGTH(CAST(value AS varbinary(max))) AS length,
        CONVERT(varchar(max), CAST(value AS varbinary(max)), 2) AS hex FROM input';

    /**
     * Wrap one PDO_SQLSRV session.
     *
     * @param DatabaseConnection $connection PDO_SQLSRV driver
     */
    public function __construct(private DatabaseConnection $connection)
    {
    }

    /**
     * Connect to an explicitly configured disposable or test database.
     */
    public static function connect(): self
    {
        return new self(self::pdo());
    }

    /** Access the native PDO connection for statements prepared once and executed repeatedly. */
    public static function pdo(): DatabaseConnection
    {
        $dsn = getenv('SQLSERVER_DSN');
        if (false === $dsn || '' === $dsn) {
            TestCase::markTestSkipped('Set SQLSERVER_DSN to run the SQL Server profile.');
        }
        TestCase::assertContains('sqlsrv', DatabaseConnection::getAvailableDrivers(), 'SQLSERVER_DSN requires PDO_SQLSRV.');
        TestCase::assertStringStartsWith('sqlsrv:', $dsn);

        return new DatabaseConnection(
            $dsn,
            getenv('SQLSERVER_USER') ?: '',
            getenv('SQLSERVER_PASSWORD') ?: '',
            [DatabaseConnection::ATTR_ERRMODE => DatabaseConnection::ERRMODE_EXCEPTION, DatabaseConnection::ATTR_EMULATE_PREPARES => false]
        );
    }

    /**
     * Open the equivalent SQLSRV session for the same test endpoint.
     *
     * @return resource
     */
    public static function sqlsrv(): mixed
    {
        if (!getenv('SQLSERVER_DSN')) {
            TestCase::markTestSkipped('Set SQLSERVER_DSN to run the SQL Server profile.');
        }
        TestCase::assertTrue(\extension_loaded('sqlsrv'), 'The SQL Server driver profile requires the sqlsrv extension.');
        $server = getenv('SQLSERVER_SERVER');
        TestCase::assertIsString($server, 'Set SQLSERVER_SERVER to the same endpoint as SQLSERVER_DSN.');
        $connection = sqlsrv_connect($server, [
            'UID' => getenv('SQLSERVER_USER') ?: '',
            'PWD' => getenv('SQLSERVER_PASSWORD') ?: '',
            'TrustServerCertificate' => true,
        ]);
        TestCase::assertIsResource($connection);

        return $connection;
    }

    /**
     * Preserve SQL NULL and distinguish it from empty text.
     *
     * @param mixed $value SQL character column
     */
    private static function character(mixed $value): ?string
    {
        if (null !== $value && !\is_string($value)) {
            throw new InvalidResult('Expected a SQL character column.');
        }

        return $value;
    }

    /**
     * PDO_SQLSRV returns numerics as strings with its default options.
     *
     * @param mixed $value SQL bigint, int or bit column
     */
    private static function integer(mixed $value): ?int
    {
        if (null === $value) {
            return null;
        }
        if (!\is_int($value) && (!\is_string($value) || !is_numeric($value))) {
            throw new InvalidResult('Expected a SQL integer.');
        }

        return (int) $value;
    }

    /**
     * Execute table DDL directly in the current session to retain local temporary tables.
     *
     * @param string $sql fixed DDL
     */
    public function direct(string $sql): void
    {
        $this->connection->exec($sql);
    }

    /**
     * Run a statement with optional binary and scalar parameters on the current session.
     *
     * @param SpatialModelEnum     $family SQL native type
     * @param string               $sql    statement text
     * @param list<int|string>     $values text and integer placeholders
     * @param resource|string|null $bytes  optional first binary placeholder
     *
     * @return array<string, mixed>|null
     */
    public function execute(SpatialModelEnum $family, string $sql, array $values = [], mixed $bytes = null): ?array
    {
        $statement = $this->connection->prepare(str_replace('{type}', strtolower($family->value), $sql));
        $index = 1;
        if (null !== $bytes) {
            // Same binding as Doctrine DBAL's PDO SQLSrv driver for BINARY and LARGE_OBJECT.
            $binaryEncoding = \constant(DatabaseConnection::class.'::SQLSRV_ENCODING_BINARY');
            \assert(\is_int($binaryEncoding));
            $statement->bindParam($index++, $bytes, DatabaseConnection::PARAM_LOB, 0, $binaryEncoding);
        }
        foreach ($values as $value) {
            $statement->bindValue($index++, $value, \is_int($value) ? DatabaseConnection::PARAM_INT : DatabaseConnection::PARAM_STR);
        }
        $statement->execute();
        $row = 0 === $statement->columnCount() ? false : $statement->fetch(DatabaseConnection::FETCH_ASSOC);
        $statement->closeCursor();
        if (false === $row) {
            return null;
        }
        \assert(\is_array($row));

        /* @var array<string, mixed> $row */
        return $row;
    }

    /**
     * Execute one projection using named aliases from the supplied expression.
     *
     * @param SpatialModelEnum     $family     SQL native type
     * @param string               $source     SQL expression yielding one value
     * @param string               $projection SELECT using the input CTE
     * @param list<int|string>     $values     text and integer placeholders
     * @param resource|string|null $bytes      optional first binary placeholder
     *
     * @return array<string, mixed>
     */
    public function row(SpatialModelEnum $family, string $source, string $projection, array $values = [], mixed $bytes = null): array
    {
        $sql = 'WITH input AS ('.$source.') '.$projection;
        $row = $this->execute($family, $sql, $values, $bytes);
        if (null === $row) {
            throw new InvalidResult('SQL Server did not return the expected spatial row.');
        }

        return $row;
    }

    /**
     * Read the binary payload and independent textual and numeric projections.
     *
     * @param SpatialModelEnum     $family SQL native type
     * @param string               $source SQL expression yielding one spatial value
     * @param list<int|string>     $values text and integer placeholders
     * @param string|resource|null $bytes  optional first binary placeholder
     *
     * @return array{srid: ?int, wkt: ?string, valid: ?bool, bytes: ?string, length: ?int, hex: ?string}
     */
    public function snapshot(SpatialModelEnum $family, string $source, array $values = [], mixed $bytes = null): array
    {
        $row = $this->row($family, $source, self::SNAPSHOT, $values, $bytes);
        $data = $row['bytes'];
        if (\is_resource($data)) {
            $data = stream_get_contents($data);
        }
        if (null !== $data && !\is_string($data)) {
            throw new InvalidResult('SQL Server varbinary was neither a string nor a readable stream.');
        }

        return [
            'srid' => self::integer($row['srid']),
            'wkt' => self::character($row['wkt']),
            'valid' => null === $row['valid'] ? null : 1 === self::integer($row['valid']),
            'bytes' => $data,
            'length' => self::integer($row['length']),
            'hex' => self::character($row['hex']),
        ];
    }
}
