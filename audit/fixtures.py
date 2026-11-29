"""Compare stored geometries using the GEOS readers shipped with Shapely."""
import json
import runpy
from pathlib import Path

import shapely

checks = runpy.run_path("scripts/verify-corpora.py")
root = Path("tests/Corpus")
checked = limited = 0
for path in sorted(root.rglob("*.json")):
    if path.name == "provenance.json":
        continue
    for row in json.loads(path.read_text()):
        graph = row["graph"]
        label = f"{path}:{row['id']}"
        if graph["type"] in {"TRIANGLE", "POLYHEDRALSURFACE"}:
            limited += 1
            continue
        try:
            expected = shapely.from_wkt(checks["text"](graph))
            data = row["data"]
            srid = 0
            if path.stem in {"Wkt", "Ewkt"}:
                if data.startswith("SRID="):
                    prefix, data = data.split(";", 1)
                    srid = int(prefix[5:])
                actual = shapely.from_wkt(data)
            else:
                raw = bytes.fromhex(data)
                if path.stem == "MySQL":
                    srid = int.from_bytes(raw[:4], "little")
                    raw = raw[4:]
                actual = shapely.from_wkb(raw, on_invalid="raise")
                if path.stem == "Ewkb":
                    srid = shapely.get_srid(actual)
            assert srid == graph["srid"], "SRID mismatch"
            def wire(geometry):
                return shapely.to_wkb(geometry, output_dimension=4, byte_order=1)
            assert wire(actual) == wire(expected), "Coordinates or structure differ"
            if row.get("wkt"):
                assert wire(shapely.from_wkt(row["wkt"])) == wire(expected), "WKT differs"
            assert actual.is_valid, shapely.is_valid_reason(actual)
        except Exception as error:
            raise ValueError(f"{label}: {error}") from error
        checked += 1
print(f"GEOS {shapely.geos_version_string}: {checked} checked; "
      f"{limited} triangle/surface cases received only the local structural audit.")
