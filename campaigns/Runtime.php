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

class Runtime
{
    private const string SQLSERVER_PASSWORD = 'Integration-2026-Strong-Pass!';

    public static function decode(string $json): array
    {
        $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        if (!\is_array($data)) {
            throw new \RuntimeException('Expected a JSON object or array');
        }

        return $data;
    }

    public static function encode(array $data): string
    {
        return json_encode($data, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n";
    }

    public static function read(string $path): array
    {
        return self::decode(self::contents($path));
    }

    public static function write(string $path, array $data): void
    {
        $temporary = tempnam(\dirname($path), '.report-');
        if (false === $temporary) {
            throw new \RuntimeException("Cannot create a temporary file for $path");
        }
        try {
            if (false === file_put_contents($temporary, self::encode($data)) || !rename($temporary, $path)) {
                throw new \RuntimeException("Cannot write $path");
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function contents(string $path, mixed $context = null): string
    {
        $contents = file_get_contents($path, context: $context);
        if (false === $contents) {
            throw new \RuntimeException("Cannot read $path");
        }

        return $contents;
    }

    public function command(array $args, ?string $cwd = null): string
    {
        $output = tmpfile();
        if (false === $output) {
            throw new \RuntimeException('Cannot capture command output');
        }
        try {
            $this->checkProcess($args, $this->process($args, $cwd, [1 => $output]));
            rewind($output);
            $contents = stream_get_contents($output);
            if (false === $contents) {
                throw new \RuntimeException('Cannot read command output');
            }

            return trim($contents);
        } finally {
            fclose($output);
        }
    }

    public function environment(): array
    {
        $extensions = [];
        foreach (get_loaded_extensions() as $name) {
            $version = phpversion($name);
            $extensions[$name] = false === $version ? null : $version;
        }
        ksort($extensions);

        return [
            'os' => [php_uname('s'), php_uname('r'), php_uname('m')],
            'runner_image' => array_map(static fn (string $key): ?string => getenv($key) ?: null, [
                'ImageOS' => 'ImageOS',
                'ImageVersion' => 'ImageVersion',
            ]),
            'php' => ['version' => \PHP_VERSION, 'extensions' => $extensions],
            'composer' => $this->command(['composer', '--version', '--no-ansi']),
            'docker' => trim($this->command(['docker', 'info', '--format', '{{.ServerVersion}}'])),
            'sqlserver_odbc' => $this->command(['odbcinst', '-q', '-d', '-n', 'ODBC Driver 18 for SQL Server']),
        ];
    }

    public function fetch(string $url, ?string $notFound = null): array
    {
        $context = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true]]);
        $contents = self::contents($url, $context);
        $headers = http_get_last_response_headers();
        // Follow redirects and check the final response line.
        $status = 0;
        foreach ($headers ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+ (\d{3})/', $header, $match)) {
                $status = (int) $match[1];
            }
        }
        if (404 === $status && null !== $notFound) {
            throw new \RuntimeException($notFound);
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("HTTP $status from $url");
        }

        return self::decode($contents);
    }

    public function githubReport(string $kind): ?array
    {
        $repo = getenv('GITHUB_REPOSITORY');
        $branch = getenv('GITHUB_REF_NAME');
        $current = getenv('GITHUB_RUN_ID');
        if (!$repo || !$branch || !$current) {
            throw new \RuntimeException('GitHub campaign history requires a workflow run');
        }
        $name = "campaign-$kind";
        $query = http_build_query(['branch' => $branch, 'status' => 'completed', 'per_page' => 100]);
        $endpoint = "repos/$repo/actions/workflows/campaigns.yml/runs?$query";
        $pages = self::decode($this->command(['gh', 'api', '--paginate', '--slurp', $endpoint]));
        foreach ($pages as $page) {
            foreach ($page['workflow_runs'] as $workflow) {
                $id = (string) $workflow['id'];
                if ($id === $current || $workflow['display_title'] !== "Integration campaign · $kind") {
                    continue;
                }

                // A failed or cancelled run must trigger a retry even after an earlier success.
                return 'success' === $workflow['conclusion'] ? $this->githubArtifact($repo, $id, $name, $kind) : null;
            }
        }

        return null;
    }

    public function localCandidate(string $directory, string $commit, string $version): array
    {
        $repository = realpath($directory);
        if (false === $repository || !preg_match('/^[0-9a-f]{40}$/D', $commit)
            || !preg_match('/^1\.\d+\.\d+(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/D', $version)) {
            throw new \RuntimeException('Expected a local repository, full commit SHA and v1 release version');
        }
        if ($commit !== $this->command(['git', 'rev-parse', '--verify', "$commit^{commit}"], $repository)) {
            throw new \RuntimeException("Cannot resolve exact candidate commit $commit");
        }
        $manifest = self::decode($this->command(['git', 'show', "$commit:composer.json"], $repository));
        if (!\is_string($manifest['name'] ?? null)) {
            throw new \RuntimeException('The candidate Composer package has no name');
        }

        return ['package' => $manifest['name'], 'repository' => $repository, 'commit' => $commit, 'version' => $version, 'ref' => $commit];
    }

    public function pinnedImage(string $tag): string
    {
        $digest = $this->command(['docker', 'buildx', 'imagetools', 'inspect', $tag, '--format', '{{.Manifest.Digest}}']);
        if (!preg_match('/^sha256:[0-9a-f]{64}$/D', $digest)) {
            throw new \RuntimeException("Unexpected Docker image digest for $tag: $digest");
        }

        return strstr($tag, ':', true).'@'.$digest;
    }

    public function pinnedPackage(string $package, array $selected): array
    {
        $commit = $selected['commit'];
        $local = $selected['repository'] ?? null;
        $manifest = null === $local
            ? $this->fetch("https://raw.githubusercontent.com/$package/$commit/composer.json")
            : self::decode($this->command(['git', 'show', "$commit:composer.json"], $local));
        if ($manifest['name'] !== $package) {
            throw new \RuntimeException("Unexpected Composer package name at $package@$commit");
        }

        return [
            ...$manifest,
            'version' => $selected['version'],
            'source' => ['type' => 'git', 'url' => $local ?? "https://github.com/$package.git", 'reference' => $commit],
            ...(null === $local ? [
                'dist' => ['type' => 'zip', 'url' => "https://api.github.com/repos/$package/zipball/$commit", 'reference' => $commit],
            ] : []),
        ];
    }

    public function prepare(string $work, array $selected, array &$report): void
    {
        $manifest = self::read("$work/composer.json");
        $repositories = [];
        foreach ($selected as $package => $selection) {
            $repositories[] = ['type' => 'package', 'package' => $this->pinnedPackage($package, $selection)];
            $manifest['require-dev'][$package] = $selection['version'];
        }
        $manifest['repositories'] = [...$repositories, ...($manifest['repositories'] ?? [])];
        self::write("$work/composer.json", $manifest);
        $env = getenv();
        unset($env['GH_TOKEN']);
        $this->run(['composer', 'update', '--no-install', '--no-interaction'], $work, $env);
        $lock = self::read("$work/composer.lock");
        foreach ([...$lock['packages'], ...$lock['packages-dev']] as $package) {
            $report['dependencies'][$package['name']] = [
                'version' => $package['version'],
                'reference' => $package['source']['reference'] ?? $package['dist']['reference'] ?? null,
            ];
        }
        foreach ($selected as $package => $selection) {
            if (($report['dependencies'][$package] ?? null) !== [
                'version' => $selection['version'], 'reference' => $selection['commit'],
            ]) {
                throw new \RuntimeException("Composer resolved unexpected code for $package");
            }
        }
        $this->run(['composer', 'install', '--prefer-dist', '--no-interaction'], $work, $env);
    }

    public function select(string $kind, string $package): array
    {
        $repository = "https://github.com/$package.git";
        if ('nightly' === $kind) {
            $ref = 'refs/heads/main';
            $match = preg_split('/\s+/', $this->command(['git', 'ls-remote', '--exit-code', $repository, $ref]));
            if (($match[1] ?? null) !== $ref || 2 !== \count($match)) {
                throw new \RuntimeException("$package returned an unexpected main reference");
            }
            $commit = $match[0];
            $version = 'dev-main';
        } else {
            $release = Campaign::latestV1($package, $this->publishedReleases($package));
            $version = $ref = $release['version'] ?? null;
            $source = $release['source'] ?? null;
            if (!\is_string($version) || '' === $version || !\is_array($source)) {
                throw new \RuntimeException("$package has incomplete Packagist release metadata");
            }
            if (!\in_array($source['url'] ?? null, [$repository, "https://github.com/$package"], true)) {
                throw new \RuntimeException("$package has an unexpected Packagist source repository");
            }
            $commit = $source['reference'] ?? null;
        }
        if (!\is_string($commit) || !preg_match('/^[0-9a-f]{40}$/D', $commit)) {
            throw new \RuntimeException("$package has an invalid commit for $ref");
        }

        return ['ref' => $ref, 'commit' => $commit, 'version' => $version];
    }

    public function testSuite(string $work, array $images): void
    {
        $this->withDatabase('mysql', $images['mysql'], function (string $mysqlDsn) use ($work, $images): void {
            $this->withDatabase('mariadb', $images['mariadb'], function (string $mariaDsn) use ($work, $images, $mysqlDsn): void {
                $this->withSqlServer($images['sqlserver'], function (string $server) use ($work, $images, $mysqlDsn, $mariaDsn): void {
                    $env = getenv();
                    unset($env['GH_TOKEN']);
                    $env = [
                        ...$env,
                        'MYSQL_DSN' => $mysqlDsn,
                        'MYSQL_USER' => 'integration',
                        'MYSQL_PASSWORD' => 'integration',
                        'MARIADB_DSN' => $mariaDsn,
                        'MARIADB_USER' => 'integration',
                        'MARIADB_PASSWORD' => 'integration',
                        'SQLSERVER_SERVER' => $server,
                        'SQLSERVER_DSN' => "sqlsrv:Server=$server;Database=master;TrustServerCertificate=yes",
                        'SQLSERVER_USER' => 'sa',
                        'SQLSERVER_PASSWORD' => self::SQLSERVER_PASSWORD,
                        'SPATIAL_AUDIT_MYSQL_IMAGE' => $images['mysql'],
                        'SPATIAL_AUDIT_POSTGIS_IMAGE' => $images['postgis'],
                    ];
                    $this->run(['composer', 'test-local'], $work, $env);
                    $this->run(['composer', 'test-sqlserver'], $work, $env);
                });
            });
        });
    }

    public function withSuite(string $revision, string $root, callable $operation): void
    {
        $this->withDirectory(function (string $directory) use ($revision, $root, $operation): void {
            $work = "$directory/suite";
            mkdir($work);
            $archive = "$directory/suite.tar";
            $this->run(['git', 'archive', "--output=$archive", $revision], $root);
            $this->run(['tar', '-xf', $archive, '-C', $work]);
            $operation($work);
        });
    }

    private function checkProcess(array $args, int $status): void
    {
        if (0 !== $status) {
            throw new \RuntimeException(implode(' ', $args)." exited with status $status");
        }
    }

    private function githubArtifact(string $repo, string $id, string $name, string $kind): ?array
    {
        $endpoint = "repos/$repo/actions/runs/$id/artifacts?name=$name";
        $artifacts = self::decode($this->command(['gh', 'api', $endpoint]));
        foreach ($artifacts['artifacts'] as $artifact) {
            if (!$artifact['expired']) {
                return $this->withDirectory(function (string $directory) use ($repo, $id, $name, $kind): array {
                    $this->command(['gh', 'run', 'download', $id, '--repo', $repo, '--name', $name, '--dir', $directory]);

                    return self::read("$directory/$kind.json");
                });
            }
        }

        return null;
    }

    private function process(array $args, ?string $cwd, array $streams = [], ?array $env = null): int
    {
        $process = proc_open($args, [['file', '/dev/null', 'r']] + $streams, $pipes, $cwd, $env);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Cannot start '.$args[0]);
        }

        return proc_close($process);
    }

    private function publishedReleases(string $package): array
    {
        $catalog = $this->fetch("https://repo.packagist.org/p2/$package.json", "$package has no published v1 version on Packagist");
        $releases = $catalog['packages'][$package] ?? null;
        $format = $catalog['minified'] ?? null;
        if (!\is_array($releases) || !array_is_list($releases) || !\in_array($format, [null, 'composer/2.0'], true)) {
            throw new \RuntimeException("$package has an unexpected Packagist catalog format");
        }

        $version = [];
        foreach ($releases as $index => $entry) {
            if (!\is_array($entry)) {
                throw new \RuntimeException("$package has an invalid Packagist release entry");
            }
            // Composer v2 entries carry top-level changes from the previous expanded entry.
            $version = 'composer/2.0' === $format
                ? array_filter($entry + $version, static fn (mixed $value): bool => '__unset' !== $value)
                : $entry;
            if (!\is_string($version['version_normalized'] ?? null)) {
                throw new \RuntimeException("$package has an invalid Packagist release version");
            }
            $releases[$index] = $version;
        }

        return $releases;
    }

    private function run(array $args, ?string $cwd = null, ?array $env = null): void
    {
        $this->checkProcess($args, $this->process($args, $cwd, env: $env));
    }

    private function waitForDatabase(string $container, string $engine): void
    {
        $until = microtime(true) + 120;
        $command = [
            'docker', 'exec', '-e', 'MYSQL_PWD=integration', $container,
            $engine, '-h127.0.0.1', '-uintegration', 'spatial_integration', '-e', 'SELECT 1',
        ];
        do {
            if (0 === $this->process($command, null, [
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ])) {
                return;
            }
            sleep(1);
        } while (microtime(true) < $until);

        throw new \RuntimeException("The campaign $engine container did not become ready");
    }

    private function withDatabase(string $engine, string $image, callable $operation): void
    {
        $prefix = strtoupper($engine);
        $container = $this->command([
            'docker', 'run', '--rm', '-d', '-p', '127.0.0.1::3306',
            '-e', $prefix.'_ROOT_PASSWORD=integration-root', '-e', $prefix.'_PASSWORD=integration',
            '-e', $prefix.'_USER=integration', '-e', $prefix.'_DATABASE=spatial_integration', $image,
        ]);
        try {
            $this->waitForDatabase($container, $engine);
            $address = $this->command(['docker', 'port', $container, '3306/tcp']);
            $port = substr(strrchr($address, ':'), 1);
            $operation("mysql:host=127.0.0.1;port=$port;dbname=spatial_integration;charset=utf8mb4");
        } finally {
            $this->run(['docker', 'rm', '-f', $container]);
        }
    }

    private function withDirectory(callable $operation): mixed
    {
        $directory = sys_get_temp_dir().'/spatial-campaign-'.bin2hex(random_bytes(12));
        if (!mkdir($directory, 0o700)) {
            throw new \RuntimeException("Cannot create $directory");
        }
        try {
            return $operation($directory);
        } finally {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                if ($file->isDir() && !$file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($directory);
        }
    }

    private function withSqlServer(string $image, callable $operation): void
    {
        if (!\extension_loaded('pdo_sqlsrv') || !\extension_loaded('sqlsrv')) {
            throw new \RuntimeException('SQL Server requires the pdo_sqlsrv and sqlsrv PHP extensions');
        }
        $password = self::SQLSERVER_PASSWORD;
        $container = $this->command([
            'docker', 'run', '--rm', '-d', '--platform', 'linux/amd64', '-p', '127.0.0.1::1433',
            '-e', 'ACCEPT_EULA=Y', '-e', "MSSQL_SA_PASSWORD=$password", $image,
        ]);
        try {
            $address = $this->command(['docker', 'port', $container, '1433/tcp']);
            $server = '127.0.0.1,'.substr(strrchr($address, ':'), 1);
            $until = microtime(true) + 120;
            while (true) {
                try {
                    new \PDO("sqlsrv:Server=$server;Database=master;TrustServerCertificate=yes;LoginTimeout=2", 'sa', $password);
                    $operation($server);

                    return;
                } catch (\PDOException $error) {
                    if (microtime(true) >= $until) {
                        try {
                            $logs = $this->command(['docker', 'logs', '--tail', '30', $container]);
                        } catch (\RuntimeException) {
                            $logs = 'Container logs unavailable';
                        }
                        throw new \RuntimeException("The campaign SQL Server container did not become ready: {$error->getMessage()}\n$logs", previous: $error);
                    }
                    sleep(1);
                }
            }
        } finally {
            $this->run(['docker', 'rm', '-f', $container]);
        }
    }
}
