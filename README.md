# Spatial integration tests

This independent test project installs LongitudeOne Spatial Encoder and Spatial Decoder together. It provides no library API for consumers. The
initial scope covers interoperability between the v1 implementations. The suite checks exact data round trips, direct object equality and explicit fixture
graphs across the jointly supported strategies.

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

## Validate the fixture data with Docker

From the repository root, build the audit image once (internet access required).
Then run it against the JSON files in your checkout.

```sh
docker build -t spatial-fixture-audit audit
docker run --rm --network none -v "$PWD:/repo:ro" spatial-fixture-audit
```

The second command reads the files without changing them. It runs the local
structure and representation checks, then uses GEOS to read the stored values,
compare coordinates, dimensions and geometry structure, and check planar
validity. It also checks SRIDs and the companion WKT when present.
A failure returns a nonzero exit code. A successful run prints counts.

Triangles and polyhedral surfaces receive only the local structural checks.
MySQL values are checked as a four-byte SRID followed by geometry bytes.
Server-specific MySQL behavior belongs to the database integration suite.
The audit runs without PHPUnit, Composer, a database or sibling repositories.

## Check starting values with PostGIS and MySQL

Start Docker, open a terminal at the repository root, and run:

```sh
python3 audit/database-fixtures.py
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
