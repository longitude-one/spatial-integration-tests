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

/** A committed explicit representation and its independent expected graph. */
final readonly class Scenario
{
    /**
     * @param string $identifier stable corpus identifier
     * @param string $data       literal text or bytes
     * @param Node   $graph      independent geometry description
     * @param string $source     original corpus case
     * @param string $wkt        explicit MySQL textual oracle
     */
    public function __construct(public string $identifier, public string $data, public Node $graph, public string $source, public string $wkt)
    {
    }

    /**
     * Load only the named strategy's corpus; neither library generates inputs.
     *
     * @param string $strategy strategy directory name
     *
     * @return iterable<string, array{self}>
     */
    public static function cases(string $strategy): iterable
    {
        $json = file_get_contents(__DIR__.'/../Corpus/'.$strategy.'.json');
        \assert(\is_string($json));
        $rows = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($rows));
        foreach ($rows as $row) {
            \assert(\is_array($row));
            \assert(\is_string($row['id']) && \is_string($row['data']) && \is_string($row['source']));
            \assert(\is_array($row['graph']));
            /** @var array<string, mixed> $graph */
            $graph = $row['graph'];
            $data = $row['data'];
            if (\in_array($strategy, ['Wkb', 'Ewkb', 'MySQL'], true)) {
                $data = hex2bin($data);
                \assert(\is_string($data));
            }
            yield $row['id'] => [new self($row['id'], $data, Node::fromArray($graph), $row['source'], \is_string($row['wkt'] ?? null) ? $row['wkt'] : '')];
        }
    }
}
