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
use LongitudeOne\SpatialIntegrationTests\Tests\Support\Node;

/** Authored source geometry shared by SQL's text constructor and the PHP builder. */
final readonly class NativeCase
{
    /**
     * @param Node   $graph  independent graph
     * @param string $wkt    SQL Server text constructor input
     * @param array  $points flattened ordinates in SQL STPointN order
     *
     * @phpstan-param list<list<float>> $points
     */
    public function __construct(public Node $graph, public string $wkt, public array $points)
    {
    }

    /**
     * Construct the seven non-empty Simple Features cases.
     *
     * @param CoordinateDimensionEnum $dimension requested layout
     * @param int                     $srid      spatial reference for every member
     *
     * @return iterable<string, self>
     */
    public static function baseline(CoordinateDimensionEnum $dimension, int $srid): iterable
    {
        $point = self::point(2, 48, $dimension, $srid);
        $otherPoint = self::point(3, 49, $dimension, $srid);
        $line = self::aggregate('LINESTRING', [$point, $otherPoint], $dimension, $srid);
        $otherLine = self::aggregate('LINESTRING', [$otherPoint, self::point(4, 49, $dimension, $srid)], $dimension, $srid);
        $polygon = self::polygon($dimension, $srid);
        $otherPolygon = self::aggregate('POLYGON', [self::ring([[6, 0], [8, 0], [8, 2], [6, 2], [6, 0]], $dimension, $srid)], $dimension, $srid);
        $multiPoint = self::aggregate('MULTIPOINT', [$point, $otherPoint], $dimension, $srid);
        $multiLine = self::aggregate('MULTILINESTRING', [$line, $otherLine], $dimension, $srid);
        $multiPolygon = self::aggregate('MULTIPOLYGON', [$polygon, $otherPolygon], $dimension, $srid);
        $nested = self::aggregate('GEOMETRYCOLLECTION', [$line, $otherPoint], $dimension, $srid);
        $collection = self::aggregate('GEOMETRYCOLLECTION', [$point, $nested, $polygon], $dimension, $srid);

        foreach ([$point, $line, $polygon, $multiPoint, $multiLine, $multiPolygon, $collection] as $case) {
            yield $case->graph->type => $case;
        }
    }

    /**
     * Construct a typed EMPTY value.
     *
     * @param string                  $type      Simple Features type
     * @param CoordinateDimensionEnum $dimension requested layout
     * @param int                     $srid      spatial reference
     */
    public static function empty(string $type, CoordinateDimensionEnum $dimension, int $srid): self
    {
        return new self(new Node($type, $dimension->name, $srid, [], []), $type.' EMPTY', []);
    }

    /**
     * Exercise long payloads on every path without exceeding geographic coordinate bounds.
     *
     * @param int $srid spatial reference for the column
     *
     * @return iterable<string, self>
     */
    public static function largeValues(int $srid): iterable
    {
        $dimension = CoordinateDimensionEnum::XY;
        $empty = self::empty('POINT', $dimension, $srid);
        $members = array_fill(0, 500, $empty);
        yield 'N' => self::aggregate('MULTIPOINT', $members, $dimension, $srid);
        $points = [];
        for ($index = 0; $index < 600; ++$index) {
            $points[] = self::point($index % 100, intdiv($index, 100), $dimension, $srid);
        }
        yield 'B' => self::aggregate('MULTIPOINT', $points, $dimension, $srid);
        yield 'T' => self::aggregate('MULTIPOINT', [...$members, ...$points], $dimension, $srid);
    }

    /**
     * Construct a complete point with distinct Z and M values.
     *
     * @param int                     $first     first public ordinate
     * @param int                     $second    second public ordinate
     * @param CoordinateDimensionEnum $dimension requested layout
     * @param int                     $srid      spatial reference
     */
    public static function point(int $first, int $second, CoordinateDimensionEnum $dimension, int $srid): self
    {
        $parts = [$first, $second];
        $coordinates = [(float) $first, (float) $second];
        if ($dimension->hasZ()) {
            $parts[] = $first + 5;
            $coordinates[] = (float) ($first + 5);
        }
        if ($dimension->hasM()) {
            if (!$dimension->hasZ()) {
                $parts[] = 'NULL';
            }
            $parts[] = $second + 11;
            $coordinates[] = (float) ($second + 11);
        }

        return new self(new Node('POINT', $dimension->name, $srid, $coordinates, []), 'POINT ('.implode(' ', $parts).')', [$coordinates]);
    }

    /**
     * Specify the expected route independently of the parameter selector.
     *
     * @param CoordinateDimensionEnum $dimension declared coordinate layout
     * @param int                     $srid      common reference
     *
     * @return iterable<string, array{string, self}>
     */
    public static function writes(CoordinateDimensionEnum $dimension, int $srid): iterable
    {
        $baseline = iterator_to_array(self::baseline($dimension, $srid));
        $empty = [];
        foreach ($baseline as $type => $case) {
            $empty[$type] = self::empty($type, $dimension, $srid);
            yield $type => ['B', $case];
            yield $type.'-EMPTY' => ['N', $empty[$type]];
        }

        $point = $baseline['POINT'];
        $other = self::point(3, 49, $dimension, $srid);
        $blank = $empty['POINT'];
        $allEmpty = self::aggregate('GEOMETRYCOLLECTION', [$blank, $empty['LINESTRING']], $dimension, $srid);
        $nestedEmpty = self::aggregate('GEOMETRYCOLLECTION', [$empty['GEOMETRYCOLLECTION'], $empty['MULTIPOINT']], $dimension, $srid);
        yield 'empty descendants' => ['N', $allEmpty];
        yield 'empty collections' => ['N', $nestedEmpty];
        yield 'nested all empty' => ['N', self::aggregate('GEOMETRYCOLLECTION', [$allEmpty, $empty['POLYGON']], $dimension, $srid)];
        foreach (['POINT', 'LINESTRING', 'POLYGON'] as $type) {
            yield 'all empty MULTI'.$type => ['N', self::aggregate('MULTI'.$type, [$empty[$type], $empty[$type]], $dimension, $srid)];
        }

        foreach (['MULTIPOINT', 'GEOMETRYCOLLECTION'] as $type) {
            yield $type.' first' => ['T', self::aggregate($type, [$blank, $point], $dimension, $srid)];
            yield $type.' middle' => ['T', self::aggregate($type, [$point, $blank, $other], $dimension, $srid)];
            yield $type.' last' => ['T', self::aggregate($type, [$point, $blank], $dimension, $srid)];
        }
        $multi = self::aggregate('MULTIPOINT', [$blank, $point, $blank], $dimension, $srid);
        yield 'nested empty point' => ['T', self::aggregate('GEOMETRYCOLLECTION', [$point, $allEmpty], $dimension, $srid)];
        yield 'nested multipoint' => ['T', self::aggregate('GEOMETRYCOLLECTION', [$multi, $baseline['LINESTRING']], $dimension, $srid)];

        yield 'three vertices' => ['B', self::aggregate('LINESTRING', [$point, $other, self::point(4, 49, $dimension, $srid)], $dimension, $srid)];
        foreach (['LINESTRING', 'POLYGON', 'MULTIPOINT', 'MULTIPOLYGON', 'GEOMETRYCOLLECTION'] as $type) {
            yield 'populated with empty '.$type => ['B', self::aggregate('GEOMETRYCOLLECTION', [$point, $empty[$type]], $dimension, $srid)];
        }
        yield 'nested no empty point' => ['B', self::aggregate('GEOMETRYCOLLECTION', [$point, $nestedEmpty], $dimension, $srid)];
        foreach (['LINESTRING', 'POLYGON'] as $type) {
            yield 'mixed MULTI'.$type => ['B', self::aggregate('MULTI'.$type, [$empty[$type], $baseline[$type]], $dimension, $srid)];
        }
    }

    /**
     * Construct the aggregate and render SQL Server's WKT nesting syntax.
     *
     * @param string                  $type      shape type
     * @param array                   $children  explicit ordered children
     * @param CoordinateDimensionEnum $dimension requested layout
     * @param int                     $srid      spatial reference
     *
     * @phpstan-param list<self> $children
     */
    private static function aggregate(string $type, array $children, CoordinateDimensionEnum $dimension, int $srid): self
    {
        $parts = [];
        $points = [];
        $nodes = [];
        foreach ($children as $child) {
            $parts[] = self::memberText($type, $child->wkt);
            array_push($points, ...$child->points);
            $nodes[] = $child->graph;
        }

        return new self(new Node($type, $dimension->name, $srid, [], $nodes), $type.' ('.implode(', ', $parts).')', $points);
    }

    /**
     * Remove member type keywords where the enclosing WKT already identifies them.
     *
     * @param string $parent enclosing type
     * @param string $wkt    member with type keyword
     */
    private static function memberText(string $parent, string $wkt): string
    {
        if ('GEOMETRYCOLLECTION' === $parent) {
            return $wkt;
        }
        if (str_ends_with($wkt, ' EMPTY')) {
            return 'EMPTY';
        }
        $offset = strpos($wkt, '(');
        \assert(false !== $offset);

        return 'LINESTRING' === $parent ? substr($wkt, $offset + 1, -1) : substr($wkt, $offset);
    }

    /**
     * Construct a polygon with an exterior and an interior ring oriented for Geography.
     *
     * @param CoordinateDimensionEnum $dimension requested layout
     * @param int                     $srid      spatial reference
     */
    private static function polygon(CoordinateDimensionEnum $dimension, int $srid): self
    {
        return self::aggregate('POLYGON', [
            self::ring([[0, 0], [4, 0], [4, 4], [0, 4], [0, 0]], $dimension, $srid),
            self::ring([[1, 1], [1, 2], [2, 2], [2, 1], [1, 1]], $dimension, $srid),
        ], $dimension, $srid);
    }

    /**
     * Construct a ring with ordered and explicitly closed coordinates.
     *
     * @param list<array{int, int}>   $coordinates ring vertices
     * @param CoordinateDimensionEnum $dimension   requested layout
     * @param int                     $srid        spatial reference
     */
    private static function ring(array $coordinates, CoordinateDimensionEnum $dimension, int $srid): self
    {
        $points = array_map(static fn (array $position): self => self::point($position[0], $position[1], $dimension, $srid), $coordinates);

        return self::aggregate('LINESTRING', $points, $dimension, $srid);
    }
}
