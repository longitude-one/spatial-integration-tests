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

$kind = $argv[1] ?? null;
$force = false;
$github = false;
$previous = null;
for ($index = 2; $index < $argc; ++$index) {
    switch ($argv[$index]) {
        case '--force':
            $force = true;
            break;
        case '--github-history':
            $github = true;
            break;
        case '--previous':
            $previous = $argv[++$index] ?? '';
            if ('' !== $previous && !str_starts_with($previous, '--')) {
                break;
            }
            // Fall through and print usage when the path is missing.
            // no break
        default:
            $kind = null;
            break 2;
    }
}
if (!in_array($kind, ['nightly', 'weekly'], true)) {
    fwrite(\STDERR, "Usage: php campaigns/run.php nightly|weekly [--force] [--previous REPORT]\n");
    exit(2);
}

$root = dirname(__DIR__);
$output = "$root/build/campaigns";
if (!is_dir($output) && !mkdir($output, 0o777, true) && !is_dir($output)) {
    fwrite(\STDERR, "Cannot create $output\n");
    exit(1);
}

$runtime = new Runtime();
$campaign = new Campaign($root, $runtime);
$report = $campaign->execute(
    $kind,
    $force,
    $github ? static fn (): ?array => $runtime->githubReport($kind) : ($previous ? static fn (): array => Runtime::read($previous) : null),
    static fn (array $data) => Runtime::write("$output/$kind.json", $data),
);
echo Runtime::encode($report);

exit(in_array($report['status'], ['success', 'skipped'], true) ? 0 : 1);
