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

use SpatialAudit\Corpus;

require __DIR__.'/verify-corpora.php';

/** Use temporary streams so large SQL batches cannot block on pipe buffers. */
function run(array $command, string $input = ''): array
{
    $stdin = tmpfile();
    $stdout = tmpfile();
    $stderr = tmpfile();
    try {
        fwrite($stdin, $input);
        rewind($stdin);
        $process = proc_open($command, [$stdin, $stdout, $stderr], $pipes);
        Corpus::require(is_resource($process), 'Cannot start '.$command[0]);
        $status = proc_close($process);
        rewind($stdout);
        rewind($stderr);

        return [$status, trim(stream_get_contents($stdout)), trim(stream_get_contents($stderr))];
    } finally {
        fclose($stdin);
        fclose($stdout);
        fclose($stderr);
    }
}

function database(string $image, array $options, array $client, callable $verify): void
{
    [$status, $container, $error] = run(['docker', 'run', '--rm', '-d', '--network', 'none', ...$options, $image]);
    Corpus::require(0 === $status && '' !== $container, "$image failed to start: $error");
    $command = ['docker', 'exec', '-i', $container, ...$client];
    try {
        $deadline = microtime(true) + 120;
        do {
            [$status, , $error] = run($command, 'SELECT 1;');
            if (0 === $status) {
                $verify($command);

                return;
            }
            sleep(1);
        } while (microtime(true) < $deadline);
        throw new RuntimeException("$image did not become ready: $error");
    } finally {
        [$status, , $error] = run(['docker', 'rm', '-f', $container]);
        if (0 !== $status) {
            fwrite(\STDERR, "Could not remove $container: $error\n");
        }
    }
}

function pgText(string $value): string
{
    return "convert_from(decode('".bin2hex($value)."','hex'),'UTF8')";
}

function postgisValues(string $strategy, array $row): string
{
    $reader = match ($strategy) {
        'Wkt' => 'ST_GeomFromText',
        'Ewkt' => 'ST_GeomFromEWKT',
        'Ewkb' => 'ST_GeomFromEWKB',
        'Wkb', 'WkbXdr' => 'ST_GeomFromWKB',
    };
    $data = $row['data'];
    if (in_array($strategy, ['Wkt', 'Ewkt'], true)) {
        $argument = pgText($data);
    } else {
        Corpus::require(ctype_xdigit($data) && 0 === strlen($data) % 2, 'Invalid hexadecimal fixture');
        $argument = "decode('$data','hex')";
    }
    $expected = pgText(Corpus::wkt($row['graph']));
    $srid = (int) $row['graph']['srid'];

    return "FROM (SELECT $reader($argument) a, ST_GeomFromText($expected,$srid) e) fixture";
}

function postgisQuery(string $strategy, array $row): string
{
    $values = postgisValues($strategy, $row);

    // Compare binary as well as text for full precision and exact component order.
    // GEOS does not handle validity for Triangle and PolyhedralSurface.
    return <<<SQL
        SELECT CASE WHEN NOT (CASE
            WHEN GeometryType(a) IN ('TRIANGLE', 'POLYHEDRALSURFACE') THEN TRUE
            ELSE ST_IsValid(a) END) THEN concat('invalid geometry: ', ST_IsValidReason(a))
            WHEN ST_AsEWKB(a,'NDR') = ST_AsEWKB(e,'NDR')
            AND ST_AsEWKT(a) = ST_AsEWKT(e) THEN 'ok'
            ELSE concat('expected ', ST_AsEWKT(e), ' got ', ST_AsEWKT(a)) END
        $values
        SQL;
}

function mysqlQuery(array $row): string
{
    $wkt = bin2hex($row['wkt']);
    $raw = $row['data'];
    Corpus::require(ctype_xdigit($raw) && 0 === strlen($raw) % 2, 'Invalid hexadecimal fixture');
    $srid = (int) $row['graph']['srid'];

    return <<<SQL
        SELECT IF(HEX(g) = UPPER('$raw') AND ST_SRID(g) = $srid
            AND ST_IsValid(g), 'ok', CONCAT('server bytes ', HEX(g)))
        FROM (SELECT ST_GeomFromText(CONVERT(UNHEX('$wkt') USING utf8mb4),
            $srid, 'axis-order=long-lat') g) fixture
        SQL;
}

function verify(array $command, string $name, array $rows, callable $query): void
{
    $sql = [];
    foreach ($rows as $row) {
        $id = $row['id'];
        Corpus::require(1 === preg_match('/^[a-zA-Z0-9_.-]+$/D', $id), "Invalid fixture identifier: $id");
        $sql[] = "SELECT '$id';";
        $sql[] = $query($row).';';
    }
    [$status, $output, $error] = run($command, implode("\n", $sql));
    $lines = explode("\n", $output);
    foreach ($rows as $index => $row) {
        $result = array_slice($lines, $index * 2, 2);
        Corpus::require($result === [$row['id'], 'ok'], "$name/{$row['id']}: ".implode(' ', $result)." $error");
    }
    Corpus::require(0 === $status, "$name: $error");
    echo "$name: ".count($rows)." verified by database\n";
}

/** Prove that matching bytes and graph are insufficient when the shape is invalid. */
function verifyInvalidPolygon(array $command): void
{
    $metadata = ['dimension' => 'XY', 'srid' => 0];
    $points = array_map(static fn (array $point): array => [
        'type' => 'POINT', 'coordinates' => $point, ...$metadata,
    ], [[0, 0], [2, 2], [0, 2], [2, 0], [0, 0]]);
    $graph = [
        'type' => 'POLYGON', ...$metadata,
        'children' => [['type' => 'LINESTRING', ...$metadata, 'children' => $points]],
    ];
    $wkt = 'POLYGON ((0 0, 2 2, 0 2, 2 0, 0 0))';
    $wkb = '0103000000010000000500000000000000000000000000000000000000'
        .'0000000000000040000000000000004000000000000000000000000000000040'
        .'0000000000000040000000000000000000000000000000000000000000000000';
    foreach (['Wkt', 'Ewkt', 'Wkb', 'Ewkb'] as $strategy) {
        $row = ['id' => 'self-intersecting-polygon', 'graph' => $graph, 'data' => str_ends_with($strategy, 'kt') ? $wkt : $wkb];
        $values = postgisValues($strategy, $row);
        [$status, $agreement, $error] = run($command, "SELECT ST_AsEWKB(a,'NDR') = ST_AsEWKB(e,'NDR') AND ST_AsEWKT(a) = ST_AsEWKT(e) $values;");
        Corpus::require(0 === $status && 't' === $agreement, "$strategy regression graph and representation disagree: $error");
        try {
            verify($command, $strategy, [$row], static fn (array $item): string => postgisQuery($strategy, $item));
        } catch (RuntimeException $exception) {
            Corpus::require(str_contains($exception->getMessage(), 'invalid geometry: Self-intersection'), "$strategy: ".$exception->getMessage());
            continue;
        }
        throw new RuntimeException("$strategy: invalid polygon passed the pre-suite");
    }
    echo "PostGIS regression: 4 matching but invalid polygon pairs rejected\n";
}

database(
    getenv('SPATIAL_AUDIT_POSTGIS_IMAGE') ?: 'postgis/postgis:16-3.5',
    ['--platform', 'linux/amd64', '-e', 'POSTGRES_PASSWORD=fixture'],
    ['env', 'PGPASSWORD=fixture', 'psql', '-h', '127.0.0.1', '-U', 'postgres', '-XAt', '-v', 'ON_ERROR_STOP=1'],
    static function (array $command): void {
        verifyInvalidPolygon($command);
        foreach (array_keys(Corpus::COUNTS) as $name) {
            if ('MySQL' !== $name) {
                verify($command, $name, Corpus::rows($name), static fn (array $row): string => postgisQuery(basename($name), $row));
            }
        }
    },
);

database(
    getenv('SPATIAL_AUDIT_MYSQL_IMAGE') ?: 'mysql:8.4',
    ['-e', 'MYSQL_ROOT_PASSWORD=fixture'],
    ['env', 'MYSQL_PWD=fixture', 'mysql', '-h', '127.0.0.1', '-uroot', '--batch', '--skip-column-names'],
    static fn (array $command) => verify($command, 'MySQL', Corpus::rows('MySQL'), mysqlQuery(...)),
);
