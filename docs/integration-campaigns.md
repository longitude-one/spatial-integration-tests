# Integration campaigns

Both campaigns run the database fixture audit and the same round-trip suites as
`composer test-local`. Each campaign keeps its own last successful validation.

| Campaign | Schedule (UTC) | Encoder and Decoder inputs |
| --- | --- | --- |
| Nightly | Every day at 02:23 | The current `main` commit of each library on GitHub |
| Weekly | Mondays at 03:41 | The highest published v1 version of each library on Packagist, including prereleases |

The runner resolves both references once. Composer reads the package manifest
and installs code from each selected commit. It resolves all other dependencies
under the selected libraries' constraints. The run uses a temporary copy of the
committed suite, with its own Composer lock and installed dependencies.

The comparison uses the selected references, the committed suite and configuration,
the runner and tool versions, PHP extensions and database image digests. A change
to any of these inputs, or the absence of a retained success, triggers the tests.
The jobs compare these inputs before installing packages or starting databases.

## Run a campaign

In GitHub, open **Actions → Integration campaigns → Run workflow**, select a campaign
and enable **Run tests even when inputs match the last success** to force execution.
The workflow is available for manual dispatch once it is on the default branch.

With Python 3.9+, Git, PHP, Composer, Docker and Buildx installed, run the same
campaign locally from a committed suite revision.

```sh
python3 campaigns/run.py nightly
python3 campaigns/run.py nightly --previous build/campaigns/nightly.json
python3 campaigns/run.py weekly --force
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
| `failure`, stage `tests` | Check the MySQL startup, fixture audit or PHPUnit output for the failing step or scenario. |
| Interrupted or cancelled run | The next scheduled check retries validation. |

A failed install or missing v1 publication fails preparation and is checked again
on the next scheduled run. The runner does not substitute a branch or an earlier
release when the selected published versions cannot be installed together.

GitHub looks at the most recent completed run of the same campaign on the same
branch. A failed or cancelled run triggers a retry even if the inputs match an
earlier success. Skipped runs carry forward the original success so that repeated
skips keep the evidence available. If that evidence expires or is deleted, the
next run executes the tests again.
