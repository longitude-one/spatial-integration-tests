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

namespace LongitudeOne\SpatialIntegrationTests\Campaign;

require_once __DIR__.'/Runtime.php';

final class Campaign
{
    private const array IMAGES = [
        'mysql' => 'docker.io/library/mysql:8.4',
        'mariadb' => 'docker.io/library/mariadb:11.8',
        'postgis' => 'docker.io/postgis/postgis:16-3.5',
        'sqlserver' => 'mcr.microsoft.com/mssql/server:2022-latest',
    ];
    private const array INPUTS = [
        '.env', '.github/workflows/campaigns.yml', 'audit', 'campaigns', 'composer.json', 'composer.lock',
        'phpunit.xml', 'phpunit.xml.dist', 'tests',
    ];
    private const array PACKAGES = ['longitude-one/spatial-encoder', 'longitude-one/spatial-decoder'];

    public function __construct(private readonly string $root, private readonly Runtime $runtime)
    {
    }

    /** @param array<array{version_normalized: string}> $releases */
    public static function latestV1(string $package, array $releases): array
    {
        $latest = null;
        foreach ($releases as $release) {
            $version = $release['version_normalized'];
            if (preg_match('/^1\.\d+\.\d+\.\d+(?:-(?:alpha|beta|RC|patch)\d*)?$/D', $version)
                && (null === $latest || version_compare($version, $latest['version_normalized'], '>'))) {
                $latest = $release;
            }
        }

        return $latest ?? throw new \RuntimeException("$package has no published v1 version on Packagist");
    }

    public function execute(
        string $kind,
        bool $force = false,
        ?callable $previous = null,
        ?callable $persist = null,
        ?array $candidate = null,
        ?array $counterpart = null,
    ): array {
        $report = [
            'campaign' => $kind,
            'status' => 'interrupted',
            'stage' => 'preparation',
            'selected' => [],
            'environment' => [],
            'dependencies' => [],
        ];
        try {
            // Read before replacing the output, which can itself be the previous report.
            $prior = !$force && null === $candidate && null !== $previous ? $previous() : null;
            if (null !== $persist) {
                $persist($report);
            }
            $this->validate($kind, $prior, $report, $candidate, $counterpart);
        } catch (\Throwable $error) {
            $report['status'] = 'failure';
            $report['error'] = $error->getMessage();
        }
        if (null !== $persist) {
            $persist($report);
        }

        return $report;
    }

    private function validate(string $kind, ?array $prior, array &$report, ?array $candidate, ?array $counterpart): void
    {
        $revision = $this->runtime->command(['git', 'rev-parse', 'HEAD'], $this->root);
        $report['suite_revision'] = $revision;
        $candidates = [];
        if (null !== $counterpart && ('release' !== $kind || null === $candidate)) {
            throw new \RuntimeException('A counterpart requires a primary release candidate');
        }
        foreach (array_filter([$candidate, $counterpart]) as $input) {
            $selection = $this->runtime->localCandidate(...$input);
            $package = $selection['package'];
            if (!\in_array($package, self::PACKAGES, true) || isset($candidates[$package])) {
                throw new \RuntimeException("Unsupported or duplicate release candidate package: $package");
            }
            $report['candidate'] ??= $selection;
            $candidates[$package] = $selection;
        }
        if (null !== $counterpart) {
            $report['candidates'] = $candidates;
        }
        $tree = $this->runtime->command(['git', 'ls-tree', $revision, '--', ...self::INPUTS], $this->root);
        $report['environment'] = $this->runtime->environment();
        foreach (self::PACKAGES as $package) {
            $report['selected'][$package] = $candidates[$package]
                ?? $this->runtime->select(null === $candidate ? $kind : 'weekly', $package);
        }
        $report['environment']['images'] = array_map($this->runtime->pinnedImage(...), self::IMAGES);
        $report['fingerprint'] = hash('sha256', Runtime::encode([$report['selected'], $report['environment'], $tree]));

        $validation = $prior['validation'] ?? [];
        if (($prior['campaign'] ?? null) === $kind
            && \in_array($prior['status'] ?? null, ['success', 'skipped'], true)
            && ($validation['fingerprint'] ?? null) === $report['fingerprint']
            && !empty($validation['suite_revision']) && !empty($validation['dependencies'])) {
            $report['status'] = 'skipped';
            $report['stage'] = 'unchanged';
            $report['validation'] = $validation;
            $report['dependencies'] = $validation['dependencies'];

            return;
        }

        $this->runtime->withSuite($revision, $this->root, function (string $work) use (&$report): void {
            $this->runtime->prepare($work, $report['selected'], $report);
            $report['stage'] = 'tests';
            $this->runtime->testSuite($work, $report['environment']['images']);
        });
        $report['status'] = 'success';
        $report['stage'] = 'complete';
        $report['validation'] = [
            'fingerprint' => $report['fingerprint'],
            'suite_revision' => $revision,
            'dependencies' => $report['dependencies'],
            'run_id' => getenv('GITHUB_RUN_ID') ?: null,
        ];
    }
}
