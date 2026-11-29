"""Audit committed fixtures independently of PHP Encoder and Decoder.

Exact spelling/layout checks are intentionally separate from round-trip tests.
Topology checks apply to this finite, planar, straight-edged fixture corpus;
they are not a general geometry validator or a standards certification.
"""
import json
import math
import pathlib
import struct

ROOT = pathlib.Path(__file__).resolve().parent.parent
COUNTS = {'Wkt': 56, 'Ewkt': 136, 'Wkb': 68, 'Ewkb': 136, 'MySQL': 26}
CODES = {'POINT': 1, 'LINESTRING': 2, 'POLYGON': 3, 'MULTIPOINT': 4, 'MULTILINESTRING': 5, 'MULTIPOLYGON': 6, 'GEOMETRYCOLLECTION': 7, 'TRIANGLE': 17, 'POLYHEDRALSURFACE': 15}
MARKERS = {'XY': '', 'XYZ': ' Z', 'XYM': ' M', 'XYZM': ' ZM'}


def text(node):
    return node['type'] + MARKERS[node['dimension']] + ' ' + body(node)


def body(node):
    if node['type'] == 'POINT':
        values = node['coordinates']
        return '(' + ' '.join(format(x, '.15g') for x in values) + ')' if values else 'EMPTY'
    children = node['children']
    if not children:
        return 'EMPTY'
    if node['type'] == 'LINESTRING':
        return '(' + ', '.join(' '.join(format(x, '.15g') for x in p['coordinates']) for p in children) + ')'
    if node['type'] == 'GEOMETRYCOLLECTION':
        return '(' + ', '.join(text(p) for p in children) + ')'
    return '(' + ', '.join(body(p) for p in children) + ')'


def integer(value):
    return struct.pack('<I', value)


def ordinates(node):
    if not node['coordinates']:
        size = {'XY': 2, 'XYZ': 3, 'XYM': 3, 'XYZM': 4}[node['dimension']]
        return bytes.fromhex('000000000000f87f') * size
    return b''.join(struct.pack('<d', x) for x in node['coordinates'])


def binary(node, extended=False, root=True):
    layout = node['dimension']
    word = CODES[node['type']]
    if extended:
        word |= {'XY': 0, 'XYZ': 0x80000000, 'XYM': 0x40000000, 'XYZM': 0xC0000000}[layout]
        if root and node['srid']:
            word |= 0x20000000
    else:
        word += {'XY': 0, 'XYZ': 1000, 'XYM': 2000, 'XYZM': 3000}[layout]
    result = b'\x01' + integer(word)
    if extended and root and node['srid']:
        result += integer(node['srid'])
    if node['type'] == 'POINT':
        return result + ordinates(node)
    children = node['children']
    result += integer(len(children))
    if node['type'] == 'LINESTRING':
        return result + b''.join(ordinates(p) for p in children)
    if node['type'] in ('POLYGON', 'TRIANGLE'):
        return result + b''.join(integer(len(r['children'])) + b''.join(ordinates(p) for p in r['children']) for r in children)
    return result + b''.join(binary(p, extended, False) for p in children)


def orientation(a, b, c):
    return (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0])


def on_segment(a, b, c):
    return orientation(a, b, c) == 0 and min(a[0], b[0]) <= c[0] <= max(a[0], b[0]) and min(a[1], b[1]) <= c[1] <= max(a[1], b[1])


def intersects(a, b, c, d):
    if any([on_segment(a, b, c), on_segment(a, b, d), on_segment(c, d, a), on_segment(c, d, b)]):
        return True
    return (orientation(a, b, c) > 0) != (orientation(a, b, d) > 0) and (orientation(c, d, a) > 0) != (orientation(c, d, b) > 0)


def inside(point, ring):
    crossing = False
    for a, b in zip(ring, ring[1:]):
        assert not on_segment(a, b, point), 'Hole touches exterior'
        if (a[1] > point[1]) != (b[1] > point[1]):
            if point[0] < (b[0] - a[0]) * (point[1] - a[1]) / (b[1] - a[1]) + a[0]:
                crossing = not crossing
    return crossing


def ring_points(ring):
    return [p['coordinates'] for p in ring['children']]


def check_ring(points):
    assert len(points) >= 4 and points[0] == points[-1], 'Unclosed or short ring'
    assert len({tuple(p) for p in points[:-1]}) >= 3
    assert sum(a[0] * b[1] - b[0] * a[1] for a, b in zip(points, points[1:])) != 0, 'Degenerate planar ring'
    segments = list(zip(points, points[1:]))
    for i, (a, b) in enumerate(segments):
        assert a != b, 'Repeated adjacent vertex'
        for j, (c, d) in enumerate(segments):
            if j > i + 1 and (i, j) != (0, len(segments) - 1):
                assert not intersects(a, b, c, d), 'Self-intersecting ring'


def validate(node):
    kind = node['type']
    layout = node['dimension']
    assert kind in CODES and layout in MARKERS and 0 <= node['srid'] <= 0xFFFFFFFF
    if kind == 'POINT':
        values = node['coordinates']
        assert not values or len(values) == {'XY': 2, 'XYZ': 3, 'XYM': 3, 'XYZM': 4}[layout]
        assert all(math.isfinite(v) for v in values)
        return
    children = node['children']
    allowed = {'LINESTRING': {'POINT'}, 'POLYGON': {'LINESTRING'}, 'TRIANGLE': {'LINESTRING'}, 'MULTIPOINT': {'POINT'}, 'MULTILINESTRING': {'LINESTRING'}, 'MULTIPOLYGON': {'POLYGON'}, 'POLYHEDRALSURFACE': {'POLYGON'}}
    for child in children:
        assert child['dimension'] == layout and child['srid'] == node['srid']
        assert kind == 'GEOMETRYCOLLECTION' or child['type'] in allowed[kind]
        validate(child)
    if kind == 'LINESTRING' and children:
        assert len(children) >= 2 and all(p['coordinates'] for p in children)
        assert len({tuple(p['coordinates']) for p in children}) >= 2
    if kind in ('POLYGON', 'TRIANGLE') and children:
        rings = [ring_points(r) for r in children]
        for ring in rings:
            check_ring(ring)
        if kind == 'TRIANGLE':
            assert len(rings) == 1 and len(rings[0]) == 4
        for index, hole in enumerate(rings[1:]):
            assert all(inside(point, rings[0]) for point in hole[:-1])
            for other in [rings[0], *rings[1:index + 1]]:
                assert not any(intersects(a, b, c, d) for a, b in zip(hole, hole[1:]) for c, d in zip(other, other[1:]))
                if other != rings[0]:
                    assert not inside(hole[0], other) and not inside(other[0], hole)
    if kind == 'MULTIPOLYGON':
        populated = [ring_points(p['children'][0]) for p in children if p['children']]
        for index, first in enumerate(populated):
            for second in populated[index + 1:]:
                # The imported examples have separated bounding boxes; no general
                # polygon overlay algorithm is implied by this finite audit.
                assert any(max(p[axis] for p in first) < min(p[axis] for p in second) or max(p[axis] for p in second) < min(p[axis] for p in first) for axis in (0, 1))
    # Surfaces in this corpus are two disjoint-interior coplanar triangles sharing
    # one complete edge. General nonplanar surface validity is outside this audit.
    if kind == 'POLYHEDRALSURFACE' and children:
        assert len(children) == 2
        first, second = [ring_points(p['children'][0]) for p in children]
        assert len(first) == len(second) == 4
        common = {tuple(p) for p in first[:-1]} & {tuple(p) for p in second[:-1]}
        assert len(common) == 2
        a, b = list(common)
        c = next(p for p in first[:-1] if tuple(p) not in common)
        d = next(p for p in second[:-1] if tuple(p) not in common)
        assert orientation(a, b, c) * orientation(a, b, d) < 0


for strategy, expected_count in COUNTS.items():
    rows = json.loads((ROOT / 'tests/Corpus' / (strategy + '.json')).read_text())
    assert len(rows) == expected_count
    assert len({r['id'] for r in rows}) == len(rows)
    for row in rows:
        graph = row['graph']
        try:
            validate(graph)
            if strategy in ('Wkt', 'Ewkt'):
                expected = text(graph)
                if strategy == 'Ewkt' and graph['srid']:
                    expected = 'SRID=' + str(graph['srid']) + ';' + expected
            else:
                raw = binary(graph, strategy == 'Ewkb')
                if strategy == 'MySQL':
                    raw = integer(graph['srid']) + raw
                expected = raw.hex()
            assert row['data'] == expected, 'Representation differs from independent graph'
        except AssertionError as error:
            raise AssertionError(strategy + '/' + row['id'] + ': ' + str(error)) from error
    print(strategy + ': ' + str(len(rows)) + ' independent graph, structure and representation checks passed')

# Official examples are autonomous local records. WKT source spelling is tested
# literally by PHPUnit; its separate local canonical expectation is audited here.
for strategy, expected_count in {'Wkt': 6, 'Wkb': 3, 'WkbXdr': 1}.items():
    rows = json.loads((ROOT / 'tests/Corpus/Official' / (strategy + '.json')).read_text())
    assert len(rows) == expected_count
    assert len({r['id'] for r in rows}) == len(rows)
    for row in rows:
        validate(row['graph'])
        assert row['source'].startswith('https://')
        if strategy == 'Wkt':
            assert row['wkt'] == text(row['graph'])
        elif strategy == 'Wkb':
            assert row['data'] == binary(row['graph']).hex()
        else:
            # The single official XDR example is a one-ring XY polygon.
            graph = row['graph']
            assert graph['type'] == 'POLYGON' and graph['dimension'] == 'XY'
            assert len(graph['children']) == 1
            points = ring_points(graph['children'][0])
            expected = struct.pack('>BIII', 0, 3, 1, len(points))
            expected += b''.join(struct.pack('>dd', *p) for p in points)
            assert row['data'] == expected.hex()
    print('Official/' + strategy + ': ' + str(len(rows)) + ' local graph and representation checks passed')
