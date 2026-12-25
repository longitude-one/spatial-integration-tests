# Integration campaigns

Both campaigns run the database fixture audit and the same round-trip suites as
`composer test-local`, followed by `composer test-sqlserver` with PHPUnit's
`--fail-on-skipped` flag. Each campaign keeps its own last successful validation.

| Campaign | Schedule (UTC) | Encoder and Decoder inputs |
| --- | --- | --- |
| Nightly | Every day at 02:23 | The current `main` commit of each library on GitHub |
| Weekly | Mondays at 03:41 | The highest published v1 version of each library on Packagist, including prereleases |

The runner resolves both references once. Composer reads the package manifest
and installs code from each selected commit. It resolves all other dependencies
under the selected libraries' constraints. The run uses a temporary copy of the
committed suite, with its own Composer lock and installed dependencies.

Weekly campaigns and release validation read tagged versions from
[Packagist's Composer v2 metadata](https://packagist.org/apidoc#get-package-data),
the same catalog Composer uses to discover releases.

The comparison uses the selected references, the committed suite and configuration,
the runner and tool versions, PHP extensions, SQL Server ODBC driver registration
and database image digests. A change
to any of these inputs, or the absence of a retained success, triggers the tests.
The jobs compare these inputs before installing packages or starting databases.

## Run a campaign

In GitHub, open **Actions → Integration campaigns → Run workflow**, select a campaign
and enable **Run tests even when inputs match the last success** to force execution.
The workflow is available for manual dispatch once it is on the default branch.

With PHP 8.4 or newer, Git, tar, Composer, Docker and Buildx installed, run the same
campaign locally from a committed suite revision.

```sh
php campaigns/run.php nightly
php campaigns/run.php nightly --previous build/campaigns/nightly.json
php campaigns/run.php weekly --force
```

Local runs only reuse a report supplied with `--previous`. Each command writes
`build/campaigns/<campaign>.json`. On GitHub, download `campaign-nightly` or
`campaign-weekly` from the run. The report lists the suite revision, environment,
selected references and, when available, the versions and references resolved by Composer.

## Read the result

| Status | Meaning |
| --- | --- |
| `success` | The fixture audit and round-trip tests passed. |
| `skipped` | Inputs match the last successful validation. The report identifies the original validation and its dependencies. |
| `failure`, stage `preparation` | Input selection, environment inspection or Composer preparation failed. Check the command output before the report. |
| `failure`, stage `tests` | Check the database startup, fixture audit or PHPUnit output for the failing step or scenario. |
| Interrupted or cancelled run | The next scheduled check retries validation. |

A failed install or missing v1 publication fails preparation and is checked again
on the next scheduled run. The runner does not substitute a branch or an earlier
release when the selected published versions cannot be installed together.

The runner starts separate MySQL 8.4, MariaDB 11.8 and SQL Server 2022 services
and records their image digests. SQL Server requires the `pdo_sqlsrv` and `sqlsrv`
PHP extensions and Microsoft ODBC Driver 18. The GitHub workflow installs all
three; local runners must provide them. A missing SQL Server connection, a
skipped SQL Server test or a failed SQL Server assertion fails the campaign.

For a MariaDB failure at the `tests` stage, look for the `MariaDB` test suite,
the fixture ID and the failing property or SQL operation
in the job log. A connection error or readiness timeout points to the service
startup. The selected Encoder and Decoder must both expose their MariaDB
strategies. Check the dependency versions and commit references in the report
if PHPUnit reports a missing strategy class. For SQL Server, check the database
startup and the dedicated `composer test-sqlserver` output.

GitHub looks at the most recent completed run of the same campaign on the same
branch. A failed or cancelled run triggers a retry even if the inputs match an
earlier success. Skipped runs carry forward the original success so that repeated
skips keep the evidence available. If that evidence expires or is deleted, the
next run executes the tests again.

## Release candidates

The Encoder and Decoder release procedures run this gate after creating their
release preparation commit. From this repository, the validation command is:

```bash
php campaigns/release.php "$candidate_repository" "$candidate_sha" 1.2.0-RC.3 "$report_file"
```

The candidate is installed from its local Git object. The gate resolves the
other library's highest published v1 version, including prereleases. It installs
the resolved dependencies in an isolated copy of the suite and runs
`composer test-local` and `composer test-sqlserver`, including both round-trip
suites, the database audit and a strict SQL Server profile.

The report records the candidate and counterpart, their versions and commits,
resolved dependencies, suite revision and execution environment. Each attempt
runs the tests afresh. A successful report returns exit code zero. Preparation
failures, failing tests, interruption and missing results block tagging in the
libraries' release procedures.

If the counterpart has no published v1 or Composer cannot resolve its
dependencies with the candidate, the gate fails during preparation.
