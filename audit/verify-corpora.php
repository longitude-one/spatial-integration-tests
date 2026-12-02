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

require_once __DIR__.'/Corpus.php';
require_once __DIR__.'/Topology.php';

SpatialAudit\Corpus::audit();
