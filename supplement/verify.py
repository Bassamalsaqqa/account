"""Check the portable bundle, and optionally compare the output of a fresh run."""
import csv
import hashlib
import struct
import sys
from pathlib import Path
from xml.etree import ElementTree as ET

def require(value, message):
    if not value:
        raise SystemExit(message)

def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def png_size(path):
    with path.open('rb') as stream:
        data = stream.read(24)
    require(data.startswith(b'\x89PNG\r\n\x1a\n') and data[12:16] == b'IHDR', f'Invalid PNG header in {path.name}')
    return '%dx%d' % struct.unpack('>II', data[16:24])

def results(xml, tests):
    root = ET.parse(xml).getroot()
    cases = root.findall('testcase')
    require(root.attrib['name'] == 'com.example.ExpandedNativeTest', 'Wrong test class')
    require(all(int(root.attrib[k]) == 0 for k in ('failures', 'errors', 'skipped')), 'JUnit reports failures, errors or skips')
    require(len(cases) == int(root.attrib['tests']) == len(tests), 'Incorrect test count')
    require({case.attrib['name'] for case in cases} == tests, 'Test methods do not match the scene index')
    require(all(not list(case) for case in cases), 'Unexpected test case details')

def read_csv(name):
    with (bundle / name).open(encoding='utf-8', newline='') as stream:
        return list(csv.DictReader(stream))

def check_frames(directory, compare):
    actual = {p.name for p in (directory / 'frames').glob('*.png')}
    require(actual == {Path(path).name for path in expected}, 'Unexpected or missing frames')
    mismatches = []
    for path, size in expected.items():
        p = directory / path
        require(p.is_file() and not p.is_symlink(), f'Missing or linked frame {path}')
        require(png_size(p) == size, f'Dimension mismatch for {path}')
        if compare and digest(p) != hashes[path]:
            mismatches.append(path)
    for scene in scenes:
        require(digest(directory / scene['AR_evidence']) != digest(directory / scene['EN_evidence']),
                f'Identical language pair for {scene["scene"]}')
    return mismatches

bundle = Path(__file__).resolve().parent
hashes = {}
for line in (bundle / 'SHA256SUMS').read_text().splitlines():
    sha, path = line.split('  ', 1)
    require(not Path(path).is_absolute() and '..' not in Path(path).parts and path not in hashes, 'Invalid checksum entry')
    require(digest(bundle / path) == sha, f'Checksum failed for {path}')
    hashes[path] = sha
scenes = read_csv('SCENES.csv')
coverage = read_csv('MAPPINGS.csv')
expected = {}
tests = set()
links = {}
orders = set()
patch = (bundle / 'test-only.patch').read_text().splitlines()
require(patch[0] == 'diff --git a/app/src/test/java/com/example/ExpandedNativeTest.kt b/app/src/test/java/com/example/ExpandedNativeTest.kt' and
        sum(line.startswith('diff --git ') for line in patch) == 1 and patch[1] == 'new file mode 100644', 'Unexpected patch scope')
source = [line[1:] for line in patch[6:] if line.startswith('+')]
for scene in scenes:
    tests.add(scene['test_method'])
    require('@Test fun ' + scene['test_method'] + '(' in source[int(scene['test_line']) - 1], 'Wrong Kotlin test line')
    require(int(scene['EN_capture_order']) < int(scene['AR_capture_order']), 'Unexpected language order')
    for lang in ('EN', 'AR'):
        path = scene[lang + '_evidence']
        require(path == f'frames/{scene["scene"]}-{lang.lower()}.png' and path not in expected, f'Invalid or duplicate path {path}')
        expected[path] = scene[lang + '_pixels']
        orders.add(int(scene[lang + '_capture_order']))
        require(hashes[path] == scene[lang + '_sha256'], f'Hash index mismatch for {path}')
        for ident in scene['ids'].split():
            links.setdefault((ident, lang), set()).add(path)
require(len(expected) == len(set(hashes[path] for path in expected)) == 214, 'Incomplete or duplicate capture')
require(orders == set(range(1, len(expected) + 1)), 'Capture order mismatch')
ids = {f'A{i:03d}' for i in range(1,226)}
require(len(coverage) == len(ids) and {r['id'] for r in coverage} == ids, 'Register identity mismatch')
require(all(pair[0] in ids for pair in links), 'Unknown register ID')
for item in coverage:
    key = item['id']
    require(item['reviewer'] == '', 'Captures have no reviewer sign-off')
    for lang in ('EN', 'AR'):
        paths = set(filter(None, item[lang + '_evidence'].split(' | ')))
        require(paths == links.get((key, lang), set()), 'Incorrect register linkage ' + key)
        if key in {'A002', 'A006', 'A176', 'A177'}:
            require(not paths, 'Pilot-only state must remain held')
require(all((f'A{i:03d}', lang) in links for i in range(178,226) for lang in ('EN','AR')),
        'Missing bilingual evidence for a requested non-pilot surface')
results(bundle / 'RESULTS.xml', tests)
check_frames(bundle, False)
print(f'{len(tests)} passing tests, {len(scenes)} bilingual pairs, {len(expected)} frames, '
      f'{len(set(hashes[p] for p in expected))} distinct PNG hashes, {len(links)//2} linked IDs. No visual verdict.')
if len(sys.argv) == 2:
    work = Path(sys.argv[1])
    results(work / 'src/app/build/test-results/testDebugUnitTest/TEST-com.example.ExpandedNativeTest.xml', tests)
    changed = check_frames(work, True)
    print(f'Fresh run has {len(changed)} byte differences. Check dates, fonts, rendering and content independently.')
    for path in changed:
        print(path)
else:
    require(len(sys.argv) == 1, 'Usage: python3 verify.py [NEW_WORK_DIRECTORY]')
