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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Support;

use PDO as DatabaseConnection;
use RuntimeException as ConfigurationException;
use Symfony\Component\Dotenv\Dotenv;
use UnexpectedValueException as InvalidFixture;

/** MariaDB 11.8 oracle backed by a session-local spatial column. */
final class MariaDBConnection
{
    private readonly DatabaseConnection $connection;

    /**
     * Connect to the required server profile.
     *
     * @param string $fixture fixture identifier for diagnostics
     */
    public function __construct(private readonly string $fixture)
    {
        new Dotenv()->usePutenv()->bootEnv(\dirname(__DIR__, 2).'/.env');
        $dsn = getenv('MARIADB_DSN') ?: '';
        $user = getenv('MARIADB_USER') ?: '';
        $password = getenv('MARIADB_PASSWORD') ?: '';
        if (!str_starts_with($dsn, 'mysql:') || '' === $user) {
            throw new ConfigurationException('Configure MARIADB_DSN, MARIADB_USER and MARIADB_PASSWORD using .env.local or the process environment.');
        }

        $this->connection = new DatabaseConnection($dsn, $user, $password, [DatabaseConnection::ATTR_ERRMODE => DatabaseConnection::ERRMODE_EXCEPTION]);
        $versionQuery = $this->connection->prepare('SELECT VERSION()');
        $versionQuery->execute();
        $version = $versionQuery->fetchColumn();
        if (!\is_string($version) || !str_starts_with($version, '11.8.') || !str_contains($version, 'MariaDB')) {
            throw new ConfigurationException('The live oracle requires MariaDB 11.8.');
        }
    }

    /**
     * Translate a collection into SQL constructors with bound WKT leaves.
     *
     * @param string $wkt      collection or leaf WKT
     * @param array  $literals WKT bind values in SQL placeholder order
     *
     * @phpstan-param list<string> $literals
     */
    private static function collectionExpression(string $wkt, array &$literals): string
    {
        $prefix = 'GEOMETRYCOLLECTION(';
        if (!str_starts_with($wkt, $prefix)) {
            $literals[] = $wkt;

            return 'ST_GeomFromText(?)';
        }

        $expressions = [];
        foreach (self::collectionMembers(substr($wkt, \strlen($prefix), -1)) as $member) {
            $expressions[] = self::collectionExpression($member, $literals);
        }

        return 'GeometryCollection('.implode(', ', $expressions).')';
    }

    /**
     * Split a collection body at its top-level commas.
     *
     * @param string $wkt collection members without the outer parentheses
     *
     * @return iterable<string>
     */
    private static function collectionMembers(string $wkt): iterable
    {
        $depth = 0;
        $start = 0;
        foreach (str_split($wkt) as $index => $character) {
            $depth += match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if (',' === $character && 0 === $depth) {
                yield trim(substr($wkt, $start, $index - $start));
                $start = $index + 1;
            }
        }
        yield trim(substr($wkt, $start));
    }

    /**
     * Read the stored reference geometry built by MariaDB.
     *
     * @param string $wkt  committed reference geometry
     * @param int    $srid expected spatial reference identifier
     *
     * @return array{bytes: string, srid: int}
     */
    public function storeFromWkt(string $wkt, int $srid): array
    {
        // MariaDB's WKT parser uses the non-parenthesized spelling for MultiPoint members.
        $literal = preg_replace_callback('/MULTIPOINT\(((?:\([^()]+\),?)+)\)/', static fn (array $match): string => 'MULTIPOINT('.str_replace(['(', ')'], '', $match[1]).')', $wkt);
        \assert(\is_string($literal));
        if (substr_count($literal, 'GEOMETRYCOLLECTION') < 2) {
            return $this->store('ST_GeomFromText(?, ?)', [$literal, $srid], 'construct from WKT');
        }

        // The text parser rejects nested GeometryCollections. Build them in SQL from
        // their WKT members, then attach the fixture SRID to the assembled geometry.
        $members = [];
        $expression = self::collectionExpression($literal, $members);

        return $this->store('ST_GeomFromWKB(ST_AsWKB('.$expression.'), ?)', [...$members, $srid], 'construct nested collection from WKT');
    }

    /**
     * Store the encoder's bytes directly in the spatial column.
     *
     * @param string $bytes raw encoded geometry
     *
     * @return array{bytes: string, srid: int}
     */
    public function storeRaw(string $bytes): array
    {
        return $this->store('UNHEX(?)', [bin2hex($bytes)], 'store raw bytes');
    }

    /**
     * Read back a spatial value and its SRID from a fresh temporary table.
     *
     * @param string $value      SQL expression for the value
     * @param array  $parameters SQL bind values
     * @param string $operation  description for failure diagnostics
     *
     * @phpstan-param list<int|string> $parameters
     *
     * @return array{bytes: string, srid: int}
     */
    private function store(string $value, array $parameters, string $operation): array
    {
        $this->connection->exec('CREATE TEMPORARY TABLE maria_profile (geometry GEOMETRY NOT NULL)');
        try {
            $write = $this->connection->prepare('INSERT INTO maria_profile VALUES ('.$value.')');
            $write->execute($parameters);
            $read = $this->connection->prepare('SELECT geometry, ST_SRID(geometry) FROM maria_profile');
            $read->execute();
            $row = $read->fetch(DatabaseConnection::FETCH_NUM);
            if (!\is_array($row) || !\is_string($row[0]) || !\is_int($row[1])) {
                throw new InvalidFixture($this->fixture.' / MariaDB / '.$operation.' / spatial column or SRID missing');
            }

            return ['bytes' => $row[0], 'srid' => $row[1]];
        } catch (\PDOException $error) {
            throw new InvalidFixture($this->fixture.' / MariaDB / '.$operation.' / '.$error->getMessage(), previous: $error);
        } finally {
            $this->connection->exec('DROP TEMPORARY TABLE maria_profile');
        }
    }
}
