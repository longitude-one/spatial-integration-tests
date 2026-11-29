# Spatial integration tests

This independent test project installs LongitudeOne Spatial Encoder and Spatial Decoder together. It provides no library API for consumers. The
initial scope covers interoperability between the v1 implementations. The suite checks exact data round trips and verifies explicit fixture graphs across the jointly supported strategies.

## Local execution

Install PHP 8.4 or later in the 8.x series, Composer 2, Python 3 and `pdo_mysql`. Start the disposable MySQL 8.4 service described in
[Integration strategies and fixture guarantees](docs/test-strategies.md#live-mysql-oracle), then run:

```sh
composer install
composer test-local
```

Composer installs the revisions recorded in `composer.lock`. The suite prints the installed version and source revision of each component before
PHPUnit runs. The lock file tracks snapshots of the v1 development branches because the tagged encoder currently requires an older Spatial Types
release than the decoder.

See [Contributing](CONTRIBUTING.md) and [Quality tools](quality/README.md) for setup and checks.
