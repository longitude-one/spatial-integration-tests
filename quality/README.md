# Quality tools

The commands and isolated PHP tool installations follow Spatial Encoder and
Spatial Decoder. Run them from the repository root with PHP 8.4+, Composer 2,
and Node.js 22+ with npm.

## Setup

```sh
composer install
composer update-tools
npm install --ignore-scripts
```

`update-tools` creates or updates four independent Composer environments under
`quality/`. Their vendors and lockfiles stay local. The root lockfile remains
versioned because it records the integration dependencies.

## Commands

| Command | Purpose |
| --- | --- |
| `composer test` / `composer test-local` | Print component revisions and run the integration suite |
| `composer cs-check` | Check formatting without applying fixes |
| `composer cs-fix` | Apply PHP CS Fixer rules |
| `composer phpstan` | Analyse tests and quality PHP at level 9 |
| `composer phpmd` | Check tests with the sibling test ruleset |
| `composer phpcs` | Check test coding standards |
| `composer markdown` | Lint project Markdown |
| `composer quality` | Run the five quality checks, stopping on failure |
| `composer audit-dependencies` | Audit the root and all four tool environments |
| `composer check` | Validate Composer metadata, audit, test, and run quality |

The shared scripts retain their names, options and execution order. Targets are
adapted to this project: there is no production `lib/` directory. PHP CS Fixer
also checks owned quality PHP; PHPStan excludes installed tool vendors. PHPMD
uses the existing sibling test-specific rules, without adding suppressions.
Markdownlint excludes installed dependencies and generated reports.

`quality` may update ignored tool caches, but never rewrites source files.
Coverage and release commands from the libraries do not apply: this project
checks the interoperability of installed components and owns no library API.

## Failure diagnosis

| Symptom | Action |
| --- | --- |
| Missing tool executable | Run `composer update-tools` |
| Missing Markdownlint | Run `npm install --ignore-scripts` |
| Formatting differences | Run `composer cs-fix`, review the diff, and rerun `composer quality` |
| PHPStan or PHPMD findings | Fix the reported code; preserve level 9 and the configured rules |
| Audit reports an advisory | Inspect the affected environment and update its dependencies deliberately |
| Download or DNS failure | Restore registry/network access, then repeat setup |
| PHPStan/PHP CS Fixer cannot open a local socket | Allow local worker processes or run the individual tool sequentially for diagnosis |

CI exposes individual PHP checks, Markdown checks and dependency audits on pull
requests. Each step propagates its command's exit status; failures block that job.
Use the same commands locally to reproduce a CI failure.
