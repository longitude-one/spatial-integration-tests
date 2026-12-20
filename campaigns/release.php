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

use LongitudeOne\SpatialIntegrationTests\Campaign\Campaign;
use LongitudeOne\SpatialIntegrationTests\Campaign\Runtime;

require __DIR__.'/Campaign.php';

if (5 !== $argc && (9 !== $argc || '--with-candidate' !== $argv[5])) {
    fwrite(\STDERR, "Usage: php campaigns/release.php REPOSITORY COMMIT VERSION REPORT [--with-candidate REPOSITORY COMMIT VERSION]\n");
    exit(2);
}

[, $repository, $commit, $version, $output] = $argv;
$campaign = new Campaign(dirname(__DIR__), new Runtime());
$report = $campaign->execute(
    'release',
    persist: static fn (array $data) => Runtime::write($output, $data),
    candidate: [$repository, $commit, $version],
    counterpart: 9 === $argc ? array_slice($argv, 6) : null,
);
echo Runtime::encode($report);

exit('success' === $report['status'] ? 0 : 1);
