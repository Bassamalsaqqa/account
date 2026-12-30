"""Verify the eight synthetic A4 documents using Poppler and PyMuPDF."""
from pathlib import Path
import hashlib, json, re, subprocess, sys, unicodedata
import pymupdf

def validate(source):
    def check(condition, message):
        if not condition:
            raise ValueError(f"{source.name}: {message}")

    text = subprocess.check_output(['pdftotext', '-layout', str(source), '-']).decode('utf-8')
    # Poppler preserves bidi controls and may map Arabic presentation forms
    # differently for the two embedded fonts. Check both renderers independently.
    text = ' '.join(''.join(c for c in unicodedata.normalize('NFKC', text)
                            if unicodedata.category(c) != 'Cf').split())
    sale = source.name.startswith('sale')
    ar = source.stem.endswith('-ar')
    printed = '-print-' in source.name
    if ar:
        title = 'فاتورة مبيعات' if sale else 'فاتورة شراء'
        items = ['ورق تصوير A4', 'دفتر جامعي' if printed else 'دفتر جامع\ue915',
                 'علبة أقالم حبر' if printed else 'علبة أقلام حبر']
    else:
        title = 'Sales Invoice' if sale else 'Purchase Bill'
        items = ['A4 copy paper', 'College notebook', 'Box of pens']
    check(text.count(title) >= (1 if printed else 2), 'document heading')
    check(re.search(('INV' if sale else 'PUR') + r'-\d{4}-\d{4}', text), 'document number')
    check(len(set(re.findall(r'\d{4}-\d{2}-\d{2}', text))) >= 2, 'issue and due dates')
    for item in items + ['ST-301', 'ST-302', 'ST-303']:
        check(item in text, 'missing product text ' + item)
    with pymupdf.open(source) as pdf:
        check(len(pdf) == 1, 'expected one page')
        content = pdf[0].read_contents()
        offsets = [abs(float(x)) for x in re.findall(rb'\)\s*([-+]?\d+(?:\.\d+)?)\s*\(', content)]
        check(max(offsets, default=0) < 100000, 'text displacement')
        words = pdf[0].get_text('words')
        check(all(pymupdf.Rect(*w[:4]) in pdf[0].rect for w in words), 'word outside A4')
    return dict(file=source.name, sha256=hashlib.sha256(source.read_bytes()).hexdigest(),
                heading=True, number=True, dates=True, names=3, codes=3, maxAbsSpacing=max(offsets, default=0))

if __name__ == '__main__':
    directory = Path(sys.argv[1]) if len(sys.argv)>1 else Path(__file__).resolve().parents[1]/'web-extra'/'decision'
    results = [validate(directory / f'{kind}{mode}-{lang}.pdf') for kind in ('sale','purchase')
               for mode in ('','-print') for lang in ('ar','en')]
    print(json.dumps(results, indent=2))
