"""Snapshot sibling fixtures, without executing either component under test.

Run from the repository root; sibling checkouts are needed only when importing.
"""
import copy
import hashlib
import json
import pathlib
import re
import subprocess

ROOT = pathlib.Path(__file__).resolve().parent.parent
DECODER = ROOT.parent / 'spatial-decoder'
ENCODER = ROOT.parent / 'spatial-encoder'
SOURCE = 'tests/Functional/Postgis/Ewkb/corpus.json'


def text(node):
    """Author the canonical spelling from the independent expected graph."""
    marker = {'XY': '', 'XYZ': ' Z', 'XYM': ' M', 'XYZM': ' ZM'}[node['dimension']]
    return node['type'] + marker + ' ' + body(node)


def body(node):
    if node['type'] == 'POINT':
        return '(' + ' '.join(format(x, '.15g') for x in node['coordinates']) + ')' if node['coordinates'] else 'EMPTY'
    children = node['children']
    if not children:
        return 'EMPTY'
    if node['type'] in ('LINESTRING', 'CIRCULARSTRING'):
        return '(' + ', '.join(' '.join(format(x, '.15g') for x in p['coordinates']) for p in children) + ')'
    if node['type'] == 'GEOMETRYCOLLECTION':
        return '(' + ', '.join(text(p) for p in children) + ')'
    return '(' + ', '.join(body(p) for p in children) + ')'


def reset_srid(node, srid):
    node['srid'] = srid
    for child in node.get('children', []):
        reset_srid(child, srid)


def dump(name, rows):
    (ROOT / 'tests/Corpus' / (name + '.json')).write_text(json.dumps(rows, indent=2) + '\n')


source = json.loads((DECODER / SOURCE).read_text())
manifest = {'sources': {}, 'counts': {}, 'excluded': []}
for repo, paths in [(DECODER, [SOURCE, 'tests/Functional/Postgis/Ewkb/generate.sql']), (ENCODER, ['tests/Unit/Strategy/MySQL/GeometryCoordinateOrderTest.php', 'tests/Unit/Strategy/Wkt/Examples/GeometryXyTest.php', 'tests/Unit/Strategy/Wkb/Examples/GeometryXyzTest.php'])]:
    manifest['sources'][repo.name] = {'revision': subprocess.check_output(['git', '-C', str(repo), 'rev-parse', 'HEAD'], text=True).strip(), 'files': {p: hashlib.sha256((repo / p).read_bytes()).hexdigest() for p in paths}}
manifest['vendor_versions'] = {k: v for k, v in source.items() if k != 'fixtures'}
for strategy in ['Wkt', 'Ewkt', 'Wkb', 'Ewkb']:
    rows = []
    for row in source['fixtures']:
        reason = None
        if not row['supported']:
            reason = 'Outside decoder model subset'
        elif row['type'] in ('CIRCULARSTRING', 'COMPOUNDCURVE'):
            reason = 'Not supported by the locked encoder revision'
        elif strategy == 'Wkt' and row['type'] in ('TRIANGLE', 'POLYHEDRALSURFACE'):
            reason = 'WKT decoder supports these only through EWKT'
        elif strategy in ('Wkt', 'Wkb') and row['srid'] != 0:
            reason = 'Format does not carry SRID; identical SRID-free case already inventoried'
        if reason:
            manifest['excluded'].append({'strategy': strategy, 'id': row['id'], 'reason': reason})
            continue
        graph = copy.deepcopy(row['expected'])
        data = text(graph)
        if strategy == 'Ewkt' and graph['srid']:
            data = 'SRID=' + str(graph['srid']) + ';' + data
        if strategy in ('Wkb', 'Ewkb'):
            data = row['wkb_ndr' if strategy == 'Wkb' else 'ewkb_ndr']
        rows.append({'id': row['id'], 'data': data, 'graph': graph, 'source': 'spatial-decoder:' + SOURCE + '#' + row['id']})
    dump(strategy, rows)
    manifest['counts'][strategy] = len(rows)

# Exact encoder hex literals plus a separately reconstructed graph (not decoded in PHP).
# WKT comments serve as another human-readable provenance trail.
source_text = (ENCODER / 'tests/Unit/Strategy/MySQL/GeometryCoordinateOrderTest.php').read_text()
# This independent binary inspector imports the literal wire values into explicit JSON graphs.
import struct
NAMES = {1: 'POINT', 2: 'LINESTRING', 3: 'POLYGON', 4: 'MULTIPOINT', 5: 'MULTILINESTRING', 6: 'MULTIPOLYGON', 7: 'GEOMETRYCOLLECTION'}


def read_mysql(raw, srid, offset=4):
    assert raw[offset] == 1
    kind = struct.unpack_from('<I', raw, offset + 1)[0]
    offset += 5
    node = {'srid': srid, 'type': NAMES[kind], 'dimension': 'XY'}
    if kind == 1:
        node['coordinates'] = list(struct.unpack_from('<dd', raw, offset))
        return node, offset + 16
    count = struct.unpack_from('<I', raw, offset)[0]
    offset += 4
    children = []
    for _ in range(count):
        if kind == 2:
            child = {'srid': srid, 'type': 'POINT', 'dimension': 'XY', 'coordinates': list(struct.unpack_from('<dd', raw, offset))}
            offset += 16
        elif kind == 3:
            size = struct.unpack_from('<I', raw, offset)[0]
            offset += 4
            points = []
            for _ in range(size):
                points.append({'srid': srid, 'type': 'POINT', 'dimension': 'XY', 'coordinates': list(struct.unpack_from('<dd', raw, offset))})
                offset += 16
            child = {'srid': srid, 'type': 'LINESTRING', 'dimension': 'XY', 'children': points}
        else:
            child, offset = read_mysql(raw, srid, offset)
        children.append(child)
    node['children'] = children
    return node, offset


rows = []
for method, block in re.findall(r'public function (test\w+)\(\): void\s*\{(.*?)(?=\n    /\*\*|\n\})', source_text, re.S):
    match = re.search(r"assertSame\(\s*'([a-f0-9]+)'", block)
    if not match:
        continue
    raw = bytes.fromhex(match[1])
    graph, end = read_mysql(raw, 4326)
    assert end == len(raw)
    for srid in [0, 4326]:
        node = copy.deepcopy(graph)
        reset_srid(node, srid)
        rows.append({'id': method + '-SRID-' + str(srid), 'data': (struct.pack('<I', srid) + raw[4:]).hex(), 'graph': node, 'wkt': text(node).replace(' (', '(').replace(', ', ','), 'source': 'spatial-encoder:tests/Unit/Strategy/MySQL/GeometryCoordinateOrderTest.php#' + method})
dump('MySQL', rows)
manifest['counts']['MySQL'] = len(rows)
dump('provenance', manifest)
print(manifest['counts'])
