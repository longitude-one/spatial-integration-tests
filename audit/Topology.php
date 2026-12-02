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

/** Structural and planar checks for the shapes used in this fixture corpus. */
final class Topology
{
    private const CHILD_TYPES = [
        'LINESTRING' => 'POINT', 'POLYGON' => 'LINESTRING', 'TRIANGLE' => 'LINESTRING',
        'MULTIPOINT' => 'POINT', 'MULTILINESTRING' => 'LINESTRING',
        'MULTIPOLYGON' => 'POLYGON', 'POLYHEDRALSURFACE' => 'POLYGON',
        'GEOMETRYCOLLECTION' => null,
    ];

    public static function validate(array $node): void
    {
        $type = $node['type'];
        $size = ['XY' => 2, 'XYZ' => 3, 'XYM' => 3, 'XYZM' => 4][$node['dimension']] ?? 0;
        Corpus::require($size > 0 && \is_int($node['srid']) && $node['srid'] >= 0 && $node['srid'] <= 0xFFFFFFFF, 'Invalid dimension or SRID');
        if ('POINT' === $type) {
            $coordinates = $node['coordinates'];
            Corpus::require([] === $coordinates || \count($coordinates) === $size, 'Invalid point arity');
            foreach ($coordinates as $value) {
                Corpus::require((\is_int($value) || \is_float($value)) && is_finite($value), 'Invalid ordinate');
            }

            return;
        }
        Corpus::require(\array_key_exists($type, self::CHILD_TYPES), 'Unknown geometry type');
        $children = $node['children'];
        $childType = self::CHILD_TYPES[$type];
        foreach ($children as $child) {
            Corpus::require($child['dimension'] === $node['dimension'] && $child['srid'] === $node['srid'], 'Child metadata differs');
            Corpus::require(null === $childType || $child['type'] === $childType, 'Unexpected child type');
            self::validate($child);
        }
        if ([] === $children) {
            return;
        }
        match ($type) {
            'LINESTRING' => self::line($children),
            'POLYGON', 'TRIANGLE' => self::polygon($children, 'TRIANGLE' === $type),
            'MULTIPOLYGON' => self::multiPolygon($children),
            'POLYHEDRALSURFACE' => self::surface($children),
            default => null,
        };
    }

    private static function inside(array $point, array $ring): bool
    {
        $inside = false;
        foreach (self::segments($ring) as [$a, $b]) {
            Corpus::require(!self::onSegment($a, $b, $point), 'Hole touches ring');
            if (($a[1] > $point[1]) !== ($b[1] > $point[1])
                && $point[0] < ($b[0] - $a[0]) * ($point[1] - $a[1]) / ($b[1] - $a[1]) + $a[0]) {
                $inside = !$inside;
            }
        }

        return $inside;
    }

    private static function intersects(array $a, array $b, array $c, array $d): bool
    {
        return self::onSegment($a, $b, $c) || self::onSegment($a, $b, $d)
            || self::onSegment($c, $d, $a) || self::onSegment($c, $d, $b)
            || ((self::orientation($a, $b, $c) > 0) !== (self::orientation($a, $b, $d) > 0)
                && (self::orientation($c, $d, $a) > 0) !== (self::orientation($c, $d, $b) > 0));
    }

    private static function line(array $children): void
    {
        $points = array_column($children, 'coordinates');
        Corpus::require(\count($points) >= 2 && !\in_array([], $points, true) && \count(array_unique(array_map(json_encode(...), $points))) >= 2, 'Invalid line vertices');
    }

    private static function multiPolygon(array $children): void
    {
        // This corpus uses components with disjoint planar bounding boxes.
        $rings = [];
        foreach ($children as $polygon) {
            if ([] !== $polygon['children']) {
                $rings[] = array_column($polygon['children'][0]['children'], 'coordinates');
            }
        }
        foreach ($rings as $index => $first) {
            foreach (\array_slice($rings, $index + 1) as $second) {
                $separated = false;
                foreach ([0, 1] as $axis) {
                    $a = array_column($first, $axis);
                    $b = array_column($second, $axis);
                    $separated = $separated || max($a) < min($b) || max($b) < min($a);
                }
                Corpus::require($separated, 'MultiPolygon component bounds overlap');
            }
        }
    }

    private static function onSegment(array $a, array $b, array $c): bool
    {
        return 0.0 === self::orientation($a, $b, $c)
            && min($a[0], $b[0]) <= $c[0] && $c[0] <= max($a[0], $b[0])
            && min($a[1], $b[1]) <= $c[1] && $c[1] <= max($a[1], $b[1]);
    }

    private static function orientation(array $a, array $b, array $c): float
    {
        return ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
    }

    private static function polygon(array $children, bool $triangle): void
    {
        $rings = array_map(static fn (array $ring): array => array_column($ring['children'], 'coordinates'), $children);
        Corpus::require(!$triangle || (1 === \count($rings) && 4 === \count($rings[0])), 'Invalid triangle ring');
        foreach ($rings as $index => $ring) {
            Corpus::require(\count($ring) >= 4 && $ring[0] == $ring[array_key_last($ring)], 'Unclosed or short ring');
            $segments = self::segments($ring);
            $area = 0;
            foreach ($segments as $i => [$a, $b]) {
                Corpus::require($a != $b, 'Repeated adjacent vertex');
                $area += $a[0] * $b[1] - $b[0] * $a[1];
                foreach ($segments as $j => [$c, $d]) {
                    if ($j > $i + 1 && !(0 === $i && $j === array_key_last($segments))) {
                        Corpus::require(!self::intersects($a, $b, $c, $d), 'Self-intersecting ring');
                    }
                }
            }
            Corpus::require(0 != $area, 'Degenerate planar ring');
            if (0 === $index) {
                continue;
            }
            foreach (\array_slice($ring, 0, -1) as $point) {
                Corpus::require(self::inside($point, $rings[0]), 'Hole outside exterior');
            }
            foreach (\array_slice($rings, 0, $index) as $otherIndex => $other) {
                foreach ($segments as [$a, $b]) {
                    foreach (self::segments($other) as [$c, $d]) {
                        Corpus::require(!self::intersects($a, $b, $c, $d), 'Rings intersect');
                    }
                }
                Corpus::require(0 === $otherIndex || (!self::inside($ring[0], $other) && !self::inside($other[0], $ring)), 'Nested holes');
            }
        }
    }

    private static function segments(array $ring): array
    {
        return array_map(null, \array_slice($ring, 0, -1), \array_slice($ring, 1));
    }

    private static function surface(array $children): void
    {
        // The modeled surfaces consist of two triangular patches sharing one edge.
        Corpus::require(2 === \count($children), 'Expected two surface patches');
        foreach ($children as $patch) {
            Corpus::require(1 === \count($patch['children']) && 4 === \count($patch['children'][0]['children']), 'Expected a triangular patch');
        }
        [$first, $second] = array_map(static fn (array $patch): array => \array_slice(array_column($patch['children'][0]['children'], 'coordinates'), 0, -1), $children);
        $common = array_filter($first, static fn (array $point): bool => \in_array($point, $second));
        Corpus::require(2 === \count($common), 'Surface patches must share an edge');
        [$a, $b] = array_values($common);
        [$c] = array_values(array_filter($first, static fn (array $point): bool => !\in_array($point, $common)));
        [$d] = array_values(array_filter($second, static fn (array $point): bool => !\in_array($point, $common)));
        Corpus::require(self::orientation($a, $b, $c) * self::orientation($a, $b, $d) < 0, 'Surface patch interiors overlap');
    }
}
