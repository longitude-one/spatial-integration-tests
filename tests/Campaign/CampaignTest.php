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

namespace LongitudeOne\SpatialIntegrationTests\Tests\Campaign;

use LongitudeOne\SpatialIntegrationTests\Campaign\Campaign;
use LongitudeOne\SpatialIntegrationTests\Campaign\Runtime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator as DirectoryEntries;
use RecursiveIteratorIterator as ChildFirstIterator;
use RuntimeException as CampaignFailure;

/** Controlled package selection, history and campaign execution. */
final class CampaignTest extends TestCase
{
    private const string DECODER = 'longitude-one/spatial-decoder';
    private const string ENCODER = 'longitude-one/spatial-encoder';

    private string $commit = 'encoder-revision-a';

    /** @var array<string, string|false> prior values reinstalled after tests */
    private array $environmentBefore = [];

    private int $executions = 0;

    private string $failure = '';

    private string $php = '8.4.0';

    private string $revision = 'suite-revision-a';

    private string $tree = 'tracked suite';

    /** Load the same campaign implementation used by the standalone CLI. */
    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__, 2).'/campaigns/Runtime.php';
        require_once \dirname(__DIR__, 2).'/campaigns/Campaign.php';
    }

    /** Restore environment values changed by the history tests. */
    protected function tearDown(): void
    {
        foreach ($this->environmentBefore as $name => $old) {
            putenv(false === $old ? $name : "$name=$old");
        }
    }

    /** @return iterable<string, array{string}> */
    public static function rootConfigurations(): iterable
    {
        yield 'local override' => ['phpunit.xml'];
        yield 'distributed configuration' => ['phpunit.xml.dist'];
    }

    /**
     * Return GitHub responses and materialize the downloaded report.
     *
     * @param string[]                                                        $command GitHub CLI arguments
     * @param list<array{id: int, display_title: string, conclusion: string}> $runs    prior GitHub runs
     * @param array<string, mixed>                                            $prior   expected downloaded report
     */
    private static function historyCommand(array $command, array $runs, array $prior): string
    {
        $last = end($command);
        self::assertIsString($last);
        if (\in_array('--slurp', $command, true)) {
            self::assertStringContainsString('branch=main', $last);

            return self::json([['workflow_runs' => $runs]]);
        }

        if ('api' === $command[1]) {
            self::assertStringEndsWith('runs/1/artifacts?name=campaign-weekly', $command[2]);

            return self::json(['artifacts' => [['expired' => false]]]);
        }

        self::assertSame('1', $command[3]);
        file_put_contents($last.'/weekly.json', self::json($prior));

        return '';
    }

    /**
     * Serialize controlled inputs.
     *
     * @param array<array-key, mixed> $value fixture data
     */
    private static function json(array $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR);
    }

    /**
     * Model a published version entry.
     *
     * @param string $version    displayed version
     * @param string $normalized normalized version
     *
     * @return array{version: string, version_normalized: string}
     */
    private static function release(string $version, string $normalized): array
    {
        return ['version' => $version, 'version_normalized' => $normalized];
    }

    /**
     * Delete the temporary Git repository.
     *
     * @param string $root isolated repository root
     */
    private static function removeRepository(string $root): void
    {
        $paths = new ChildFirstIterator(
            new DirectoryEntries($root, \FilesystemIterator::SKIP_DOTS),
            ChildFirstIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            if (!$path instanceof \SplFileInfo) {
                throw new CampaignFailure("Cannot inspect the temporary repository $root");
            }
            if ($path->isDir()) {
                rmdir($path->getPathname());

                continue;
            }
            unlink($path->getPathname());
        }
        rmdir($root);
    }

    /**
     * Model a completed GitHub workflow.
     *
     * @param int    $runId      workflow run ID
     * @param string $kind       campaign type
     * @param string $conclusion workflow result
     *
     * @return array{id: int, display_title: string, conclusion: string}
     */
    private static function workflow(int $runId, string $kind, string $conclusion): array
    {
        return ['id' => $runId, 'display_title' => 'Integration campaign · '.$kind, 'conclusion' => $conclusion];
    }

    /** Invalidate a prior success after each relevant kind of input change. */
    public function testChangesToReferencesSuiteOrEnvironmentTriggerTests(): void
    {
        $campaign = $this->campaign();
        $previous = $campaign->execute('nightly');
        $this->commit = 'changed encoder';
        $previous = $campaign->execute('nightly', previous: static fn (): array => $previous);
        self::assertSame('success', $previous['status']);
        $this->tree = 'changed suite';
        $previous = $campaign->execute('nightly', previous: static fn (): array => $previous);
        self::assertSame('success', $previous['status']);
        $this->php = '8.4.1';
        self::assertSame('success', $campaign->execute('nightly', previous: static fn (): array => $previous)['status']);
        self::assertSame(4, $this->executions);
    }

    /**
     * A configuration-only commit must invalidate the previous validation.
     *
     * @param string $filename root PHPUnit configuration path
     */
    #[DataProvider('rootConfigurations')]
    public function testChangesToRootPhpunitConfigurationTriggerTests(string $filename): void
    {
        $root = sys_get_temp_dir().'/campaign-configuration-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0o700));
        $git = new Runtime();
        try {
            $git->command(['git', 'init', '--quiet', '--template='], $root);
            $this->commitConfiguration($git, $root, $filename, '<phpunit stopOnFailure="false"/>');
            $campaign = $this->campaign($root, $git->command(...));
            $first = $campaign->execute('nightly');
            self::assertSame('success', $first['status']);
            self::assertSame('skipped', $campaign->execute('nightly', previous: static fn (): array => $first)['status']);

            $this->commitConfiguration($git, $root, $filename, '<phpunit stopOnFailure="true"/>');
            self::assertSame($filename, $git->command(['git', 'diff', '--name-only', 'HEAD~', 'HEAD'], $root));
            $changed = $campaign->execute('nightly', previous: static fn (): array => $first);
            self::assertSame('success', $changed['status']);
            self::assertNotSame($first['fingerprint'], $changed['fingerprint']);
            self::assertSame(2, $this->executions);
        } finally {
            self::removeRepository($root);
        }
    }

    /** Validate both local candidates in the same execution. */
    public function testCoordinatedRelease(): void
    {
        $decoder = str_repeat('d', 40);
        $encoder = str_repeat('e', 40);
        $report = $this->campaign()->execute(
            'release',
            candidate: ['/decoder', $decoder, '1.0.0-RC.3'],
            counterpart: ['/encoder', $encoder, '1.0.0-RC.4'],
        );

        self::assertSame('success', $report['status']);
        self::assertSame('complete', $report['stage']);
        self::assertSame($report['candidate'], $report['candidates'][self::DECODER]);
        self::assertEquals($report['candidates'], $report['selected']);
        self::assertSame(['version' => '1.0.0-RC.3', 'reference' => $decoder], $report['dependencies'][self::DECODER]);
        self::assertSame(['version' => '1.0.0-RC.4', 'reference' => $encoder], $report['dependencies'][self::ENCODER]);
    }

    /** Ignore failed or interrupted reports and isolate the two campaign histories. */
    public function testFailedAndInterruptedReportsDoNotPreventRetries(): void
    {
        $campaign = $this->campaign();
        $first = $campaign->execute('nightly');
        foreach (['failure', 'interrupted'] as $status) {
            $previous = [...$first, 'status' => $status];
            self::assertSame('success', $campaign->execute('nightly', previous: static fn (): array => $previous)['status']);
        }
        self::assertSame('success', $campaign->execute('weekly', previous: static fn (): array => $first)['status']);
        self::assertSame('success', $campaign->execute('nightly', true, static fn (): array => $first)['status']);
        self::assertSame(5, $this->executions);
    }

    /** A failed or cancelled run takes precedence over an older success. */
    public function testFailedLatestRunInvalidatesOlderSuccess(): void
    {
        $this->setGitHubEnvironment();
        foreach (['failure', 'cancelled'] as $result) {
            $runs = [self::workflow(2, 'weekly', $result), self::workflow(1, 'weekly', 'success')];
            $runtime = $this->createPartialMock(Runtime::class, ['command']);
            $runtime->expects($this->once())->method('command')->willReturn(self::json([['workflow_runs' => $runs]]));
            self::assertNull($runtime->githubReport('weekly'));
        }
    }

    /** Run each campaign once and retain the original success through repeated skips. */
    public function testFirstRunAndUnchangedInputsForBothCampaigns(): void
    {
        $campaign = $this->campaign();
        foreach (['nightly', 'weekly'] as $kind) {
            $count = $this->executions;
            $first = $campaign->execute($kind);
            self::assertSame('success', $first['status']);
            $this->revision .= '-docs';
            $skip = $campaign->execute($kind, previous: static fn (): array => $first);
            self::assertSame('skipped', $skip['status']);
            self::assertSame($first['validation'], $skip['validation']);
            self::assertSame($this->revision, $skip['suite_revision']);
            self::assertSame('skipped', $campaign->execute($kind, previous: static fn (): array => $skip)['status']);
            self::assertSame($count + 1, $this->executions);
        }
    }

    /** Build the Composer package from the same commit used for installation. */
    public function testPinsManifestAndInstallationToSameCommit(): void
    {
        $commit = str_repeat('b', 40);
        $manifest = [
            'name' => self::ENCODER,
            'require' => ['php' => '^8.4'],
            'conflict' => ['example/types' => '<1.0'],
        ];
        $runtime = $this->createPartialMock(Runtime::class, ['fetch']);
        $runtime->expects($this->once())->method('fetch')
            ->with('https://raw.githubusercontent.com/'.self::ENCODER.'/'.$commit.'/composer.json')->willReturn($manifest);
        $package = $runtime->pinnedPackage(self::ENCODER, ['version' => 'dev-main', 'commit' => $commit, 'ref' => 'refs/heads/main']);
        self::assertSame($manifest['require'], $package['require']);
        self::assertSame($manifest['conflict'], $package['conflict']);
        self::assertIsArray($package['source']);
        self::assertSame($commit, $package['source']['reference']);
        self::assertIsArray($package['dist']);
        self::assertSame($commit, $package['dist']['reference']);
        self::assertIsString($package['dist']['url']);
        self::assertStringEndsWith($commit, $package['dist']['url']);
    }

    /** Read a candidate manifest from Git and install by its exact local object reference. */
    public function testPinsUnpublishedCandidateWithoutNetwork(): void
    {
        $commit = str_repeat('a', 40);
        $root = \dirname(__DIR__, 2);
        $realRoot = realpath($root);
        self::assertIsString($realRoot);
        $manifest = ['name' => self::ENCODER, 'require' => ['php' => '^8.4']];
        $runtime = $this->createPartialMock(Runtime::class, ['command', 'fetch']);
        $runtime->expects($this->never())->method('fetch');
        $runtime->expects($this->exactly(3))->method('command')->willReturnCallback(
            static function (array $command, string $cwd) use ($commit, $manifest, $realRoot): string {
                self::assertSame($realRoot, $cwd);

                return match ($command) {
                    ['git', 'rev-parse', '--verify', "$commit^{commit}"] => $commit,
                    ['git', 'show', "$commit:composer.json"] => self::json($manifest),
                    default => throw new CampaignFailure('Unexpected candidate Git command'),
                };
            },
        );
        $selected = $runtime->localCandidate($root, $commit, '1.2.0-RC.3');
        $package = $runtime->pinnedPackage(self::ENCODER, $selected);
        self::assertSame('1.2.0-RC.3', $package['version']);
        self::assertSame($manifest['require'], $package['require']);
        self::assertSame(['type' => 'git', 'url' => $realRoot, 'reference' => $commit], $package['source']);
        self::assertArrayNotHasKey('dist', $package);
    }

    /** Reuse a carried-forward proof only from a prior run of the same campaign. */
    public function testReadsHistoryOfSameCampaignAndBranch(): void
    {
        $this->setGitHubEnvironment();
        $proof = ['fingerprint' => 'current', 'suite_revision' => 'suite', 'dependencies' => ['phpunit' => ['version' => '13']]];
        $prior = ['campaign' => 'weekly', 'status' => 'skipped', 'validation' => $proof];
        $runs = [
            self::workflow(3, 'weekly', 'cancelled'),
            self::workflow(2, 'nightly', 'failure'),
            self::workflow(1, 'weekly', 'success'),
        ];
        $runtime = $this->createPartialMock(Runtime::class, ['command']);
        $runtime->expects($this->exactly(3))->method('command')->willReturnCallback(
            static fn (array $command): string => self::historyCommand($command, $runs, $prior),
        );
        self::assertSame($prior, $runtime->githubReport('weekly'));
    }

    /** Reject two candidates for the same package before resolving dependencies. */
    public function testRejectsDuplicateReleaseCandidate(): void
    {
        $report = $this->campaign()->execute(
            'release',
            candidate: ['/encoder', str_repeat('a', 40), '1.0.0-RC.3'],
            counterpart: ['/encoder', str_repeat('b', 40), '1.0.0-RC.4'],
        );

        self::assertSame('failure', $report['status']);
        self::assertStringContainsString('duplicate release candidate', $report['error']);
        self::assertSame([], $report['dependencies']);
    }

    /** A removed source must block validation without falling back to an older release. */
    public function testRejectsRemovedSourceInLatestPackagistRelease(): void
    {
        $runtime = $this->createPartialMock(Runtime::class, ['fetch']);
        $runtime->expects($this->once())->method('fetch')->willReturn([
            'minified' => 'composer/2.0',
            'packages' => [
                self::ENCODER => [
                    [
                        ...self::release('1.0.0-RC.0', '1.0.0.0-RC0'),
                        'source' => ['url' => 'https://github.com/'.self::ENCODER.'.git', 'reference' => str_repeat('b', 40)],
                    ],
                    [...self::release('1.0.0-RC.1', '1.0.0.0-RC1'), 'source' => '__unset'],
                ],
            ],
        ]);

        $this->expectException(CampaignFailure::class);
        $this->expectExceptionMessageIs(self::ENCODER.' has incomplete Packagist release metadata');
        $runtime->select('weekly', self::ENCODER);
    }

    /** Test either unpublished candidate against only the published counterpart. */
    public function testReleaseAlwaysRunsForEachExactCandidate(): void
    {
        $decoder = 'longitude-one/spatial-decoder';
        foreach ([self::ENCODER => $decoder, $decoder => self::ENCODER] as $package => $counterpart) {
            $campaign = $this->campaign(candidatePackage: $package);
            $candidate = ['/local', str_repeat('a', 40), '1.2.0-RC.3'];
            $first = $campaign->execute('release', candidate: $candidate);
            self::assertSame('success', $first['status']);
            self::assertSame($package, $first['candidate']['package']);
            self::assertSame($candidate[1], $first['dependencies'][$package]['reference']);
            self::assertSame('1.0.0-RC.1', $first['selected'][$counterpart]['version']);
            self::assertSame('success', $campaign->execute('release', previous: static fn (): array => $first, candidate: $candidate)['status']);

            $candidate[1] = str_repeat('b', 40);
            $changed = $campaign->execute('release', previous: static fn (): array => $first, candidate: $candidate);
            self::assertSame('success', $changed['status']);
            self::assertSame($candidate[1], $changed['dependencies'][$package]['reference']);
            self::assertNotSame($first['fingerprint'], $changed['fingerprint']);
        }
        self::assertSame(6, $this->executions);
    }

    /** Report a missing publication instead of falling back to an older major. */
    public function testReportsAbsenceOfV1(): void
    {
        $this->expectException(CampaignFailure::class);
        $this->expectExceptionMessageIs(self::ENCODER.' has no published v1 version on Packagist');
        Campaign::latestV1(self::ENCODER, [self::release('0.1.0', '0.1.0.0')]);
    }

    /** Preserve failure stage and never record a success after a failed command. */
    public function testReportsPreparationAndTestFailuresWithoutValidating(): void
    {
        $campaign = $this->campaign();
        $this->failure = 'preparation';
        $report = $campaign->execute('nightly');
        self::assertSame(['failure', 'preparation'], [$report['status'], $report['stage']]);
        self::assertArrayNotHasKey('validation', $report);
        self::assertSame(0, $this->executions);
        $this->failure = 'tests';
        $report = $campaign->execute('nightly');
        self::assertSame(['failure', 'tests'], [$report['status'], $report['stage']]);
        self::assertArrayNotHasKey('validation', $report);
        self::assertSame(1, $this->executions);
    }

    /** Select the highest eligible v1 publication, including numbered prereleases. */
    public function testSelectsHighestPublishedV1(): void
    {
        $releases = [
            self::release('dev-main', 'dev-main'),
            self::release('1.0.x-dev', '1.0.9999999.9999999-dev'),
            self::release('2.0.0', '2.0.0.0'),
            self::release('1.8.0', '1.8.0.0'),
            self::release('1.10.0-RC.2', '1.10.0.0-RC2'),
            self::release('1.10.0-RC.10', '1.10.0.0-RC10'),
            self::release('1.10.0-beta.30', '1.10.0.0-beta30'),
        ];
        self::assertSame('1.10.0-RC.10', Campaign::latestV1(self::ENCODER, $releases)['version']);
        $releases[] = self::release('1.10.0', '1.10.0.0');
        self::assertSame('1.10.0', Campaign::latestV1(self::ENCODER, $releases)['version']);
    }

    /** Select a newer prerelease from Composer's tagged catalog, including inherited source metadata. */
    public function testSelectsLatestV1FromMinifiedPackagistMetadata(): void
    {
        $latest = str_repeat('a', 40);
        $runtime = $this->createPartialMock(Runtime::class, ['fetch']);
        $runtime->expects($this->once())->method('fetch')
            ->with('https://repo.packagist.org/p2/'.self::ENCODER.'.json', self::ENCODER.' has no published v1 version on Packagist')
            ->willReturn([
                'minified' => 'composer/2.0',
                'packages' => [
                    self::ENCODER => [
                        [
                            ...self::release('2.0.0', '2.0.0.0'),
                            'source' => ['url' => 'https://github.com/'.self::ENCODER.'.git', 'reference' => $latest],
                        ],
                        self::release('1.0.0-RC.1', '1.0.0.0-RC1'),
                        [
                            ...self::release('1.0.0-RC.0', '1.0.0.0-RC0'),
                            'source' => ['url' => 'https://github.com/'.self::ENCODER.'.git', 'reference' => str_repeat('b', 40)],
                        ],
                    ],
                ],
            ]);

        self::assertSame(
            ['ref' => '1.0.0-RC.1', 'commit' => $latest, 'version' => '1.0.0-RC.1'],
            $runtime->select('weekly', self::ENCODER),
        );
    }

    /**
     * Simulate tools, installs and test outcomes without external services.
     *
     * @param string   $root             repository root provided to the campaign
     * @param callable $git              alternative implementation for Git commands
     * @param string   $candidatePackage candidate package name
     */
    private function campaign(string $root = '/suite', ?callable $git = null, string $candidatePackage = self::ENCODER): Campaign
    {
        $runtime = self::createStub(Runtime::class);
        $runtime->method('command')->willReturnCallback($git ?? $this->gitCommand(...));
        $runtime->method('environment')->willReturnCallback(fn (): array => ['php' => ['version' => $this->php]]);
        $runtime->method('pinnedImage')->willReturnArgument(0);
        $runtime->method('select')->willReturnCallback($this->select(...));
        $runtime->method('localCandidate')->willReturnCallback(
            static fn (string $repository, string $commit, string $version): array => [
                'package' => '/decoder' === $repository ? self::DECODER : $candidatePackage,
                'repository' => $repository, 'commit' => $commit, 'version' => $version, 'ref' => $commit,
            ],
        );
        $runtime->method('withSuite')->willReturnCallback(static function (string $revision, string $root, callable $operation): void {
            $operation($root.'/'.$revision);
        });
        $runtime->method('prepare')->willReturnCallback($this->prepare(...));
        $runtime->method('testSuite')->willReturnCallback($this->runTests(...));

        return new Campaign($root, $runtime);
    }

    /**
     * Change and commit one root configuration in the isolated Git repository.
     *
     * @param Runtime $git      runtime used to invoke Git
     * @param string  $root     isolated repository root
     * @param string  $filename configuration path
     * @param string  $contents XML document
     */
    private function commitConfiguration(Runtime $git, string $root, string $filename, string $contents): void
    {
        self::assertNotFalse(file_put_contents($root.'/'.$filename, $contents));
        $git->command(['git', 'add', '--force', '--', $filename], $root);
        $git->command([
            'git', '-c', 'user.name=Campaign Test', '-c', 'user.email=campaign@example.invalid',
            '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', 'commit', '--quiet', '-m', 'Update test configuration',
        ], $root);
    }

    /**
     * Simulate the Git tree and revision lookups.
     *
     * @param string[] $command Git arguments
     */
    private function gitCommand(array $command): string
    {
        return 'rev-parse' === $command[1] ? $this->revision : $this->tree;
    }

    /**
     * Record the resolved packages or simulate an install failure.
     *
     * @param string                                                $work     isolated suite
     * @param array<string, array{commit: string, version: string}> $selected selected packages
     * @param array<string, mixed>                                  $report   in-progress report
     */
    private function prepare(string $work, array $selected, array &$report): void
    {
        if ('preparation' === $this->failure) {
            throw new CampaignFailure("composer install failed in $work");
        }

        $report['dependencies'] = array_map(static fn (array $item): array => [
            'version' => $item['version'],
            'reference' => $item['commit'],
        ], $selected);
    }

    /** Record a test invocation and simulate a failure when requested. */
    private function runTests(): void
    {
        ++$this->executions;
        if ('tests' === $this->failure) {
            throw new CampaignFailure('composer test-local failed');
        }
    }

    /**
     * Return the fake package references for the chosen campaign.
     *
     * @param string $kind    campaign type
     * @param string $package package name
     *
     * @return array{commit: string, version: string, ref: string}
     */
    private function select(string $kind, string $package): array
    {
        $version = 'nightly' === $kind ? 'dev-main' : '1.0.0-RC.1';

        return [
            'commit' => self::ENCODER === $package ? $this->commit : 'decoder-revision',
            'version' => $version,
            'ref' => 'nightly' === $kind ? 'refs/heads/main' : $version,
        ];
    }

    /** Set the repository, branch and current run for controlled history tests. */
    private function setGitHubEnvironment(): void
    {
        foreach (['GITHUB_REPOSITORY' => 'longitude-one/example', 'GITHUB_REF_NAME' => 'main', 'GITHUB_RUN_ID' => '3'] as $name => $value) {
            $old = getenv($name);
            putenv("$name=$value");
            $this->environmentBefore[$name] = $old;
        }
    }
}
