# Standalone test corpora

The committed JSON files are the local source of truth for integration fixtures.
Running and maintaining these fixtures requires no sibling checkout, upstream
corpus download, or import step. PHP dependencies under test remain required.

| File | Strategy |
| --- | --- |
| `Wkt.json` | Well-known text |
| `Ewkt.json` | Extended well-known text |
| `Wkb.json` | Well-known binary |
| `Ewkb.json` | Extended well-known binary |
| `MySQL.json` | MySQL spatial representation |
| `Official/` | Literal examples from MySQL, PostGIS and GEOS documentation |

Each case records an identifier, explicit input data, an expected geometry graph,
and its historical source. `provenance.json` records the original source revisions,
file hashes, case counts, exclusions, and vendor version information. These
references document origin; they do not require synchronization with upstream.

## Maintaining fixtures

Edit the JSON files directly and preserve existing case identifiers. Review input
values and expected graphs independently of the Encoder and Decoder under test.
Document the evidence for new or corrected cases and update affected counts and
the local audit when coverage changes. Preserve historical attribution when a
copied case is changed locally, and describe the local correction.

Run `composer verify-corpora` to audit local structure and representations, then
run the integration tests, including the real MySQL checks. The audit reads only
the committed local JSON files and does not import or update fixtures.

## Limits of the guarantees

Copied fixtures can retain source errors. Provenance establishes traceability,
not correctness, and upstream corrections are not applied automatically.
Coverage must be maintained explicitly as supported capabilities evolve.

The local audit checks this finite corpus, including selected planar topology
rules. It is not a general geometry validator or a standards certification.
An internally consistent representation and graph can still share an error;
independent evidence and database checks provide additional confidence.
