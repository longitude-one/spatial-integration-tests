# Spatial integration tests

This independent test project installs LongitudeOne Spatial Encoder and Spatial Decoder together. It provides no library API for consumers. The
initial scope covers interoperability between the v1 implementations. The installation smoke test checks that both components load in the same PHP
process.

## Local execution

Install PHP 8.4 or later in the 8.x series and Composer 2, then run these commands from the repository root.

```sh
composer install
composer test-local
```

Composer installs the revisions recorded in `composer.lock`. The suite prints the installed version and source revision of each component before
PHPUnit runs. The lock file tracks snapshots of the v1 development branches because the tagged encoder currently requires an older Spatial Types
release than the decoder.

See [Contributing](CONTRIBUTING.md) and [Quality tools](quality/README.md) for setup and checks.
