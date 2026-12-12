# Spatial integration tests

This independent test project installs LongitudeOne Spatial Encoder and Spatial Decoder together. It provides no library API for consumers. The
initial scope covers interoperability between the v1 implementations. The suite checks exact data round trips, direct object equality and explicit fixture
graphs across the jointly supported strategies.

## Local execution

Install PHP 8.4 or later in the 8.x series, Composer 2, Docker and `pdo_mysql`.
`composer test-local` runs the fixture audit before PHPUnit. The audit starts and removes its own PostGIS and MySQL containers.

PHPUnit needs separate MySQL 8.4 and MariaDB 11.8 test databases. For existing
test databases, set `MYSQL_DSN`, `MYSQL_USER`, `MYSQL_PASSWORD`, `MARIADB_DSN`,
`MARIADB_USER` and `MARIADB_PASSWORD` in `.env.local`. Both PDO DSNs start
with `mysql:`. The MariaDB user needs permission to create temporary tables.
You can also start these disposable services using the defaults from `.env`.

```sh
docker run --detach --rm --name spatial-integration-mysql \
  --publish 127.0.0.1:13306:3306 \
  --env MYSQL_ROOT_PASSWORD=integration-root \
  --env MYSQL_DATABASE=spatial_integration \
  --env MYSQL_USER=integration \
  --env MYSQL_PASSWORD=integration mysql:8.4

docker run --detach --rm --name spatial-integration-mariadb \
  --publish 127.0.0.1:13307:3306 \
  --env MARIADB_ROOT_PASSWORD=integration-root \
  --env MARIADB_DATABASE=spatial_integration \
  --env MARIADB_USER=integration \
  --env MARIADB_PASSWORD=integration mariadb:11.8
```

Repeat each check until it returns `1`.

```sh
docker exec -e MYSQL_PWD=integration spatial-integration-mysql \
  mysql -h 127.0.0.1 -u integration spatial_integration --batch --skip-column-names -e 'SELECT 1'
docker exec -e MYSQL_PWD=integration spatial-integration-mariadb \
  mariadb -h 127.0.0.1 -u integration spatial_integration --batch --skip-column-names -e 'SELECT 1'
```

Then run the suite.

```sh
composer install
composer test-local
```

Stop any disposable services you started when you finish.

```sh
docker stop spatial-integration-mysql spatial-integration-mariadb
```

Composer installs the revisions recorded in `composer.lock`. The suite prints the installed version and source revision of each component before
PHPUnit runs. The lock file tracks snapshots of both v1 development branches
with the MariaDB and SQL Server strategies. The MariaDB tests construct each reference from
fixture WKT and SRID in SQL, then check both strategies against the raw spatial
column. See [fixture guarantees](docs/test-strategies.md#live-mariadb-oracle).

Run the dedicated SQL Server profile against a test instance with
`composer test-sqlserver`. See [SQL Server setup and limitations](docs/test-strategies.md#live-sql-server-oracle).

See [Contributing](CONTRIBUTING.md) and [Quality tools](quality/README.md) for setup and checks.

See [Integration campaigns](docs/integration-campaigns.md) for nightly and weekly schedules, manual runs and failure diagnosis.

## Check fixture structure locally

Run `composer verify-corpora` to check the committed JSON files and their exact
text and binary representations with PHP. To run the same check in Docker:

```sh
docker build -t spatial-fixture-audit audit
docker run --rm --network none -v "$PWD:/repo:ro" spatial-fixture-audit
```

The container reads the checkout and reports each corpus count. The database
pre-suite below adds independent parsing and server-side validity checks.

## Check starting values with PostGIS and MySQL

Start Docker, open a terminal at the repository root, and run:

```sh
php audit/database-fixtures.php
```

The command checks the JSON files before any PHP round trip. For example, given
WKB for a point at (0, 1), PostGIS reads the bytes and must report the same text
and binary geometry as the independently described point. The binary comparison
also preserves coordinate order, dimension and SRID. MySQL constructs each
geometry from its stored reference WKT and SRID and must reproduce its exact
internal bytes.

PostGIS also requires [`ST_IsValid`](https://postgis.net/docs/manual-3.5/ST_IsValid.html)
for every supported linear geometry, including
collections and EMPTY values, across WKT, EWKT, WKB, EWKB and the official XDR
example. The check uses the server's 2D validity rules even for Z/M layouts.
Triangle and PolyhedralSurface are the only deliberate family exceptions:
PostGIS 3.5's GEOS validity operation does not support these geometry types.
Their populated and EMPTY cases retain exact text/binary comparisons and the
local structural audit; they are not reported as server-validated topologies.

Before the corpus checks, a live regression verifies that a self-intersecting
polygon's representation and graph agree exactly, then requires the same
presuite verifier to reject it in WKT, EWKT, WKB and EWKB with a validity
diagnostic. A shared invalid value cannot pass through representation agreement.

The first run downloads the database images. Each server runs in a temporary
container with no published port and is removed after its checks. PostGIS uses
the amd64 image (Docker Desktop can emulate it on Apple Silicon).
A mismatch reports the file and scenario and stops the suite.
`composer test-local` runs this check automatically before PHPUnit, including in CI.
