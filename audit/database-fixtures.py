"""Start isolated databases and verify committed fixtures before PHPUnit."""
import json
import runpy
import subprocess
import time
from contextlib import contextmanager
from pathlib import Path
from tempfile import TemporaryDirectory

# Validate the graphs before using their coordinates as the SQL expectations.
render = runpy.run_path("scripts/verify-corpora.py")["text"]
corpus = Path("tests/Corpus")


@contextmanager
def database(image, options, client):
    container = subprocess.check_output(
        ["docker", "run", "--rm", "-d", "--network", "none", *options, image],
        text=True,
    ).strip()
    command = ["docker", "exec", "-i", container, *client]
    try:
        for _ in range(120):
            ready = subprocess.run(command, input="SELECT 1;", text=True,
                                   capture_output=True)
            if ready.returncode == 0:
                break
            time.sleep(1)
        else:
            raise RuntimeError(f"{image} did not become ready: {ready.stderr}")
        yield command
    finally:
        subprocess.run(["docker", "rm", "-f", container], check=True,
                       stdout=subprocess.DEVNULL)


def pg_text(value):
    return f"convert_from(decode('{value.encode().hex()}','hex'),'UTF8')"


def postgis_values(strategy, row):
    graph = row["graph"]
    data = row["data"]
    if strategy in {"Wkt", "Ewkt"}:
        reader = "ST_GeomFromText" if strategy == "Wkt" else "ST_GeomFromEWKT"
        actual = f"{reader}({pg_text(data)})"
    else:
        reader = "ST_GeomFromEWKB" if strategy == "Ewkb" else "ST_GeomFromWKB"
        actual = f"{reader}(decode('{bytes.fromhex(data).hex()}','hex'))"
    expected = f"ST_GeomFromText({pg_text(render(graph))},{int(graph['srid'])})"

    return actual, expected


def postgis_query(strategy, row):
    actual, expected = postgis_values(strategy, row)
    # Text makes failures readable. Fixed-endian EWKB also checks precision,
    # dimension flags, component order and SRID without display rounding.
    # GEOS-backed validity is unavailable for Triangle and PolyhedralSurface.
    # Keep their exact comparisons and local structural audit; never claim a
    # server topology check for these two explicitly documented families.
    return f"""SELECT CASE WHEN NOT (CASE
        WHEN GeometryType(a) IN ('TRIANGLE', 'POLYHEDRALSURFACE') THEN TRUE
        ELSE ST_IsValid(a) END) THEN concat('invalid geometry: ', ST_IsValidReason(a))
        WHEN ST_AsEWKB(a,'NDR') = ST_AsEWKB(e,'NDR')
        AND ST_AsEWKT(a) = ST_AsEWKT(e) THEN 'ok'
        ELSE concat('expected ', ST_AsEWKT(e), ' got ', ST_AsEWKT(a)) END
        FROM (SELECT {actual} a, {expected} e) fixture"""


def mysql_query(row):
    wkt = row["wkt"].encode().hex()
    raw = bytes.fromhex(row["data"]).hex()
    srid = int(row["graph"]["srid"])
    return f"""SELECT IF(HEX(g) = UPPER('{raw}') AND ST_SRID(g) = {srid}
        AND ST_IsValid(g), 'ok', CONCAT('server bytes ', HEX(g)))
        FROM (SELECT ST_GeomFromText(CONVERT(UNHEX('{wkt}') USING utf8mb4),
        {srid}, 'axis-order=long-lat') g) fixture"""


def verify(command, path, query):
    rows = json.loads(path.read_text())
    # Echo the case identifier before each statement, also for SQL parser errors.
    sql = []
    for row in rows:
        label = row["id"]
        if not all(c.isalnum() or c in "-_." for c in label):
            raise ValueError(f"Unexpected fixture identifier: {label}")
        sql.extend([f"SELECT '{label}';", query(row) + ";"])
    result = subprocess.run(command, input="\n".join(sql), capture_output=True, text=True)
    lines = result.stdout.splitlines()
    for index, row in enumerate(rows):
        if lines[index * 2:index * 2 + 2] != [row["id"], "ok"]:
            raise ValueError(f"{path}/{row['id']}: {lines[index*2+1:index*2+2]} {result.stderr}")
    result.check_returncode()
    print(f"{path}: {len(rows)} verified", flush=True)


def verify_invalid_polygon_rejection(command):
    """Exercise the actual presuite verifier, beyond representation agreement."""
    coordinates = [(0, 0), (2, 2), (0, 2), (2, 0), (0, 0)]
    graph = {"type": "POLYGON", "dimension": "XY", "srid": 0, "children": [
        {"type": "LINESTRING", "dimension": "XY", "srid": 0, "children": [
            {"type": "POINT", "dimension": "XY", "srid": 0,
             "coordinates": list(point)} for point in coordinates]}]}
    wkt = "POLYGON ((0 0, 2 2, 0 2, 2 0, 0 0))"
    wkb = ("0103000000010000000500000000000000000000000000000000000000"
           "0000000000000040000000000000004000000000000000000000000000000040"
           "0000000000000040000000000000000000000000000000000000000000000000")
    with TemporaryDirectory(prefix="spatial-invalid-fixture-") as directory:
        for strategy in ("Wkt", "Ewkt", "Wkb", "Ewkb"):
            row = {"id": "self-intersecting-polygon", "graph": graph,
                   "data": wkt if strategy in {"Wkt", "Ewkt"} else wkb}
            # Show that the old representation-only contract accepts this pair.
            actual, expected = postgis_values(strategy, row)
            agreement_sql = f"""SELECT ST_AsEWKB(a,'NDR') = ST_AsEWKB(e,'NDR')
                AND ST_AsEWKT(a) = ST_AsEWKT(e)
                FROM (SELECT {actual} a, {expected} e) fixture;"""
            agreement = subprocess.run(command, input=agreement_sql,
                                       capture_output=True, text=True, check=True)
            if agreement.stdout.strip() != "t":
                raise RuntimeError(f"{strategy}: regression data and graph disagree")
            path = Path(directory) / f"{strategy}.json"
            path.write_text(json.dumps([row]))
            try:
                verify(command, path, lambda item: postgis_query(strategy, item))
            except ValueError as error:
                if "invalid geometry: Self-intersection" not in str(error):
                    raise RuntimeError(f"{strategy}: wrong rejection reason") from error
            else:
                raise RuntimeError(f"{strategy}: invalid polygon passed the presuite")
    print("PostGIS regression: 4 matching but invalid polygon pairs rejected", flush=True)


with database("postgis/postgis:16-3.5",
              ["--platform", "linux/amd64", "-e", "POSTGRES_PASSWORD=fixture"],
              ["env", "PGPASSWORD=fixture", "psql", "-h", "127.0.0.1", "-U",
               "postgres", "-XAt", "-v", "ON_ERROR_STOP=1"]) as pg:
    verify_invalid_polygon_rejection(pg)
    for path in sorted(corpus.rglob("*.json")):
        if path.stem in {"Wkt", "Ewkt", "Wkb", "Ewkb", "WkbXdr"}:
            verify(pg, path, lambda row: postgis_query(path.stem, row))

with database("mysql:8.4", ["-e", "MYSQL_ROOT_PASSWORD=fixture"],
              ["env", "MYSQL_PWD=fixture", "mysql", "-h", "127.0.0.1",
               "-uroot", "--batch", "--skip-column-names"]) as mysql:
    verify(mysql, corpus / "MySQL.json", mysql_query)
