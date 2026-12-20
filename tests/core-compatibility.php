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

// Keep one set of test expectations for both supported Core namespaces.
foreach ([
    'CoordinateDimensionEnum',
    'GeometryTypeEnum',
    'SpatialModelEnum',
] as $enum) {
    $legacy = 'LongitudeOne\\Core\\Enum\\'.$enum;
    $current = 'LongitudeOne\\SpatialCore\\Enum\\'.$enum;
    if (!enum_exists($legacy) && enum_exists($current)) {
        class_alias($current, $legacy);
    }
}
