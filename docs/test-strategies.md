# Integration strategies and fixture guarantees

Each format has its own directory under `tests/Strategy/`: `Wkt`, `Ewkt`, `Wkb`,
`Ewkb`, `MySQL`, `MariaDB` and `SqlServer`. Each directory owns its tests. Committed
inputs live under `tests/Corpus/`. MySQL and MariaDB share `MySQL.json`.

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

## Object round trip — Story #5

```text
explicit graph → SpatialBuilder → initial object → Encoder → data → Decoder → final object
                                                assertEquals(initial, final)
```

`ObjectRoundTripTest.php` in each strategy directory constructs the initial object
from the committed graph, independently of every decoder. A fresh builder is
configured explicitly for each node's type, dimension, SRID, spatial family and
mutability. Its children are constructed recursively, including empty values,
polygon rings, surface patches and nested collections. Integer JSON ordinates
are materialized as floats before calling the spatial constructors.

Each of the same 422 fixtures runs in all four representation configurations.
The produced data must also equal the independent literal representation before
it is decoded. Final object equality uses PHPUnit `assertEquals` directly, without
custom comparator, tolerance or normalization. PHPUnit reports property and class
differences with the named scenario/configuration.

`ObjectMutationDetectionTest` first checks an actual round trip in each format,
changes X on the returned mutable point and requires the unchanged `assertEquals`
to fail. The MySQL object tests also require the live SQL oracle described below.

## Capability inventory

The inventory describes the installed APIs and implementation, not a normative
claim or every representation accepted by the decoder. Its reference revisions
are recorded in `composer.lock`:

| Component | Source revision |
| --- | --- |
| Encoder | `9117b958bb1983668d722894a4a0c07fffa2b002` |
| Decoder | `ad94f1bf83b475f1559e16c9bbf172a0b1deef91` |
| Spatial Types | `c75bd864d072b71ae9ce50bf9febf5f33ef1ac0c` |

| Strategy | Joint geometry families | Dimensions | EMPTY | SRID | Fixtures |
| --- | --- | --- | --- | --- | ---: |
| WKT | Seven linear families | XY, XYZ, XYM, XYZM | All, including nested members | Not carried; source SRID 0 | 56 |
| EWKT | Seven linear families, Triangle, PolyhedralSurface | All; surfaces XYZ/XYZM | All, including nested members | 0 and 4326 | 136 |
| WKB | Same as EWKT | All; surfaces XYZ/XYZM | All, including nested members | Not carried; source SRID 0 | 68 |
| EWKB | Same as EWKT | All; surfaces XYZ/XYZM | All, including nested members | 0 and 4326 | 136 |
| MySQL internal binary | Seven linear families | XY | Only GeometryCollection, including nested | 0 and 4326 | 26 |
| MariaDB internal binary | Seven linear families | XY | Only GeometryCollection, including nested | 0 and 4326 | 26 shared with MySQL |

The seven linear families are Point, LineString, Polygon, MultiPoint,
MultiLineString, MultiPolygon and GeometryCollection. Binary encoders expose
little-endian output only; big-endian decoder inputs and alternate EWKB headers
cannot satisfy strict byte identity with these encoders. No encoder options are
exposed by these built-in strategies. Decoder options are exactly `mode` and
`mutable`, both exercised in every fixture.

The checked-in round trips cover the fixtures listed above. The machine-readable
`provenance.json` records the historical capability assessment used to select
the corpus, including every excluded source matrix row and its reason.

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

The committed JSON files are maintained directly as autonomous local corpora.
No sibling checkout, upstream corpus, or import script is required. Source
revisions and hashes record historical provenance, without an obligation to
synchronize. Tests read explicit stored values and never normalize actual output.
MySQL graphs accompany the copied literal bytes and are checked against live SQL.
See [corpus maintenance](../tests/Corpus/README.md) for the review process and
the limits of these guarantees.

`composer verify-corpora` uses an independent PHP implementation to recompute exact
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

## Official published examples

`tests/Corpus/Official/` adds ten independently documented examples from primary
project and vendor documentation. These local JSON records require no network
access or sibling checkout. Their provenance records the URL, manual version,
section and consultation date; the graphs are authored from published coordinates.

| Source | Explicit examples | Checks |
| --- | --- | --- |
| [MySQL 8.0 manual, section 13.4.3](https://dev.mysql.com/doc/refman/8.0/en/gis-data-formats.html) | Six WKT geometries, including polygon hole and collection; WKB point with negative Y | Literal WKT decoding, separate local canonical output; exact NDR bytes |
| [PostGIS 3.5 ST_AsBinary examples](https://postgis.net/docs/manual-3.5/ST_AsBinary.html) | One polygon in NDR and XDR | Exact published NDR encoding and decoding; XDR decoding |
| [GEOS WKB specification, Example](https://libgeos.org/specifications/wkb/#example) | Three-vertex LineString | Exact published NDR encoding and decoding |

The WKT `data` strings preserve published spelling, including whitespace and
unparenthesized MultiPoint members. Their separate `wkt` fields are explicitly
local canonical encoder expectations, not quotations from the sources. Tests
decode the original text against the independent graph, encode the graph against
the local expectation, and apply strict round trips to that canonical expectation.
No actual output is rewritten to match it. All four family/mutability configurations
are exercised.

WKB hex is transcribed from published bytes; wrapped lines and GEOS field
annotations are joined without changing bytes. NDR examples check both component
directions against the independent oracle and both strict round trips. The locked
encoder cannot emit XDR, so the XDR example checks decoding only. WKB has no SRID;
the PostGIS example's constructor SRID is consequently absent from its expected
decoded graph.

The independent local audit validates all ten graphs, the six local canonical
WKT expectations, and all four binary representations. PHPUnit tests the original
WKT literals directly. The MySQL manual's nested MultiPolygon example is not used
as a valid topology fixture. Published examples supplement the larger matrix;
they do not establish standards certification or extend supported capabilities.

## Live MySQL oracle

Before PHPUnit, `audit/database-fixtures.php` checks the WKT/EWKT/WKB/EWKB
corpora and official examples with PostGIS 3.5. In addition to exact EWKB and
EWKT agreement with each independent graph, `ST_IsValid` must accept the parsed
geometry. This includes linear collections and EMPTY values in every layout;
PostGIS validity evaluates XY topology, not Z/M semantics or 3D surface validity.
Triangle and PolyhedralSurface, populated or EMPTY, retain representation and
local structural checks only: PostGIS's GEOS validity operation does not support
these families. There are no per-fixture exceptions for supported linear types.

A mandatory live regression constructs matching representations and an explicit
graph of a self-intersecting polygon. It first proves the old exact comparison
accepts the pair, then requires the actual presuite verifier to reject it in all
four formats with `invalid geometry: Self-intersection`. This checks the server
validity gate independently of the earlier PHP structural checks.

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
mandatory suite.

## Live MariaDB oracle

MariaDB 11.8 checks all 26 fixtures from `tests/Corpus/MySQL.json` against a
temporary `GEOMETRY` column. The cases include distinct XY point coordinates,
nested collections and an empty GeometryCollection, with SRIDs 0 and 4326.
The SQL reference is built from the committed WKT and SRID. MariaDB's WKT parser
accepts MultiPoint member coordinates without inner parentheses. For nested
GeometryCollections, the oracle parses member WKT, assembles the collection with
MariaDB's `GeometryCollection()` constructor, and applies the SRID with
`ST_GeomFromWKB(ST_AsWKB(...), srid)`. The database builds this intermediate WKB.
All comparisons read the raw spatial column and preserve the original fixture bytes.

The decoder reads the server-built bytes and its result is compared with the
independently authored graph. The encoder writes the graph's encoded bytes into
the same column. Tests compare the stored bytes exactly and check the decoded
graph and SRID against the expected values and `ST_SRID()`. Each case exercises
both spatial families and both mutability settings.

## Live SQL Server oracle

Run the profile once per SQL Server instance. Install `pdo_sqlsrv`, `sqlsrv`
and a Microsoft ODBC driver. Export the settings for a disposable database
with permission to create local temporary tables. Use an account and
password for that test instance.

```sh
export SQLSERVER_SERVER='127.0.0.1,1433'
export SQLSERVER_DSN="sqlsrv:Server=${SQLSERVER_SERVER};Database=master;TrustServerCertificate=yes"
export SQLSERVER_USER='<test user>'
export SQLSERVER_PASSWORD='<test password>'
composer test-sqlserver
```

Use the trust setting above for a local disposable instance. The dedicated
command fails if live tests are skipped. The default suite runs the live tests
when `SQLSERVER_DSN` is set and checks the committed bytes offline when the
installed Decoder includes the SQL Server strategy. This lets the same suite
test earlier published releases.

### One parameter per spatial value

[SpatialParameter](../tests/Strategy/SqlServer/SpatialParameter.php) exercises
the proposed mapping contract for [Doctrine #202](https://github.com/longitude-one/doctrine-spatial/issues/202).
The column mapping selects `geometry` or `geography`. Select a single codec
for the whole value, applying the first matching rule.

| Condition | Example parameter | SQL operation | Cases |
| --- | --- | --- | ---: |
| No coordinate positions anywhere in the graph | `N;<native hex>` | `CAST` to the column type | 104 |
| Populated collection with an empty Point anywhere, including in a MultiPoint | `T4326;<SQL Server WKT>` | `STGeomFromText` | 64 |
| All other populated values | `B4326;<ISO WKB hex>` | `STGeomFromWKB` | 128 |

These tags are private to the parameter. Bind SQL NULL directly. Bind all
other values as strings, including hexadecimal payloads. PDO_SQLSRV uses
`PDO::PARAM_STR` with emulated prepares disabled. SQLSRV binds the string
by reference, following Doctrine DBAL 4.6 `ParameterType::STRING`. The
scalar SQL expression in `SpatialParameter::EXPRESSION` references `?` once
and splits the value at the first `;`. It uses `varchar(max)` and decodes
hex with `CONVERT(varbinary(max), payload, 2)`. Native bytes include their
own SRID. Both constructors take the supplied SRID as their second argument.

For example, the XYM text parameter
`T4326;GEOMETRYCOLLECTION (POINT EMPTY, POINT (2 48 NULL 59))` preserves
the empty member and places the measure in the fourth slot. SQL Server WKT
omits dimension markers. An entirely empty collection still needs native flags
to preserve Z and M. An empty LineString or Polygon alongside a populated
Point uses WKB. Empty vertices in lines and rings are malformed.

Read all three paths with `CAST(column AS varbinary(max))` and the native V1
decoder for the mapped family. PHP coordinates remain X/Y. Geography uses
latitude before longitude in the native representation.

### Coverage and fixture provenance

- `NativeCase::writes()` authors the expected tags independently of the
  selector. Its 296 cases include the 56 populated combinations of two
  families, four dimensions and seven Simple Features types. They cover
  all-empty descendants, repeated and nested empty Points, polygon holes,
  multipart shapes and two- and three-vertex XYZ lines.
- `NativeInteroperabilityTest` compares the selected result with an
  independently constructed SQL text witness. It checks `STIsValid()`,
  the native version, `STSrid`, `AsTextZM()`, `STGeometryType()`,
  `STNumPoints()`, `STNumGeometries()` and individual X/Y/Z/M accessors.
  Empty values use the witness for the shape tables and an explicit
  flag expectation for the declared dimension. Both decoder modes must
  reconstruct the independently authored object graph.
- `PreparedColumnTest` inserts and reloads a spatial column, then reuses one
  prepared UPDATE across SRID-only changes, NULL and the entire matrix
  on **each** driver. Separate reads check stored SRID, validity, text,
  native bytes, lengths and decoded objects. Additional parameters span
  9,056 native, 8,257 text and 25,224 WKB characters.
- `NativeBinaryBindingTest` separately verifies raw DBAL binary and stream
  binding on both drivers. Its 9,632-byte line includes NUL and non-ASCII
  bytes. These controls check transport independently of persistence.
- `SignedZeroTest` checks the binary64 projections of X, Y, Z and M
  against PHP `pack('E', ...)`, including the double adjacent to 48.
  Only SQL Server parsing WKT may change `-0.0` to `+0.0`. The reverse
  change, a sign change on either binary path or any other bit difference
  fails the check. The decoded coordinates must match the server exactly.
- [SqlServerNative.json](../tests/Corpus/SqlServerNative.json) retains six
  complete SQL Server 2017 exports for Point, Polygon with a hole and
  nested GeometryCollection in both families at SRID 4326. Capture used
  `CONVERT(varchar(max), CAST(value AS varbinary(max)), 2)` and
  `DATALENGTH(CAST(value AS varbinary(max)))`. Every live run compares
  fresh exports with those bytes and casts the literals independently
  of the PHP encoder.

### Observed profile and limitations

Both dedicated runs passed all 490 tests with 28,456 assertions and no skips.

| Component | Version |
| --- | --- |
| SQL Server 2017 Developer | `14.0.3530.2` |
| SQL Server 2025 Enterprise Developer | `17.0.5075.4` |
| PHP and PHPUnit in the test containers | `8.4.24` and `13.4.8` |
| PDO_SQLSRV and SQLSRV | `5.13.3` |
| Microsoft ODBC Driver 17 | `17.11.0001` |
| Spatial Encoder | `dev-main` at `c4f04b1f931f30abcaecb17c61de9ac4fe3acc59` |
| Spatial Decoder | `dev-main` at `17ea1687319eefed00dcaa12c09246f91d8b4ea5` |
| Spatial Types | `1.0.0-RC.1` |

Geometry accepts SRIDs 0 through 999999, with direct storage checks for 0,
2154, 4326 and 999999. Spatial Types exposes omission and explicit zero
identically. Geography rejects both. Its V1 profile requires a catalogued
SRID within 4120–4999. Both 4326 and 4269 survive storage. Geography SRID
4125 is absent from `sys.spatial_reference_systems`. Both constructors
reject it with error 24204 and the native writer rejects it in PHP.

The direct native CAST control preserves the original aggregate bytes,
SRID and text with the validity bit clear. SQL Server reports invalidity
and raises error 24144 on the four typed accessors. The decoder rejects
these bytes. This control keeps the native exchange limitation separate
from the positive WKB and WKT writes.

Check validity and native V1 eligibility separately. The small Geography
polygon from [Encoder #62](https://github.com/longitude-one/spatial-encoder/issues/62)
supports `STArea()`. Reversing its ring or constructing a near-antipodal
edge can produce valid V2 Geography. An antipodal edge raises 24206.
A point crossing is valid in the tested lines, while a backtracking edge
is invalid. The native decoder rejects invalid values, V2 and mixed
missing ordinates. A constructor alone does not enforce this profile.

This suite tests the two PHP driver conventions directly. Doctrine #202
still owns DBAL and ORM integration, including ensuring that a rejected
write cannot leave an unusable row or replace a previously stored value.

The vendor format is documented in [MS-SSCLRT, sections 2.1.1 and 2.1.3–2.1.6](https://learn.microsoft.com/en-us/openspecs/sql_server_protocols/ms-ssclrt/77460aa9-8c2f-4449-a65e-1d649ebd77fa).
