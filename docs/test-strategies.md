# Integration strategies and fixture guarantees

Each format has its own directory under `tests/Strategy/`: `Wkt`, `Ewkt`, `Wkb`,
`Ewkb`, and `MySQL`. Each directory owns its round-trip tests. Committed inputs
live in the matching `tests/Corpus/<strategy>.json`; neither tested component
creates them during a test run.

## Data round trip — Story #4

```text
explicit input → Decoder → spatial object → Encoder → assertSame(input, output)
                        ↘ compare with independently constructed expected graph
```

Every fixture runs in Geometry and Geography modes, each mutable and immutable.
Diagnostics include the fixture ID, strategy, configuration, source case and
PHPUnit's expected/actual difference. Binary inputs remain raw bytes: hexadecimal
JSON storage is decoded before the assertion. No output is normalized or repaired.
`DataMutationDetectionTest` appends one byte to each format's real output and
requires the original `assertSame` to fail.

## Capability inventory

The inventory describes the installed APIs and implementation, not a normative
claim or every representation accepted by the decoder. Its reference revisions
are recorded in `composer.lock`:

| Component | Source revision |
| --- | --- |
| Encoder | `5a6eb418640a817ead03ad1e361aec6823008cfd` |
| Decoder | `7448e088f46bc0d3354cd0e6b7a7c3c740dd63b8` |
| Spatial Types | `c75bd864d072b71ae9ce50bf9febf5f33ef1ac0c` |

| Strategy | Joint geometry families | Dimensions | EMPTY | SRID | Fixtures |
| --- | --- | --- | --- | --- | ---: |
| WKT | Seven linear families | XY, XYZ, XYM, XYZM | All, including nested members | Not carried; source SRID 0 | 56 |
| EWKT | Seven linear families, Triangle, PolyhedralSurface | All; surfaces XYZ/XYZM | All, including nested members | 0 and 4326 | 136 |
| WKB | Same as EWKT | All; surfaces XYZ/XYZM | All, including nested members | Not carried; source SRID 0 | 68 |
| EWKB | Same as EWKT | All; surfaces XYZ/XYZM | All, including nested members | 0 and 4326 | 136 |
| MySQL internal binary | Seven linear families | XY | Only GeometryCollection, including nested | 0 and 4326 | 26 |

The seven linear families are Point, LineString, Polygon, MultiPoint,
MultiLineString, MultiPolygon and GeometryCollection. Binary encoders expose
little-endian output only; big-endian decoder inputs and alternate EWKB headers
cannot satisfy strict byte identity with these encoders. No encoder options are
exposed by these built-in strategies. Decoder options are exactly `mode` and
`mutable`, both exercised in every fixture.

CircularString and CompoundCurve are outside the **locked encoder's** capabilities,
although sibling development corpus revisions contain newer curve tests. WKT
Triangle/PolyhedralSurface are rejected by the decoder's WKT dialect; its EWKT
dialect accepts them. PolyhedralSurface XY/XYM, CurvePolygon, MultiCurve,
MultiSurface and TIN are outside the decoder model subset. GeoJSON has no built-in
matching decoder. The machine-readable `provenance.json` records every excluded
source matrix row and reason; exclusions are determined from these APIs before
running round trips, never from a failing assertion.

## Provenance and independent checks

| Source | Contribution | Evidence retained |
| --- | --- | --- |
| Decoder EWKB/PostGIS corpus | Exact WKB/EWKB and independent expected graphs | IDs, revisions, SHA-256 hashes, database versions |
| Decoder `tests/Functional/Postgis/Ewkb/generate.sql` | Authored coordinates, graph construction and PostGIS generation recipe | Source hash in provenance |
| Encoder MySQL `GeometryCoordinateOrderTest.php` | Exact hex: Paris, nested collections, polygon holes | Original method and source hash |
| Encoder WKT/WKB examples | Spelling, layout, explicit constructors and dimensional conventions | Revision and source hashes |

The decoder source contains 240 combinations: 168 accepted by that decoder and
72 rejected. After applying the locked encoder intersection, 136 remain for
EWKT/EWKB. Plain WKT/WKB use only the SRID-free half of the applicable matrix.
MySQL imports 13 encoder literal cases and adds an explicit SRID-0 counterpart
to each SRID-4326 value. The source decoder's `MySQLProfileTest` independently
uses the same Paris coordinates and raw bytes for both SRIDs and all four output
configurations.

`python3 scripts/import-corpora.py` reproduces the snapshots from sibling checkouts;
it never calls either tested component. Review source revision/hash changes before
accepting a re-import. Text spelling is authored from the independent graph at
import time; tests read the resulting explicit strings. This is **not** runtime
normalization of actual output. MySQL graphs are imported by an independent Python
binary inspector from the encoder's literal bytes, then checked against live SQL.

`composer verify-corpora` uses a separate Python implementation to recompute exact
text and binary representations from the committed graphs and audit:

- Unique case IDs and fixed expected counts for each strategy.
- Finite ordinates, exact dimensional cardinality, recursive family/layout/SRID
  consistency and meaningful nonempty lines.
- Closed, nondegenerate planar rings without self-intersection; holes strictly
  inside the exterior, without crossing or overlapping other rings.
- Triangle cardinality and the corpus's two coplanar surface patches sharing an
  edge with disjoint interiors.

These are checks of this finite fixture corpus, not a general geometry validator
or a certification of ISO/OGC compliance. Vendor exports prove interoperability;
their origin alone does not prove geometric validity. Empty values are intentional
representation cases. Malformed/rejected sibling fixtures are not repurposed as
valid round-trip inputs. No discrepancy was observed in this locked intersection.

## Live MySQL oracle

MySQL tests require MySQL **8.4** and `pdo_mysql`. Symfony Dotenv reads `.env` and
ignored `.env.local`; process environment values take precedence. The committed
credentials are for an isolated disposable test database only.

```sh
docker run --detach --rm --name spatial-integration-mysql \
  --publish 127.0.0.1:13306:3306 \
  --env MYSQL_ROOT_PASSWORD=integration-root \
  --env MYSQL_DATABASE=spatial_integration \
  --env MYSQL_USER=integration --env MYSQL_PASSWORD=integration mysql:8.4
# Wait until ready, then run the entire suite:
docker exec spatial-integration-mysql mysqladmin ping -h 127.0.0.1 --silent
composer test-local
# Remove this disposable service when finished:
docker stop spatial-integration-mysql
```

To use an existing disposable MySQL database, put `MYSQL_DSN`, `MYSQL_USER` and
`MYSQL_PASSWORD` in `.env.local`. The suite runs SELECT-only statements and does not
create or modify application tables. A missing service, invalid credentials,
wrong server profile or SQL failure fails the tests; there is no conditional skip.

For every MySQL fixture, the server constructs an independent geometry with
`ST_GeomFromWKB(..., srid, 'axis-order=long-lat')`. Tests compare its **raw internal
bytes** with the literal fixture and require `ST_IsValid = 1`, the exact SRID and
an explicit `ST_AsText(..., 'axis-order=long-lat')` result. No actual server result
is rewritten. This checks vendor behavior and prevents a shared PHP axis-order
error from passing solely through a round trip.

CI starts the same MySQL 8.4 profile, waits for its Docker health check, enables
`pdo_mysql`, provides connection settings through the environment and runs the
mandatory suite. Python 3 is required for the independent corpus audit. Hosted CI
results are separate from successful local execution.
