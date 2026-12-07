# checks the time axis labels (js/tijdas.js, css) in headless Chrome:
# the line of every label goes through the middle of its x-height, there is
# room above the first label and the end of the day (16:10) is on the axis
# usage: python3 tests/tijdas_test.py [path to chrome]   (needs playwright)
import os, subprocess, sys, tempfile
from playwright.sync_api import sync_playwright
here = os.path.dirname(os.path.abspath(__file__))
page = os.path.join(tempfile.mkdtemp(), 'rooster.html')
env = dict(os.environ, AXIS='1', UPPER='1')
with open(page, 'w') as f:
    f.write(subprocess.run(['php', os.path.join(here, 'render_test.php'), 'w'],
        check=True, capture_output=True, text=True, env=env).stdout)
chrome = {'executable_path': sys.argv[1]} if len(sys.argv) > 1 else {}
fails = 0
def check(cond, msg):
    global fails
    print(('ok   ' if cond else 'FAIL ') + msg)
    if not cond: fails += 1
with sync_playwright() as p:
    b = p.chromium.launch(args=['--allow-file-access-from-files'], **chrome)
    pg = b.new_page(viewport={'width': 1300, 'height': 1000})
    errors = []
    pg.on('pageerror', lambda e: errors.append(str(e)))
    pg.goto('file://' + page)
    res = pg.evaluate('''() => {
        const axis = document.querySelector('#rooster .tijdas');
        const ar = axis.getBoundingClientRect();
        const out = [];
        for (const l of axis.querySelectorAll('.tijdlabel')) {
            const line = ar.top + axis.clientTop + l.offsetTop;   // the untransformed top
            const m = document.createElement('span');
            m.style.cssText = 'display:inline-block;width:0;height:0';
            l.appendChild(m);
            const e = document.createElement('span');
            e.style.cssText = 'position:absolute;width:0;height:1ex';
            l.appendChild(e);
            const baseline = m.getBoundingClientRect().top;
            const ex = e.getBoundingClientRect().height;
            m.remove(); e.remove();
            out.push({text: l.textContent, line: line, mid: baseline - ex/2,
                top: l.getBoundingClientRect().top - ar.top});
        }
        return out;
    }''')
    worst = max(abs(r['line'] - r['mid']) for r in res)
    check(worst < 0.6, 'every line goes through the middle of the x-height (worst %.2fpx, %d labels)' % (worst, len(res)))
    check(min(r['top'] for r in res) >= 0, 'room above the first label (%.1fpx)' % min(r['top'] for r in res))
    check(any(r['text'] == '16:10' for r in res), 'the end of the day 16:10 is on the axis')
    # header O/B and the position of the period labels
    pos = pg.evaluate('''() => {
        const head = [...document.querySelectorAll('#rooster .kop.as span')].map(s => {
            const r = s.getBoundingClientRect(); return {text: s.textContent, x: (r.left + r.right)/2}; });
        const axis = document.querySelector('#rooster .tijdas');
        const ar = axis.getBoundingClientRect();
        const lines = [...axis.querySelectorAll('.tijdlabel.tijd')].map(l => ar.top + axis.clientTop + l.offsetTop);
        const labels = [...axis.querySelectorAll('.tijdlabel.uur')].map(l => {
            const range = document.createRange(); range.selectNodeContents(l);
            const r = range.getBoundingClientRect();
            return {text: l.textContent, x: (r.left + r.right)/2, y: ar.top + axis.clientTop + l.offsetTop}; });
        return {head, lines, labels};
    }''')
    head = {h['text']: h['x'] for h in pos['head'] if h['text'] != 'tijd'}
    check(''.join(h['text'] for h in pos['head']) == 'tijdO/B', 'header tijd O/B (%s)' % ' '.join(h['text'] for h in pos['head']))
    # the times are right aligned: the colons are straight above each other
    colons = pg.evaluate('''() => [...document.querySelectorAll('#rooster .tijdlabel.tijd')].map(l => {
        const t = l.firstChild, i = t.textContent.indexOf(':');
        const r = document.createRange(); r.setStart(t, i); r.setEnd(t, i + 1);
        const b = r.getBoundingClientRect(); return (b.left + b.right)/2; })''')
    check(max(colons) - min(colons) < 0.6, 'colons of the %d times above each other (spread %.2fpx)' % (len(colons), max(colons) - min(colons)))
    under = {'O': 0, 'B': 0, '/': 0}
    bad = []
    for l in pos['labels']:
        near = [k for k, x in head.items() if abs(x - l['x']) < 0.6]
        if near: under[near[0]] += 1
        else: bad.append(l['text'])
    check(not bad and all(under.values()), 'period labels under O, B or / (%s)%s' % (under, ' bad: ' + str(bad) if bad else ''))
    # every period/break label has a rectangle around it, from a time line to a time line
    rects = pg.evaluate('''() => {
        const axis = document.querySelector('#rooster .tijdas');
        const vak = [...axis.querySelectorAll('.tijdvak')].map(v => v.getBoundingClientRect());
        return [...axis.querySelectorAll('.tijdlabel.uur')].map(l => {
            const range = document.createRange(); range.selectNodeContents(l);
            const r = range.getBoundingClientRect(), x = (r.left + r.right)/2, y = (r.top + r.bottom)/2;
            const around = vak.filter(v => v.left <= x && x <= v.right && v.top <= y && y <= v.bottom);
            return {text: l.textContent, n: around.length,
                top: around.length ? around[0].top : null, bottom: around.length ? around[0].bottom : null}; });
    }''')
    check(all(r['n'] == 1 for r in rects), 'every one of the %d labels is in exactly one rectangle' % len(rects))
    widths = pg.evaluate('''() => [...document.querySelectorAll('#rooster .tijdvak')].map(v => v.getBoundingClientRect().width)''')
    check(max(widths) - min(widths) < 0.01, 'all %d rectangles have the same width (%.2f-%.2fpx)' % (len(widths), min(widths), max(widths)))
    tl = pos['lines']
    ends_ok = all(r['top'] is not None and min(abs(r['top'] - y) for y in tl) < 0.6 and
        min(abs(r['bottom'] + 1 - y) for y in tl) < 0.6 for r in rects)
    check(ends_ok, 'the rectangles run from a time line to (1px before) a time line')
    mids = [(a + b)/2 for i, a in enumerate(pos['lines']) for b in pos['lines'][i+1:]]
    off = [l['text'] for l in pos['labels'] if min(abs(m - l['y']) for m in mids) > 0.8]
    check(not off, 'period labels halfway between two time lines' + (' (not: %s)' % off if off else ''))
    check(not errors, 'no javascript errors ' + str(errors))
    b.close()
print('failures:', fails)
sys.exit(1 if fails else 0)
