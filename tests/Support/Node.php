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

use LongitudeOne\Core\Enum\CoordinateDimensionEnum;
use LongitudeOne\Core\Enum\SpatialModelEnum;
use LongitudeOne\SpatialTypes\Builder\SpatialBuilder;
use LongitudeOne\SpatialTypes\Interfaces\SpatialInterface;
use UnexpectedValueException as InvalidFixture;

/** Independent, authored graph; never reconstructed with the decoder under test. */
final readonly class Node
{
    /**
     * @param string $type        geometry name
     * @param string $dimension   coordinate layout
     * @param int    $srid        spatial reference
     * @param array  $coordinates point ordinates
     * @param array  $children    ordered components
     *
     * @phpstan-param list<float> $coordinates
     * @phpstan-param list<Node> $children
     */
    public function __construct(
        public string $type,
        public string $dimension,
        public int $srid,
        public array $coordinates,
        public array $children,
    ) {
    }

    /**
     * Read the committed JSON graph with explicit boundary type checks.
     *
     * @param array<mixed> $graph authored graph
     */
    public static function fromArray(array $graph): self
    {
        \assert(\is_string($graph['type']));
        \assert(\is_string($graph['dimension']));
        \assert(\is_int($graph['srid']));
        $coordinates = [];
        foreach (self::values($graph, 'coordinates') as $ordinate) {
            \assert(\is_int($ordinate) || \is_float($ordinate));
            $coordinates[] = (float) $ordinate;
        }
        $children = [];
        foreach (self::values($graph, 'children') as $child) {
            \assert(\is_array($child));
            $children[] = self::fromArray($child);
        }

        return new self($graph['type'], $graph['dimension'], $graph['srid'], $coordinates, $children);
    }

    /**
     * Access one optional graph list.
     *
     * @param array<mixed> $graph graph node
     * @param string       $key   list name
     *
     * @return array<mixed>
     */
    private static function values(array $graph, string $key): array
    {
        $values = $graph[$key] ?? [];
        \assert(\is_array($values));

        return $values;
    }

    /**
     * Construct all graph nodes explicitly using the public builder.
     *
     * @param SpatialModelEnum $family  Geometry or Geography
     * @param bool             $mutable requested representation
     */
    public function build(SpatialModelEnum $family, bool $mutable): SpatialInterface
    {
        $dimension = \constant(CoordinateDimensionEnum::class.'::'.$this->dimension);
        \assert($dimension instanceof CoordinateDimensionEnum);
        $builder = SpatialBuilder::create()->dimension($dimension)->family($family)->srid($this->srid);
        $builder = $mutable ? $builder->mutable() : $builder->immutable();
        $children = array_map(static fn (self $child): SpatialInterface => $child->build($family, $mutable), $this->children);

        if ('POINT' === $this->type) {
            return $this->buildPoint($builder, $dimension);
        }

        return $this->buildAggregate($builder, $children);
    }

    /**
     * Construct one aggregate from explicitly constructed children.
     *
     * @param SpatialBuilder $builder  explicit construction context
     * @param array          $children ordered geometry nodes
     *
     * @phpstan-param list<SpatialInterface> $children
     */
    private function buildAggregate(SpatialBuilder $builder, array $children): SpatialInterface
    {
        return match ($this->type) {
            'LINESTRING' => $builder->createLineString($children),
            'POLYGON' => $builder->createPolygon($children),
            'MULTIPOINT' => $builder->createMultiPoint($children),
            'MULTILINESTRING' => $builder->createMultiLineString($children),
            'MULTIPOLYGON' => $builder->createMultiPolygon($children),
            'GEOMETRYCOLLECTION' => $builder->createCollection($children),
            'TRIANGLE' => $builder->createTriangle($children),
            'POLYHEDRALSURFACE' => $builder->createPolyhedralSurface($children),
            default => throw new InvalidFixture('Uninventoried geometry '.$this->type),
        };
    }

    /**
     * Construct a point using named Z and M slots.
     *
     * @param SpatialBuilder          $builder   explicit construction context
     * @param CoordinateDimensionEnum $dimension ordinate layout
     */
    private function buildPoint(SpatialBuilder $builder, CoordinateDimensionEnum $dimension): SpatialInterface
    {
        return $builder->point(
            $this->coordinates[0] ?? null,
            $this->coordinates[1] ?? null,
            $dimension->hasZ() ? ($this->coordinates[2] ?? null) : null,
            $dimension->hasM() ? ($this->coordinates[$dimension->hasZ() ? 3 : 2] ?? null) : null,
        );
    }
}
