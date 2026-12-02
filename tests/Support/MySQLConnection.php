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

/** Mandatory live MySQL oracle; missing configuration is a failure, never a skip. */
final class MySQLConnection
{
    /** Establish a connection without exposing credentials in diagnostics. */
    public static function connect(): DatabaseConnection
    {
        new Dotenv()->usePutenv()->bootEnv(\dirname(__DIR__, 2).'/.env');
        $dsn = getenv('MYSQL_DSN') ?: '';
        $user = getenv('MYSQL_USER') ?: '';
        $password = getenv('MYSQL_PASSWORD') ?: '';
        if (!\is_string($dsn) || !str_starts_with($dsn, 'mysql:') || !\is_string($user) || !\is_string($password)) {
            throw new ConfigurationException('Configure MYSQL_DSN, MYSQL_USER and MYSQL_PASSWORD using .env.local or the process environment.');
        }

        return new DatabaseConnection($dsn, $user, $password, [DatabaseConnection::ATTR_ERRMODE => DatabaseConnection::ERRMODE_EXCEPTION]);
    }

    /**
     * Ask MySQL itself to construct the raw internal geometry from explicit WKB.
     *
     * @param Scenario $scenario independent MySQL bytes and reference
     */
    public static function fromWkb(Scenario $scenario): string
    {
        $connection = self::connect();
        $versionQuery = $connection->prepare('SELECT VERSION()');
        $versionQuery->execute();
        $version = $versionQuery->fetchColumn();
        if (!\is_string($version) || !str_starts_with($version, '8.4.')) {
            throw new ConfigurationException('The live oracle requires MySQL 8.4, not MariaDB or another server profile.');
        }
        $statement = $connection->prepare("SELECT ST_GeomFromWKB(UNHEX(?), ?, 'axis-order=long-lat')");
        $statement->execute([bin2hex(substr($scenario->data, 4)), $scenario->graph->srid]);
        $result = $statement->fetchColumn();
        if (!\is_string($result)) {
            throw new InvalidFixture('MySQL returned no spatial binary value.');
        }

        $inspection = $connection->prepare("SELECT ST_IsValid(g), ST_SRID(g), ST_AsText(g, 'axis-order=long-lat') FROM (SELECT ST_GeomFromWKB(UNHEX(?), ?, 'axis-order=long-lat') g) fixture");
        $inspection->execute([bin2hex(substr($scenario->data, 4)), $scenario->graph->srid]);
        $values = $inspection->fetch(DatabaseConnection::FETCH_NUM);
        if ([1, $scenario->graph->srid, $scenario->wkt] !== $values) {
            throw new InvalidFixture($scenario->identifier.' / MySQL validity, SRID or literal coordinates differ: '.json_encode($values, \JSON_THROW_ON_ERROR));
        }

        return $result;
    }
}
