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

namespace SpatialAudit;

/** Independent fixture rendering and checks. No Encoder or Decoder dependencies. */
final class Corpus
{
    public const COUNTS = [
        'Wkt' => 56, 'Ewkt' => 136, 'Wkb' => 68, 'Ewkb' => 136, 'MySQL' => 26,
        'Official/Wkt' => 6, 'Official/Wkb' => 3, 'Official/WkbXdr' => 1,
    ];
    public const ROOT = __DIR__.'/../tests/Corpus';

    private const DIMENSIONS = ['XY' => 2, 'XYZ' => 3, 'XYM' => 3, 'XYZM' => 4];
    private const MARKERS = ['XY' => '', 'XYZ' => ' Z', 'XYM' => ' M', 'XYZM' => ' ZM'];

    private const TYPES = [
        'POINT' => 1, 'LINESTRING' => 2, 'POLYGON' => 3, 'MULTIPOINT' => 4,
        'MULTILINESTRING' => 5, 'MULTIPOLYGON' => 6, 'GEOMETRYCOLLECTION' => 7,
        'TRIANGLE' => 17, 'POLYHEDRALSURFACE' => 15,
    ];

    public static function audit(): void
    {
        foreach (self::COUNTS as $name => $count) {
            $rows = self::rows($name);
            self::require(\count($rows) === $count && \count(array_unique(array_column($rows, 'id'))) === $count, "$name: invalid count or duplicate ID");
            $strategy = basename($name);
            foreach ($rows as $row) {
                try {
                    $graph = $row['graph'];
                    Topology::validate($graph);
                    $official = str_starts_with($name, 'Official/');
                    self::require(!$official || str_starts_with($row['source'], 'https://'), 'Missing official source URL');
                    $expected = match ($strategy) {
                        'Wkt' => self::wkt($graph),
                        'Ewkt' => ($graph['srid'] ? 'SRID='.$graph['srid'].';' : '').self::wkt($graph),
                        'MySQL' => bin2hex(pack('V', $graph['srid']).self::binary($graph)),
                        default => bin2hex(self::binary($graph, 'Ewkb' === $strategy, xdr: 'WkbXdr' === $strategy)),
                    };
                    $stored = $official && 'Wkt' === $strategy ? $row['wkt'] : $row['data'];
                    self::require($stored === $expected, 'Representation differs from independent graph');
                } catch (\Throwable $error) {
                    throw new \RuntimeException("$name/{$row['id']}: ".$error->getMessage(), previous: $error);
                }
            }
            echo "$name: $count fixtures verified\n";
        }
    }

    /** Encode the reference graph using explicit fixture byte order and type words. */
    public static function binary(array $node, bool $extended = false, bool $root = true, bool $xdr = false): string
    {
        $integer = $xdr ? 'N' : 'V';
        $offset = array_search($node['dimension'], array_keys(self::DIMENSIONS), true);
        $type = self::TYPES[$node['type']];
        $hasSrid = $extended && $root && 0 !== $node['srid'];
        if ($extended) {
            // EWKB uses the high bit for Z, the next bit for M.
            $type = self::TYPES[$node['type']] | [0, 0x80000000, 0x40000000, 0xC0000000][$offset];
        } else {
            $type += 1000 * $offset;
        }
        $bytes = \chr($xdr ? 0 : 1).pack($integer, $type | ($hasSrid ? 0x20000000 : 0));
        if ($hasSrid) {
            $bytes .= pack($integer, $node['srid']);
        }
        $ordinates = static fn (array $point): string => [] === $point['coordinates']
            ? str_repeat(hex2bin($xdr ? '7ff8000000000000' : '000000000000f87f'), self::DIMENSIONS[$point['dimension']])
            : pack($xdr ? 'E*' : 'e*', ...$point['coordinates']);
        if ('POINT' === $node['type']) {
            return $bytes.$ordinates($node);
        }
        $children = $node['children'];
        $bytes .= pack($integer, \count($children));
        foreach ($children as $child) {
            $bytes .= match ($node['type']) {
                'LINESTRING' => $ordinates($child),
                'POLYGON', 'TRIANGLE' => pack($integer, \count($child['children'])).implode('', array_map($ordinates, $child['children'])),
                default => self::binary($child, $extended, false, $xdr),
            };
        }

        return $bytes;
    }

    public static function require(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    public static function rows(string $name): array
    {
        return json_decode(file_get_contents(self::ROOT.'/'.$name.'.json'), true, flags: \JSON_THROW_ON_ERROR);
    }

    public static function wkt(array $node): string
    {
        return $node['type'].self::MARKERS[$node['dimension']].' '.self::body($node);
    }

    private static function body(array $node): string
    {
        if ('POINT' === $node['type']) {
            return [] === $node['coordinates'] ? 'EMPTY' : '('.self::coordinateText($node).')';
        }
        if ([] === $node['children']) {
            return 'EMPTY';
        }
        $render = match ($node['type']) {
            'LINESTRING' => self::coordinateText(...),
            'GEOMETRYCOLLECTION' => self::wkt(...),
            default => self::body(...),
        };

        return '('.implode(', ', array_map($render, $node['children'])).')';
    }

    private static function coordinateText(array $point): string
    {
        return implode(' ', array_map(static fn ($value) => \sprintf('%.15g', $value), $point['coordinates']));
    }
}
