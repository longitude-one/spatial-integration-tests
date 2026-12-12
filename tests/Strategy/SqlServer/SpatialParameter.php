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

use LongitudeOne\Core\Enum\GeometryTypeEnum;
use LongitudeOne\SpatialEncoder\Exception\UnsupportedDimensionException;
use LongitudeOne\SpatialEncoder\Exception\UnsupportedGeometryStructureException;
use LongitudeOne\SpatialEncoder\Strategy\SqlServerWktEncoderStrategy;
use LongitudeOne\SpatialEncoder\Strategy\WkbBinaryStrategy;
use LongitudeOne\SpatialIntegrationTests\Tests\Support\EncoderStrategies;
use LongitudeOne\SpatialTypes\Interfaces\CollectionInterface;
use LongitudeOne\SpatialTypes\Interfaces\LineStringInterface;
use LongitudeOne\SpatialTypes\Interfaces\PointInterface;
use LongitudeOne\SpatialTypes\Interfaces\PolygonInterface;
use LongitudeOne\SpatialTypes\Interfaces\SpatialInterface;

/** Exercise the private, single-string binding contract proposed for Doctrine. */
final class SpatialParameter
{
    /** A scalar expression for SELECT, INSERT and UPDATE with one positional parameter. */
    public const string EXPRESSION = '(SELECT CASE LEFT(token, 1)
        WHEN \'N\' THEN CAST(CONVERT(varbinary(max), payload, 2) AS {type})
        WHEN \'T\' THEN {type}::STGeomFromText(payload, srid)
        WHEN \'B\' THEN {type}::STGeomFromWKB(CONVERT(varbinary(max), payload, 2), srid)
        END
        FROM (VALUES (CONVERT(varchar(max), ?))) AS binding(token)
        CROSS APPLY (VALUES (CHARINDEX(\';\', token))) AS delimiter(pos)
        CROSS APPLY (VALUES (CONVERT(int, SUBSTRING(token, 2, pos - 2)),
            SUBSTRING(token, pos + 1, 2147483647))) AS parts(srid, payload))';

    public const string SOURCE = 'SELECT '.self::EXPRESSION.' AS value';

    /**
     * Select one public codec for the whole graph. SQL NULL bypasses the codecs.
     *
     * @param SpatialInterface|null $spatial value bound to the spatial column
     */
    public static function encode(?SpatialInterface $spatial): ?string
    {
        if (null === $spatial) {
            return null;
        }
        $family = $spatial->getFamily();
        $srid = $spatial->getSrid();
        if ($srid < 0 || $srid > 999_999 || ($family->isGeography() && ($srid < 4120 || $srid > 4999))) {
            throw new UnsupportedGeometryStructureException('SRID outside the supported SQL Server profile.');
        }

        [$populated, $emptyPoint] = self::inspect($spatial);
        if (!$populated) {
            return 'N;'.bin2hex(EncoderStrategies::sqlServer($family)->encode($spatial));
        }
        if ($emptyPoint) {
            return 'T'.$srid.';'.new SqlServerWktEncoderStrategy()->encode($spatial);
        }

        return 'B'.$srid.';'.bin2hex(new WkbBinaryStrategy()->encode($spatial));
    }

    /**
     * A missing ordinate in a populated position must not reach numeric WKB packing.
     *
     * @param PointInterface $point individual point or vertex
     */
    private static function emptyPoint(PointInterface $point): bool
    {
        $coordinates = $point->toArray();
        if (\in_array(null, $coordinates, true)) {
            throw new UnsupportedDimensionException('Every ordinate declared by the point dimension is required.');
        }

        return [] === $coordinates;
    }

    /**
     * Collect both facts independently. A collection of empty Points has no positions.
     *
     * @param SpatialInterface $shape root or descendant
     *
     * @return array{bool, bool} has positions, contains an empty Point
     */
    private static function inspect(SpatialInterface $shape): array
    {
        if ($shape instanceof PointInterface) {
            $empty = self::emptyPoint($shape);

            return [!$empty, $empty];
        }
        if ($shape instanceof CollectionInterface) {
            $populated = false;
            $emptyPoint = false;
            foreach ($shape->getElements() as $member) {
                [$hasPositions, $hasEmptyPoint] = self::inspect($member);
                $populated = $populated || $hasPositions;
                $emptyPoint = $emptyPoint || $hasEmptyPoint;
            }

            return [$populated, $emptyPoint];
        }
        $lines = match (true) {
            $shape instanceof PolygonInterface && GeometryTypeEnum::POLYGON === $shape->getType() => $shape->getRings(),
            $shape instanceof LineStringInterface => [$shape],
            default => throw new UnsupportedGeometryStructureException('Unsupported SQL Server shape.'),
        };
        $populated = false;
        foreach ($lines as $line) {
            foreach ($line->getPoints() as $vertex) {
                if (self::emptyPoint($vertex)) {
                    throw new UnsupportedGeometryStructureException('An empty vertex is invalid in a line or ring.');
                }
                $populated = true;
            }
        }

        return [$populated, false];
    }
}
